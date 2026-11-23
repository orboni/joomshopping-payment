<?php

/**
 * Orboni for JoomShopping.
 *
 * @copyright 2026 Orboni
 * @license   GNU General Public License version 2 or later; see LICENSE
 */

namespace Orboni\Plugin\Jshopping\Orboni\Extension;

\defined('_JEXEC') or exit;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\Event\Event;
use Joomla\Event\SubscriberInterface;
use Orboni\JoomShopping\Api;
use Orboni\JoomShopping\Gateway;
use Orboni\JoomShopping\Store;

/**
 * The part of the package JoomShopping's payment method cannot do itself:
 * keep the saved secrets when the method's settings are saved with their
 * fields left empty, close the payment page of an order cancelled in the
 * admin, and leave Crypto out of the payment step where it cannot be paid.
 */
final class Orboni extends CMSPlugin implements SubscriberInterface
{
    protected $autoloadLanguage = true;

    public static function getSubscribedEvents(): array
    {
        return [
            'onBeforeSavePayment' => 'onBeforeSavePayment',
            'onAfterChangeOrderStatusAdmin' => 'onAfterChangeOrderStatusAdmin',
            'onBeforeDisplayCheckoutStep3View' => 'onBeforeDisplayCheckoutStep3View',
        ];
    }

    /**
     * The method's form posts every setting each time: an empty secret is
     * the saved one, one of the wrong shape is refused with a message and
     * the saved one kept.
     */
    public function onBeforeSavePayment(Event $event): void
    {
        $arguments = $event->getArguments();
        if (! isset($arguments[0]) || ! \is_array($arguments[0]) || ! $this->ready()) {
            return;
        }
        $post = &$arguments[0];
        if (($post['payment_class'] ?? '') !== Store::CLASS_NAME && ($post['scriptname'] ?? '') !== Store::CLASS_NAME) {
            return;
        }

        $saved = $this->savedSettings((int) ($post['payment_id'] ?? 0));
        $params = isset($post['pm_params']) && \is_array($post['pm_params']) ? $post['pm_params'] : [];
        $fields = [
            'secret_key' => [Api::SECRET_KEY, 'PM_ORBONI_ERROR_SECRET_KEY'],
            'webhook_secret' => [Api::WEBHOOK_SECRET, 'PM_ORBONI_ERROR_WEBHOOK_SECRET'],
        ];
        Store::language();
        foreach ($fields as $name => [$pattern, $error]) {
            $value = trim((string) ($params[$name] ?? ''));
            if ($value !== '' && preg_match($pattern, $value) !== 1) {
                $this->getApplication()->enqueueMessage(Text::_($error), 'warning');
                $value = '';
            }
            $params[$name] = $value !== '' ? $value : trim((string) ($saved[$name] ?? ''));
        }
        $hours = trim((string) ($params['unpaid_hours'] ?? ''));
        $params['unpaid_hours'] = $hours === '' ? 24 : max(0, min(720, (int) $hours));
        $params['debug'] = (int) ! empty($params['debug']);

        $post['pm_params'] = $params;
        Store::reset();
    }

    /** An order cancelled in the admin closes its open payment page. */
    public function onAfterChangeOrderStatusAdmin(Event $event): void
    {
        $orderId = (int) ($event->getArguments()[0] ?? 0);
        if ($orderId <= 0 || ! $this->ready()) {
            return;
        }

        try {
            Gateway::closedByStore($orderId);
        } catch (\Throwable $e) {
            Store::log(\sprintf('Order %d: the payment page was not closed: %s', $orderId, $e->getMessage()), true);
        }
    }

    /** Crypto is left out of the payment step where it cannot be paid. */
    public function onBeforeDisplayCheckoutStep3View(Event $event): void
    {
        $view = $event->getArguments()[0] ?? null;
        if (! \is_object($view) || ! isset($view->payment_methods) || ! \is_array($view->payment_methods) || ! $this->ready()) {
            return;
        }
        $ours = array_filter($view->payment_methods, static fn ($method) => ($method->payment_class ?? '') === Store::CLASS_NAME);
        if ($ours === [] || Gateway::refusal() === '') {
            return;
        }
        $view->payment_methods = array_values(array_filter($view->payment_methods, static fn ($method) => ($method->payment_class ?? '') !== Store::CLASS_NAME));
        if (isset($view->active_payment) && \in_array((int) $view->active_payment, array_map(static fn ($method) => (int) $method->payment_id, $ours), true)) {
            $view->active_payment = isset($view->payment_methods[0]) ? (int) $view->payment_methods[0]->payment_id : 0;
        }
    }

    /** The payment method's files are there (the package installs them beside this plugin). */
    private function ready(): bool
    {
        if (class_exists(Gateway::class)) {
            return true;
        }
        $autoload = JPATH_SITE.'/components/com_jshopping/payments/pm_orboni/lib/autoload.php';
        if (! is_file($autoload)) {
            return false;
        }
        require_once $autoload;

        return class_exists(Gateway::class);
    }

    /**
     * @return array<string, mixed>
     */
    private function savedSettings(int $paymentId): array
    {
        if ($paymentId <= 0) {
            return [];
        }
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->getQuery(true)
            ->select($db->quoteName('payment_params'))
            ->from($db->quoteName('#__jshopping_payment_method'))
            ->where($db->quoteName('payment_id').' = :id')
            ->bind(':id', $paymentId, ParameterType::INTEGER);
        $saved = json_decode((string) $db->setQuery($query)->loadResult(), true);

        return \is_array($saved) ? $saved : [];
    }
}
