<?php

/**
 * Orboni for JoomShopping.
 *
 * @copyright 2026 Orboni
 * @license   GNU General Public License version 2 or later; see LICENSE
 */

namespace Orboni\JoomShopping;

\defined('_JEXEC') or exit;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Uri\Uri;
use Joomla\Component\Jshopping\Site\Helper\Helper;
use Joomla\Component\Jshopping\Site\Lib\JSFactory;

/**
 * JoomShopping as the package uses it: the method's settings, its addresses,
 * and the parts of an order's change the way JoomShopping's own step 7 makes
 * it for any payment (the status and the order placed, the coupon used, the
 * stock, the order and status emails), which {@see Sync} puts together in
 * one transaction, with what happened in the order's history.
 */
class Store
{
    public const CLASS_NAME = 'pm_orboni';

    private const LOG_CATEGORY = 'pm_orboni';

    /** @var bool */
    private static $logger = false;

    /** @var array<string, mixed>|null */
    private static $settings = null;

    /** @var int|null */
    private static $methodId = null;

    /**
     * The method's saved settings (its `payment_params`).
     *
     * @return array<string, mixed>
     */
    public static function settings(): array
    {
        if (self::$settings === null) {
            $db = Factory::getDbo();
            $query = $db->getQuery(true)
                ->select($db->quoteName(['payment_id', 'payment_params']))
                ->from($db->quoteName('#__jshopping_payment_method'))
                ->where($db->quoteName('payment_class').' = '.$db->quote(self::CLASS_NAME));
            $row = $db->setQuery($query, 0, 1)->loadAssoc();
            $params = \is_array($row) ? json_decode((string) $row['payment_params'], true) : [];
            self::$settings = \is_array($params) ? $params : [];
            self::$methodId = \is_array($row) ? (int) $row['payment_id'] : 0;
        }

        return self::$settings;
    }

    /** Forgets the settings read, after they were saved. */
    public static function reset(): void
    {
        self::$settings = null;
        self::$methodId = null;
    }

    public static function methodId(): int
    {
        self::settings();

        return (int) self::$methodId;
    }

    public static function secretKey(): string
    {
        return trim((string) (self::settings()['secret_key'] ?? ''));
    }

    public static function webhookSecret(): string
    {
        return trim((string) (self::settings()['webhook_secret'] ?? ''));
    }

    /** Hours after a page ran out unpaid before its order is cancelled; 0 keeps it. */
    public static function unpaidHours(): int
    {
        $hours = self::settings()['unpaid_hours'] ?? 24;

        return $hours === '' ? 24 : max(0, min(720, (int) $hours));
    }

    public static function statusPaid(): int
    {
        $status = (int) (self::settings()['transaction_end_status'] ?? 0);

        return $status > 0 ? $status : (int) (JSFactory::getConfig()->payment_status_paid ?: 6);
    }

    public static function statusWaiting(): int
    {
        $status = (int) (self::settings()['transaction_pending_status'] ?? 0);

        return $status > 0 ? $status : 1;
    }

    public static function statusCancelled(): int
    {
        $settings = self::settings();
        $status = (int) ($settings['transaction_cancel_status'] ?? 0);
        if ($status <= 0) {
            $status = (int) ($settings['transaction_failed_status'] ?? 0);
        }

        return $status > 0 ? $status : 3;
    }

    /** Statuses of an order that is over: cancelled, failed, refunded. */
    public static function isClosed(array $order): bool
    {
        $config = JSFactory::getConfig();
        $closed = array_map('intval', (array) ($config->payment_status_return_product_in_stock ?? [3, 4]));
        $closed[] = self::statusCancelled();
        $closed[] = (int) (self::settings()['transaction_failed_status'] ?? 3);

        return \in_array((int) $order['order_status'], $closed, true);
    }

    /** The status JoomShopping gives a new order. */
    public static function defaultStatus(): int
    {
        return (int) JSFactory::getConfig()->default_status_order;
    }

    /** Still waiting for its payment: the status a new order gets, or the waiting one. */
    public static function isWaiting(array $order): bool
    {
        $status = (int) $order['order_status'];

        return $status === self::defaultStatus() || $status === self::statusWaiting();
    }

    /** Placed with this method (an admin may have moved it to another since). */
    public static function isOurs(array $order): bool
    {
        return self::methodId() > 0 && (int) $order['payment_method_id'] === self::methodId();
    }

    /**
     * This store among others on the same Orboni project: in the idempotency
     * key and the session's metadata, so two stores' orders never meet. Made
     * from the site's own secret, the same whatever address it is reached at.
     */
    public static function siteKey(): string
    {
        return substr(hash_hmac('sha256', 'orboni-joomshopping-site', (string) Factory::getApplication()->get('secret')), 0, 12);
    }

    /**
     * One of the package's addresses, through JoomShopping's step 7.
     *
     * @param  array<string, string|int>  $query
     */
    public static function url(string $act, array $query = []): string
    {
        $query = ['option' => 'com_jshopping', 'controller' => 'checkout', 'task' => 'step7', 'act' => $act, 'js_paymentclass' => self::CLASS_NAME] + $query;

        return rtrim(Uri::root(), '/').'/index.php?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    /** A checkout step's address, as JoomShopping writes it: `5`, `finish`. */
    public static function checkoutUrl(string $step): string
    {
        return (string) JSFactory::getModel('checkoutStep', 'Site')->getCheckoutUrl($step);
    }

    public static function cartUrl(): string
    {
        return (string) Helper::SEFLink('index.php?option=com_jshopping&controller=cart&task=view', 1, 1);
    }

    /**
     * The order's status set as JoomShopping's step 7 sets it after a
     * payment (`OrderTable::orderCreateAndSetStatus()`), with the order
     * placed unless `$place` is false, and the `onOrderCreateAndSetStatus`
     * event. The order's row is locked for it, where JoomShopping takes
     * `LOCK TABLES`: that would commit the transaction {@see Sync} keeps the
     * step in. Thrown when the database refuses it.
     *
     * @return array{0: int, 1: bool} the order's status before, and whether it was placed
     */
    public static function moveTo(int $orderId, int $status, bool $place): array
    {
        $db = Factory::getDbo();
        $previous = $db->setQuery('SELECT '.$db->quoteName('order_status').', '.$db->quoteName('order_created')
            .' FROM '.$db->quoteName('#__jshopping_orders').' WHERE '.$db->quoteName('order_id').' = '.$orderId.' FOR UPDATE')->loadObject();
        if (! \is_object($previous)) {
            throw new \RuntimeException('the order is gone from JoomShopping');
        }
        $query = $db->getQuery(true)
            ->update($db->quoteName('#__jshopping_orders'))
            ->set($db->quoteName('order_status').' = '.$status)
            ->where($db->quoteName('order_id').' = '.$orderId);
        if ($place) {
            $query->set($db->quoteName('order_created').' = 1');
        }
        $db->setQuery($query)->execute();

        $id = $orderId;
        $new = $status;
        $data = $previous;
        Factory::getApplication()->triggerEvent('onOrderCreateAndSetStatus', [&$id, &$new, &$data]);

        return [(int) $previous->order_status, (bool) (int) $previous->order_created];
    }

    /** Placed for the first time: its coupon used up, as step 7 does. */
    public static function useCoupon(int $orderId): void
    {
        $order = JSFactory::getTable('order');
        if (! $order->load($orderId)) {
            return;
        }
        JSFactory::getModel('checkoutOrder', 'Site')->couponFinished($order);
        $order->store();
    }

    /**
     * JoomShopping's own change of status: the stock, its line in the
     * order's history, its mails and its events, in the language the buyer
     * ordered in.
     */
    public static function changeStatus(int $orderId, int $status, int $send, int $previous, int $notify): void
    {
        self::orderLanguage($orderId);
        JSFactory::getModel('checkoutBuy', 'Site')->changeStatusOrder($orderId, $status, $send, $previous, $notify);
    }

    /** JoomShopping's order mail, for an order placed for the first time, if the store sends it. */
    public static function orderMail(int $orderId): void
    {
        if (JSFactory::getConfig()->send_order_email) {
            self::orderLanguage($orderId);
            JSFactory::getModel('checkoutBuy', 'Site')->sendOrderEmail($orderId);
        }
    }

    /** The event JoomShopping's own cancel of a payment ends with. */
    public static function cancelled(int $orderId, int $status, int $send): void
    {
        $id = $orderId;
        Factory::getApplication()->triggerEvent('onAfterCancelPayOrderJshopCheckout', [&$id, $status, $send]);
    }

    /** The mails in the language the buyer ordered in, as step 7 sends them. */
    private static function orderLanguage(int $orderId): void
    {
        $order = JSFactory::getTable('order');
        if ($order->load($orderId)) {
            JSFactory::loadLanguageFile($order->getLang(), true);
            JSFactory::getLang($order->getLang());
            self::language($order->getLang());
        }
    }

    /**
     * An order the store must see although nothing changes its status (paid
     * after it was cancelled): JoomShopping lists only orders it counts as
     * made.
     */
    public static function makeVisible(int $orderId): void
    {
        $db = Factory::getDbo();
        $query = $db->getQuery(true)
            ->update($db->quoteName('#__jshopping_orders'))
            ->set($db->quoteName('order_created').' = 1')
            ->where($db->quoteName('order_id').' = '.(int) $orderId);
        $db->setQuery($query)->execute();
    }

    /**
     * Cancelled by JoomShopping's own "payment cancelled" step, for an order
     * no payment page was made for: the method's cancel (else failed)
     * status, the stock back, the buyer told only when the order had been
     * placed.
     */
    public static function cancel(int $orderId, string $comment): void
    {
        Gateway::$cancelling = true;

        try {
            JSFactory::getModel('checkout', 'Site')->cancelPayOrder($orderId);
        } finally {
            Gateway::$cancelling = false;
        }
        self::note($orderId, $comment);
    }

    /**
     * A line in the order's history under the status given, for the store
     * only; thrown when JoomShopping's table does not save it (it says so
     * only by its answer).
     */
    public static function line(int $orderId, int $status, string $comment): void
    {
        $history = JSFactory::getTable('orderHistory');
        $history->order_id = $orderId;
        $history->order_status_id = $status;
        $history->status_date_added = Helper::getJsDate();
        $history->customer_notify = 0;
        $history->comments = $comment;
        $history->include_comment = 0;
        if (! $history->store()) {
            throw new \RuntimeException('JoomShopping did not save the order\'s history line');
        }
    }

    /** A line in the order's history under its current status, for the store only; a failure is logged. */
    public static function note(int $orderId, string $comment): void
    {
        if ($comment === '') {
            return;
        }

        try {
            $order = State::order($orderId);
            $history = JSFactory::getTable('orderHistory');
            $history->order_id = $orderId;
            $history->order_status_id = $order !== null ? (int) $order['order_status'] : 0;
            $history->status_date_added = Helper::getJsDate();
            $history->customer_notify = 0;
            $history->comments = $comment;
            $history->include_comment = 0;
            if (! $history->store()) {
                self::log(\sprintf('Order %d: the history line was not written.', $orderId), true);
            }
        } catch (\Throwable $e) {
            self::log(\sprintf('Order %d: the history line was not written: %s', $orderId, $e->getMessage()), true);
        }
    }

    /**
     * The session on the order (its "Transaction" field) and, once it paid,
     * among the order's payment transactions, as JoomShopping records any
     * payment's.
     *
     * @param  array<string, mixed>|null  $details
     */
    public static function transaction(int $orderId, string $sessionId, ?int $status = null, ?array $details = null): void
    {
        $order = JSFactory::getTable('order');
        if (! $order->load($orderId)) {
            return;
        }
        $order->saveTransaction($sessionId);
        if ($status !== null) {
            $order->saveTransactionData(1, $status, $sessionId, $details ?? []);
        }
    }

    /** The package's strings, in the given language or the page's. */
    public static function language(string $tag = ''): void
    {
        Factory::getLanguage()->load('pm_orboni', \dirname(__DIR__), $tag !== '' ? $tag : null, true);
    }

    public static function log(string $message, bool $error = false): void
    {
        if (! $error && empty(self::settings()['debug'])) {
            return;
        }
        if (! self::$logger) {
            Log::addLogger(['text_file' => 'pm_orboni.php'], Log::ALL, [self::LOG_CATEGORY]);
            self::$logger = true;
        }
        Log::add($message, $error ? Log::ERROR : Log::INFO, self::LOG_CATEGORY);
    }

    public static function storeName(): string
    {
        return (string) Factory::getApplication()->get('sitename');
    }

    /** "Blue mug × 2, Green tea" — what the payment page shows as the purchase. */
    public static function items(int $orderId): string
    {
        $db = Factory::getDbo();
        $query = $db->getQuery(true)
            ->select($db->quoteName(['product_name', 'product_quantity']))
            ->from($db->quoteName('#__jshopping_order_item'))
            ->where($db->quoteName('order_id').' = '.(int) $orderId)
            ->order($db->quoteName('order_item_id').' ASC');
        $names = [];
        foreach ((array) $db->setQuery($query)->loadObjectList() as $item) {
            $name = trim(html_entity_decode(strip_tags((string) $item->product_name), ENT_QUOTES, 'UTF-8'));
            $quantity = (float) $item->product_quantity;
            if ($name !== '' && $quantity > 0) {
                $count = rtrim(rtrim(number_format($quantity, 2, '.', ''), '0'), '.');
                $names[] = $quantity != 1 ? $name.' × '.$count : $name;
            }
        }

        return implode(', ', $names);
    }

    /** A sentence from the package's strings. */
    public static function text(string $key, ...$args): string
    {
        return $args === [] ? Text::_($key) : Text::sprintf($key, ...$args);
    }
}
