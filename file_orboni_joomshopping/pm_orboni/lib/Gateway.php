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
use Joomla\Component\Jshopping\Site\Lib\JSFactory;

/**
 * What happens at each of the package's moments: the payment page made at
 * JoomShopping's step 6, and its own addresses under step 7 — the buyer
 * back from the page, the page's cancel link, Orboni's webhook and the cron.
 * What changes an order is {@see Sync}'s.
 */
class Gateway
{
    /** Set while the package itself cancels an order, so {@see beforeCancel()} leaves it be. */
    public static bool $cancelling = false;

    /** A page still open this long before it runs out is reused rather than replaced. */
    private const REUSE_MIN_SECONDS = 300;

    private const CRON_BATCH = 50;

    /**
     * Step 6: the payment page for the order JoomShopping has just made.
     * The order exists already (not yet placed, in JoomShopping's words),
     * so money arriving later always finds it, at the total the buyer saw.
     * An order that has pages is read first: one paid or with money on its
     * way goes to JoomShopping's last page, and one whose pages could not be
     * read gets no new page.
     *
     * @param  object  $order  JoomShopping's order table
     * @return array{url?: string, error?: string}
     */
    public static function page(object $order): array
    {
        Store::language();
        $orderId = (int) $order->order_id;
        $unavailable = Store::text('PM_ORBONI_ERROR_UNAVAILABLE');
        $secret = Store::secretKey();
        $state = State::get($orderId);
        if ($secret === '' || $state === null) {
            return ['error' => $unavailable];
        }

        $sync = new Sync;
        if ($state['sessions'] !== []) {
            if (Sync::unread($sync->check($orderId))) {
                return ['error' => Store::text('PM_ORBONI_ERROR_CHECK')];
            }
            $state = State::get($orderId) ?? $state;
            if ($state['paid_session'] !== '') {
                self::finish($orderId, '');
            }
            $money = self::money($sync);
            if ($money !== null) {
                self::finish($orderId, $money);
            }
        }
        if (Store::isClosed($state['order'])) {
            return ['error' => Store::text('PM_ORBONI_RETURN_CANCELLED')];
        }
        $row = $state['order'];

        [$amount, $currency] = Sync::due($row);
        if (! Currencies::supports($currency)) {
            return ['error' => Store::text('PM_ORBONI_ERROR_CURRENCY', $currency)];
        }
        if ($amount <= 0) {
            return ['error' => $unavailable];
        }
        if ($currency === 'USD' && $amount < Currencies::MIN_USD_CENTS) {
            return ['error' => Store::text('PM_ORBONI_ERROR_MINIMUM')];
        }

        $api = new Api($secret);

        // Step 6 opened again for the same order: the page still open is reused.
        if ($state['session_id'] !== '' && (int) $state['amount'] === $amount && $state['currency'] === $currency) {
            $session = $sync->read[$state['session_id']] ?? null;
            if ($session === null) {
                try {
                    $session = $api->getSession((string) $state['session_id']);
                } catch (ApiException $e) {
                    Store::log(\sprintf('Order %d: could not read session %s: %s', $orderId, $state['session_id'], $e->getMessage()), true);
                }
            }
            if (\is_array($session) && ($session['status'] ?? '') === 'open' && \is_string($session['url'] ?? null)
                && (int) ($session['expires_at'] ?? 0) > time() + self::REUSE_MIN_SECONDS) {
                return ['url' => (string) $session['url']];
            }
        }

        // Saved first: the return and cancel addresses carry it, and a retry must send the same body.
        $token = (string) $state['token'];
        if ($token === '') {
            $token = bin2hex(random_bytes(16));
            $sync->put($orderId, ['token' => $token]);
        }

        // The key is kept while a try fails, so a session Orboni made for a try
        // whose answer was lost is the one the next try gets.
        $attempt = (int) $state['attempt'] + 1;
        $body = self::sessionBody($row, $amount, $currency, $token);

        try {
            try {
                $session = $api->createSession($body, self::idempotencyKey($row, $amount, $currency, $attempt));
            } catch (ApiException $e) {
                // That lost try was sent with other details: Orboni refuses the key for them, and a new one is taken.
                if ($e->type !== 'idempotency_error' || $e->status !== 400) {
                    throw $e;
                }
                $attempt++;
                $session = $api->createSession($body, self::idempotencyKey($row, $amount, $currency, $attempt));
            }
        } catch (ApiException $e) {
            Store::log(\sprintf('Order %d: Orboni refused a session (%s): %s', $orderId, $e->type, $e->getMessage()), true);
            $sync->put($orderId, ['attempt' => $attempt]);

            // Under a network's minimum: the least Orboni takes.
            if ($e->type === 'amount_too_small') {
                return ['error' => Store::text('PM_ORBONI_ERROR_MINIMUM')];
            }
            // Worth under $1 in another currency, or over the most one payment can be.
            if ($e->type === 'invalid_request_error' && $e->param === 'amount') {
                return ['error' => Store::text('PM_ORBONI_ERROR_AMOUNT')];
            }

            return ['error' => $unavailable];
        }

        if (! isset($session['id'], $session['url']) || ! \is_string($session['id']) || ! \is_string($session['url'])) {
            Store::log(\sprintf('Order %d: Orboni answered without a session id or url.', $orderId), true);

            return ['error' => $unavailable];
        }

        $expires = (int) ($session['expires_at'] ?? 0) > 0 ? (int) $session['expires_at'] : time() + 3600;
        $sync->put($orderId, [
            'session_id' => $session['id'],
            'url' => $session['url'],
            'amount' => $amount,
            'currency' => $currency,
            'attempt' => $attempt,
            'left_status' => (int) $row['order_status'],
            'expires_at' => $expires,
            'checked_at' => time() - Sync::RECHECK_SECONDS + 600,
            'cancel_at' => 0,
        ], $session['id']);
        Store::transaction($orderId, $session['id']);
        Store::note($orderId, Store::text('PM_ORBONI_NOTE_SENT', $session['id']));
        Store::log(\sprintf('Order %d: session %s for %s.', $orderId, $session['id'], Currencies::format($amount, $currency)));

        return ['url' => $session['url']];
    }

    /**
     * Step 6 could not open a page: nothing was asked of the buyer, so the
     * order goes (failed, never placed) and the buyer is back at the last
     * step with the cart, to pay another way.
     */
    public static function giveBack(int $orderId, string $message): void
    {
        $state = State::get($orderId);
        if ($state !== null && $state['session_id'] === '' && ! Store::isClosed($state['order'])) {
            State::save($orderId, ['finished' => true]);
            Store::cancel($orderId, Store::text('PM_ORBONI_NOTE_NO_PAGE'));
        }
        JSFactory::getModel('checkout', 'Site')->setSendEndForm(0);
        self::leave(Store::checkoutUrl('5'), $message, 'error');
    }

    /**
     * The buyer is back from the payment page: every page of the order is
     * read, so the order is right even before the webhook comes (or without
     * one). Paid, money seen, or not read: JoomShopping's last page, which
     * ends the checkout and says where the payment stands. Not yet: back to
     * the page while it is open. Ran out unpaid: as the cancel link.
     */
    public static function buyerReturn(): void
    {
        Store::language();
        [$orderId, $state] = self::fromAddress();
        if ($state === null) {
            self::leave(Store::cartUrl(), Store::text('PM_ORBONI_RETURN_UNKNOWN'), 'warning');
        }

        $sync = new Sync;
        $checked = $sync->check($orderId);
        $state = State::get($orderId) ?? $state;
        if ($state['paid_session'] !== '') {
            self::finish($orderId, '');
        }
        if (Sync::unread($checked)) {
            self::finish($orderId, Store::text('PM_ORBONI_RETURN_UNREAD'));
        }
        $money = self::money($sync);
        if ($money !== null) {
            self::finish($orderId, $money);
        }
        $current = $sync->read[$state['session_id']] ?? null;
        if (\is_array($current) && ($current['status'] ?? '') === 'open' && \is_string($current['url'] ?? null)) {
            self::leave((string) $current['url']);
        }

        self::giveUp($orderId, $sync);
    }

    /**
     * The buyer left the payment page ("Cancel and go back", or "Back to the
     * store" once it ran out): the order's pages are closed, so money that
     * still comes is held for the merchant instead of paying a cancelled
     * order, and read; the order is cancelled when none has money on it, and
     * the buyer is back at checkout with the cart.
     */
    public static function cancelLink(): void
    {
        Store::language();
        [$orderId, $state] = self::fromAddress();
        if ($state === null) {
            self::leave(Store::cartUrl(), Store::text('PM_ORBONI_RETURN_UNKNOWN'), 'warning');
        }

        self::giveUp($orderId, new Sync);
    }

    /**
     * JoomShopping is about to cancel the order itself: the buyer came back
     * to step 6 with the browser's Back button. The package cancels it as
     * the cancel link does and leaves; an order paid, with money on its
     * way, or whose pages could not be read is not cancelled.
     */
    public static function beforeCancel(int $orderId): void
    {
        if (self::$cancelling) {
            return;
        }
        Store::language();
        $state = State::get($orderId);
        if ($state === null || $state['sessions'] === []) {
            return;
        }

        self::giveUp($orderId, new Sync);
    }

    /**
     * An order cancelled in the admin closes its open pages, so money that
     * still comes is held for the merchant's review instead of paying it.
     */
    public static function closedByStore(int $orderId): void
    {
        $state = State::get($orderId);
        if ($state === null || $state['sessions'] === [] || $state['paid_session'] !== '' || $state['finished']
            || ! Store::isClosed($state['order'])) {
            return;
        }
        $sync = new Sync;
        $sync->closing = true;
        try {
            if ($sync->closeAll($orderId, true)) {
                $sync->check($orderId);
            }
        } finally {
            $sync->closing = false;
        }
        $sync->put($orderId, ['finished' => true]);
    }

    /**
     * Orboni's events about this store's payment pages. The event is only a
     * nudge: the session is read back with the secret key before anything
     * changes.
     *
     * Answers: 200 for an event taken or one that is not this store's (Orboni
     * sends every event of a project to each of its endpoints, and a non-2xx
     * would be sent again for days); 401 for a bad signature; 400 for a body
     * that is no event; 503 while the store cannot decide yet (no signing
     * secret saved, Orboni not answering, the order busy, JoomShopping not
     * saving it all) — Orboni retries.
     */
    public static function webhook(): void
    {
        Store::language();
        $secret = Store::webhookSecret();
        if ($secret === '' || Store::secretKey() === '') {
            self::answer(503, 'not_configured');
        }

        $body = (string) file_get_contents('php://input');
        $header = Factory::getApplication()->getInput()->server->getString('HTTP_WEBHOOK_SIGNATURE', '');
        if (! Signature::verify($secret, $body, $header)) {
            Store::log('Webhook refused: the signature does not match the signing secret.', true);
            self::answer(401, 'bad_signature');
        }

        $event = json_decode($body, true);
        if (! \is_array($event) || ! isset($event['type']) || ! \is_string($event['type'])
            || ! isset($event['data']['object']) || ! \is_array($event['data']['object'])) {
            self::answer(400, 'bad_event');
        }

        $type = $event['type'];
        $object = $event['data']['object'];
        if (! str_starts_with($type, 'checkout.session.')) {
            self::answer(200, 'ignored');
        }

        $id = (string) ($object['id'] ?? '');
        $reference = (string) ($object['client_reference_id'] ?? '');
        $metadata = isset($object['metadata']) && \is_array($object['metadata']) ? $object['metadata'] : [];
        if (preg_match(Api::SESSION_ID, $id) !== 1 || ! ctype_digit($reference) || (string) ($metadata['joomshopping_site'] ?? '') !== Store::siteKey()) {
            // Another store's, or a payment link's: not ours to act on.
            self::answer(200, 'ignored');
        }

        $orderId = (int) $reference;
        $state = State::get($orderId);
        if ($state === null || ! \in_array($id, $state['sessions'], true)) {
            Store::log(\sprintf('Webhook %s for session %s: no order of this store has it.', $type, $id), true);
            self::answer(200, 'ignored');
        }

        $result = (new Sync)->sync($orderId, $id, $type, (string) ($event['id'] ?? ''));
        Store::log(\sprintf('Webhook %s, order %d: %s.', $type, $orderId, $result));
        if ($result === Sync::UNAVAILABLE) {
            self::answer(503, 'retry_later');
        }
        if ($result === Sync::BUSY || $result === Sync::FAILED) {
            self::answer(503, $result);
        }
        self::answer(200, $result);
    }

    /**
     * The cron address (the settings show it): reads back the orders
     * {@see State::due()} lists, every page of each, in case a webhook was
     * lost, and cancels orders whose page ran out unpaid longer ago than the
     * settings' hours, once none of their pages has money on it. Its key is
     * made from the secret key, so nobody without it can make the store
     * call Orboni.
     */
    public static function cron(): void
    {
        Store::language();
        $secret = Store::secretKey();
        $expected = Signature::cronKey($secret);
        $key = Factory::getApplication()->getInput()->getString('key', '');
        if ($expected === '' || ! hash_equals($expected, $key)) {
            self::answer(403, 'bad_key');
        }

        $sync = new Sync;
        $read = 0;
        foreach (State::due(self::CRON_BATCH) as $orderId) {
            try {
                State::save($orderId, ['checked_at' => time()]);
                $result = $sync->check($orderId);
                $read++;
                if (Sync::unread($result)) {
                    Store::log(\sprintf('Order %d: the cron could not read it all (%s); read again at a later run.', $orderId, $result), true);
                }
            } catch (\Throwable $e) {
                Store::log(\sprintf('Order %d: the cron could not read it: %s', $orderId, $e->getMessage()), true);
            }
        }

        $cancelled = 0;
        foreach (State::cancelDue(self::CRON_BATCH) as $orderId) {
            try {
                $outcome = self::cancelOrder($orderId, $sync, Store::text('PM_ORBONI_NOTE_CANCELLED_UNPAID', Store::unpaidHours()));
                if ($outcome === 'unread') {
                    // Asked again at the next run.
                    State::save($orderId, ['cancel_at' => time()]);
                } elseif ($outcome !== 'cancelled') {
                    State::save($orderId, ['cancel_at' => 0]);
                }
                $cancelled += $outcome === 'cancelled' ? 1 : 0;
            } catch (\Throwable $e) {
                Store::log(\sprintf('Order %d: the cron could not cancel it: %s', $orderId, $e->getMessage()), true);
            }
        }

        self::answer(200, 'read '.$read.', cancelled '.$cancelled);
    }

    /**
     * Below Orboni's least in dollars, in a currency it does not take, or
     * no key saved: the method says so at the payment step, before an
     * order is made.
     */
    public static function refusal(): string
    {
        Store::language();
        if (Store::secretKey() === '') {
            return Store::text('PM_ORBONI_ERROR_UNAVAILABLE');
        }
        $config = JSFactory::getConfig();
        $currency = strtoupper((string) $config->currency_code_iso);
        if (! Currencies::supports($currency)) {
            return Store::text('PM_ORBONI_ERROR_CURRENCY', $currency);
        }
        if ($currency === 'USD') {
            try {
                $cart = JSFactory::getModel('cart', 'Site');
                $cart->load();
                if (Currencies::minor((float) $cart->getSum(1, 1, 1), 'USD') < Currencies::MIN_USD_CENTS) {
                    return Store::text('PM_ORBONI_ERROR_MINIMUM');
                }
            } catch (\Throwable $e) {
                // The page checks again when it is made.
            }
        }

        return '';
    }

    /**
     * The buyer gave up the payment (the cancel link, the Back button, or
     * back with its page run out): the order cancelled as
     * {@see cancelOrder()} does, and the buyer sent where it stands.
     */
    private static function giveUp(int $orderId, Sync $sync): never
    {
        $outcome = self::cancelOrder($orderId, $sync, Store::text('PM_ORBONI_NOTE_CANCELLED_BY_BUYER'));
        if ($outcome === 'paid' || $outcome === 'kept') {
            self::finish($orderId, '');
        }
        if ($outcome === 'money') {
            self::finish($orderId, self::money($sync) ?? Store::text('PM_ORBONI_RETURN_PROCESSING'));
        }

        JSFactory::getModel('checkout', 'Site')->setSendEndForm(0);
        if ($outcome === 'unread') {
            self::leave(Store::checkoutUrl('5'), Store::text('PM_ORBONI_RETURN_NOT_CANCELLED'), 'warning');
        }
        self::leave(Store::checkoutUrl('5'), Store::text('PM_ORBONI_RETURN_CANCELLED'), 'warning');
    }

    /**
     * The order's pages read, those with nothing on them closed at Orboni
     * and read again, then the order cancelled when none has money on it:
     * 'cancelled', or what stopped it ('paid', 'money', 'closed', 'kept',
     * 'unread'; {@see Sync::cancelUnpaid()}).
     */
    private static function cancelOrder(int $orderId, Sync $sync, string $comment): string
    {
        $state = State::get($orderId);
        if ($state === null || $state['sessions'] === []) {
            return 'kept';
        }
        if ($state['paid_session'] !== '') {
            return 'paid';
        }

        $sync->closing = true;
        try {
            // Read first: a page with money on it is left open, and the order is not cancelled.
            if (Sync::unread($sync->check($orderId))) {
                return 'unread';
            }
            $state = State::get($orderId) ?? $state;
            if ($state['paid_session'] !== '') {
                return 'paid';
            }
            if (self::money($sync) !== null) {
                return 'money';
            }
            if (! $sync->closeAll($orderId) || Sync::unread($sync->check($orderId))) {
                return 'unread';
            }

            return $sync->cancelUnpaid($orderId, $comment);
        } finally {
            $sync->closing = false;
        }
    }

    /**
     * What the buyer is told of money read on one of the order's pages that
     * has not paid it: on its way, held, part paid, or paid and being
     * checked by the store. Null when there is none.
     */
    private static function money(Sync $sync): ?string
    {
        foreach ($sync->read as $session) {
            switch ((string) ($session['payment_status'] ?? '')) {
                case 'processing':
                    return Store::text('PM_ORBONI_RETURN_PROCESSING');

                case 'held':
                case 'paid':
                    return Store::text('PM_ORBONI_RETURN_HELD');

                case 'partially_paid':
                    return Store::text('PM_ORBONI_RETURN_PARTLY');
            }
        }

        return null;
    }

    /**
     * The order and its state, when the address carries the order's own key.
     *
     * @return array{0: int, 1: array<string, mixed>|null}
     */
    private static function fromAddress(): array
    {
        $input = Factory::getApplication()->getInput();
        $orderId = $input->getInt('order', 0);
        $key = $input->getString('key', '');
        $state = $orderId > 0 ? State::get($orderId) : null;
        if ($state === null || $state['token'] === '' || $key === '' || ! hash_equals((string) $state['token'], $key)) {
            return [$orderId, null];
        }

        return [$orderId, $state];
    }

    /**
     * JoomShopping's last page for the order, as its step 7 sends a buyer
     * there after a payment: it ends the checkout and empties the cart.
     */
    private static function finish(int $orderId, string $message): void
    {
        $checkout = JSFactory::getModel('checkout', 'Site');
        $checkout->setSendEndForm(0);
        $checkout->setEndOrderId($orderId);
        $checkout->setMaxStep(10);
        self::leave(Store::checkoutUrl('finish'), $message, 'info');
    }

    /**
     * @param  array<string, mixed>  $order  {@see State::order()}
     * @return array<string, mixed>
     */
    private static function sessionBody(array $order, int $amount, string $currency, string $token): array
    {
        $orderId = (int) $order['order_id'];
        $email = trim((string) $order['email']);
        $query = ['order' => $orderId, 'key' => $token];

        $body = [
            'amount' => $amount,
            'currency' => strtolower($currency),
            'description' => self::fit(Store::items($orderId), 250),
            'details' => self::fit(Store::text('PM_ORBONI_ORDER_AT', (string) $order['order_number'], Store::storeName()), 500),
            'client_reference_id' => (string) $orderId,
            'customer_email' => filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : null,
            'locale' => (string) $order['lang'] !== '' ? (string) $order['lang'] : Factory::getApplication()->getLanguage()->getTag(),
            'success_url' => Store::url('return', $query),
            'cancel_url' => Store::url('cancel', $query),
            'metadata' => [
                'joomshopping_order_id' => (string) $orderId,
                'joomshopping_order_number' => (string) $order['order_number'],
                'joomshopping_site' => Store::siteKey(),
            ],
        ];

        return array_filter($body, static fn ($value) => $value !== null && $value !== '');
    }

    /**
     * The store, the order, the amount and the try. The order's own hash is
     * in it too: a store restored from a backup numbers its orders again, and
     * Orboni keeps a key a day.
     *
     * @param  array<string, mixed>  $order
     */
    private static function idempotencyKey(array $order, int $amount, string $currency, int $attempt): string
    {
        $instance = substr(hash('sha256', (string) $order['order_hash'].'|'.(string) $order['order_date']), 0, 8);

        return \sprintf('jsh-%s-%d-%s-%d%s-%d', Store::siteKey(), (int) $order['order_id'], $instance, $amount, strtolower($currency), $attempt);
    }

    /** At most `$max` characters, cut at a word with an ellipsis. */
    private static function fit(string $text, int $max): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        if (mb_strlen($text) <= $max) {
            return $text;
        }
        $cut = mb_substr($text, 0, $max - 1);
        $space = mb_strrpos($cut, ' ');
        if ($space !== false && $space > $max / 2) {
            $cut = mb_substr($cut, 0, $space);
        }

        return rtrim($cut, ' ,.;:').'…';
    }

    /** A redirect, with a message for the page it leads to. */
    private static function leave(string $url, string $message = '', string $type = 'message'): never
    {
        $app = Factory::getApplication();
        if ($message !== '') {
            $app->enqueueMessage($message, $type);
        }
        $app->redirect($url);
        exit;
    }

    private static function answer(int $code, string $result): never
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        http_response_code($code);
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        echo json_encode(['result' => $result]);
        Factory::getApplication()->close();
        exit;
    }
}
