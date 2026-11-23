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
            try {
                $session = $api->getSession((string) $state['session_id']);
                if (($session['status'] ?? '') === 'open' && \is_string($session['url'] ?? null)
                    && (int) ($session['expires_at'] ?? 0) > time() + self::REUSE_MIN_SECONDS) {
                    return ['url' => (string) $session['url']];
                }
            } catch (ApiException $e) {
                Store::log(\sprintf('Order %d: could not read session %s: %s', $orderId, $state['session_id'], $e->getMessage()), true);
            }
        }

        // Saved first: the return and cancel addresses carry it, and a retry must send the same body.
        $token = $state['token'] !== '' ? (string) $state['token'] : bin2hex(random_bytes(16));
        State::save($orderId, ['token' => $token]);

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
            State::save($orderId, ['attempt' => $attempt]);

            // Below the least Orboni takes: under a network's minimum, or worth under $1 in another currency.
            if ($e->type === 'amount_too_small' || ($e->type === 'invalid_request_error' && $e->param === 'amount')) {
                return ['error' => Store::text('PM_ORBONI_ERROR_MINIMUM')];
            }

            return ['error' => $unavailable];
        }

        if (! isset($session['id'], $session['url']) || ! \is_string($session['id']) || ! \is_string($session['url'])) {
            Store::log(\sprintf('Order %d: Orboni answered without a session id or url.', $orderId), true);

            return ['error' => $unavailable];
        }

        $expires = (int) ($session['expires_at'] ?? 0) > 0 ? (int) $session['expires_at'] : time() + 3600;
        $sessions = $state['sessions'];
        $sessions[] = $session['id'];
        State::save($orderId, [
            'session_id' => $session['id'],
            'url' => $session['url'],
            'sessions' => $sessions,
            'amount' => $amount,
            'currency' => $currency,
            'attempt' => $attempt,
            'expires_at' => $expires,
            'checked_at' => time() - Sync::RECHECK_SECONDS + 600,
            'cancel_at' => 0,
        ]);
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
     * The buyer is back from the payment page: the payment is read once, so
     * the order is right even before the webhook comes (or without one).
     * Paid or money seen: JoomShopping's last page, which ends the checkout.
     * Not yet: back to the page while it is open. Ran out unpaid: the order
     * is cancelled and the buyer is back at checkout with the cart.
     */
    public static function buyerReturn(): void
    {
        Store::language();
        [$orderId, $state] = self::fromAddress();
        if ($state === null) {
            self::leave(Store::cartUrl(), Store::text('PM_ORBONI_RETURN_UNKNOWN'), 'warning');
        }

        $session = $state['paid_session'] === '' ? self::readCurrent($orderId, $state) : null;
        if ($session !== null) {
            Sync::applyLocked($orderId, $session);
            $state = State::get($orderId) ?? $state;
        }

        $payment = (string) ($session['payment_status'] ?? '');
        if ($state['paid_session'] !== '' || \in_array($payment, ['processing', 'held', 'partially_paid'], true)) {
            $message = match (true) {
                $state['paid_session'] !== '' => '',
                $payment === 'held' => Store::text('PM_ORBONI_RETURN_HELD'),
                $payment === 'partially_paid' => Store::text('PM_ORBONI_RETURN_PARTLY'),
                default => Store::text('PM_ORBONI_RETURN_PROCESSING'),
            };
            self::finish($orderId, $message);
        }
        if (($session['status'] ?? '') === 'open' && \is_string($session['url'] ?? null)) {
            self::leave((string) $session['url']);
        }

        self::cancelLink();
    }

    /**
     * The buyer left the payment page ("Cancel and go back", or "Back to the
     * store" once it ran out): the page is closed, so money that still comes
     * is held for the merchant instead of paying a cancelled order; the order
     * is cancelled and the buyer is back at checkout with the cart.
     */
    public static function cancelLink(): void
    {
        Store::language();
        [$orderId, $state] = self::fromAddress();
        if ($state === null) {
            self::leave(Store::cartUrl(), Store::text('PM_ORBONI_RETURN_UNKNOWN'), 'warning');
        }

        $outcome = self::closeAndCancel($orderId, $state, Store::text('PM_ORBONI_NOTE_CANCELLED_BY_BUYER'));
        if ($outcome === 'paid') {
            self::finish($orderId, '');
        }
        if ($outcome === 'money') {
            self::finish($orderId, Store::text('PM_ORBONI_RETURN_PROCESSING'));
        }

        JSFactory::getModel('checkout', 'Site')->setSendEndForm(0);
        self::leave(Store::checkoutUrl('5'), Store::text('PM_ORBONI_RETURN_CANCELLED'), 'warning');
    }

    /**
     * JoomShopping is about to cancel the order itself: the buyer came back
     * to step 6 with the browser's Back button. The page is closed first; if
     * money is already on it, the cancel is stopped and the buyer sees where
     * the payment stands instead.
     */
    public static function beforeCancel(int $orderId): void
    {
        if (self::$cancelling) {
            return;
        }
        Store::language();
        $state = State::get($orderId);
        if ($state === null || $state['session_id'] === '') {
            return;
        }
        if ($state['paid_session'] !== '') {
            // Paid already: nothing to cancel.
            self::finish($orderId, '');
        }

        $session = self::close($orderId, $state);
        if ($session === null) {
            return;
        }
        $money = ($session['status'] ?? '') === 'complete' || ($session['payment_status'] ?? '') !== 'unpaid';
        if ($money) {
            Sync::applyLocked($orderId, $session);
            self::finish($orderId, ($session['status'] ?? '') === 'complete' ? '' : Store::text('PM_ORBONI_RETURN_PROCESSING'));
        }

        Sync::locked($orderId, static function (array $state) use ($orderId, $session): void {
            if ($state['session_id'] === (string) ($session['id'] ?? '') && $state['paid_session'] === '') {
                State::save($orderId, ['state' => $session['id'].':expired:unpaid', 'finished' => true]);
                Store::note($orderId, Store::text('PM_ORBONI_NOTE_CANCELLED_BY_BUYER'));
            }
        });
    }

    /**
     * An order cancelled in the admin closes its open page, so money that
     * still comes is held for the merchant's review instead of paying it.
     */
    public static function closedByStore(int $orderId): void
    {
        $state = State::get($orderId);
        if ($state === null || $state['session_id'] === '' || $state['paid_session'] !== '' || $state['finished']
            || ! Store::isClosed($state['order'])) {
            return;
        }
        $session = self::close($orderId, $state);
        if ($session !== null) {
            Sync::applyLocked($orderId, $session);
        }
        State::save($orderId, ['finished' => true]);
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
     * secret saved, Orboni not answering, the order busy) — Orboni retries.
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

        try {
            $session = (new Api(Store::secretKey()))->getSession($id);
        } catch (ApiException $e) {
            Store::log(\sprintf('Webhook %s, order %d: could not read session %s back: %s', $type, $orderId, $id, $e->getMessage()), true);
            self::answer(503, 'retry_later');
        }

        $taken = Sync::applyLocked($orderId, $session, $type, (string) ($event['id'] ?? ''));
        if ($taken === null) {
            self::answer(503, 'busy');
        }
        self::remember($orderId, $session);

        Store::log(\sprintf('Webhook %s, order %d: %s.', $type, $orderId, $taken ? 'applied' : 'already taken'));
        self::answer(200, $taken ? 'received' : 'duplicate');
    }

    /**
     * The cron address (the settings show it): reads back the payment pages
     * still open, in case a webhook was lost, and cancels orders whose page
     * ran out unpaid longer ago than the settings' hours. Its key is made
     * from the secret key, so nobody without it can make the store call
     * Orboni.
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

        $api = new Api($secret);
        $read = 0;
        foreach (State::open(self::CRON_BATCH) as $orderId) {
            $state = State::get($orderId);
            State::save($orderId, ['checked_at' => time()]);
            if ($state === null || $state['session_id'] === '') {
                continue;
            }
            $read++;

            try {
                $session = $api->getSession((string) $state['session_id']);
            } catch (ApiException $e) {
                Store::log(\sprintf('Order %d: the cron could not read session %s: %s', $orderId, $state['session_id'], $e->getMessage()), true);

                continue;
            }

            Sync::applyLocked($orderId, $session);
            self::remember($orderId, $session);
        }

        $cancelled = 0;
        foreach (State::due(self::CRON_BATCH) as $orderId) {
            State::save($orderId, ['cancel_at' => 0]);
            $state = State::get($orderId);
            if ($state === null || $state['session_id'] === '') {
                continue;
            }

            try {
                $session = $api->getSession((string) $state['session_id']);
            } catch (ApiException $e) {
                // Asked again at the next run.
                State::save($orderId, ['cancel_at' => time()]);
                Store::log(\sprintf('Order %d: the cron could not read session %s: %s', $orderId, $state['session_id'], $e->getMessage()), true);

                continue;
            }

            $done = Sync::locked($orderId, static function (array $state) use ($orderId, $session): bool {
                if (Sync::cancelUnpaid($orderId, $state, $session, Store::text('PM_ORBONI_NOTE_CANCELLED_UNPAID', Store::unpaidHours()))) {
                    return true;
                }
                Sync::apply($orderId, $state, $session);

                return false;
            });
            $cancelled += $done ? 1 : 0;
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
     * Closes the order's current page and cancels the order when nothing
     * came to it: 'cancelled', 'paid' (it was paid meanwhile), 'money' (some
     * came: the order waits) or 'kept' (nothing to do, or Orboni not reached).
     *
     * @param  array<string, mixed>  $state
     */
    private static function closeAndCancel(int $orderId, array $state, string $comment): string
    {
        if ($state['paid_session'] !== '') {
            return 'paid';
        }
        if ($state['session_id'] === '' || Store::isClosed($state['order'])) {
            return 'kept';
        }
        $session = self::close($orderId, $state);
        if ($session === null) {
            return 'kept';
        }

        $outcome = Sync::locked($orderId, static function (array $state) use ($orderId, $session, $comment): string {
            if (Sync::cancelUnpaid($orderId, $state, $session, $comment)) {
                return 'cancelled';
            }
            Sync::apply($orderId, $state, $session);

            return 'kept';
        });
        $state = State::get($orderId) ?? $state;
        if ($state['paid_session'] !== '') {
            return 'paid';
        }
        if (($session['payment_status'] ?? '') !== 'unpaid') {
            return 'money';
        }

        return (string) $outcome;
    }

    /**
     * The order's current page closed at Orboni, as it is afterwards (one
     * already paid stays paid). Null when Orboni could not be asked.
     *
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>|null
     */
    private static function close(int $orderId, array $state): ?array
    {
        $secret = Store::secretKey();
        if ($secret === '' || $state['session_id'] === '') {
            return null;
        }
        $api = new Api($secret);

        try {
            return $api->expireSession((string) $state['session_id']);
        } catch (ApiException $e) {
            Store::log(\sprintf('Order %d: could not close session %s: %s', $orderId, $state['session_id'], $e->getMessage()), true);

            return self::readCurrent($orderId, $state);
        }
    }

    /**
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>|null
     */
    private static function readCurrent(int $orderId, array $state): ?array
    {
        $secret = Store::secretKey();
        if ($secret === '' || $state['session_id'] === '') {
            return null;
        }

        try {
            return (new Api($secret))->getSession((string) $state['session_id']);
        } catch (ApiException $e) {
            Store::log(\sprintf('Order %d: could not read session %s: %s', $orderId, $state['session_id'], $e->getMessage()), true);

            return null;
        }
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
     * The page's address and close time, kept for a later return.
     *
     * @param  array<string, mixed>  $session
     */
    private static function remember(int $orderId, array $session): void
    {
        if (isset($session['url'], $session['expires_at']) && \is_string($session['url'])) {
            $state = State::get($orderId);
            if ($state !== null && $state['session_id'] === (string) ($session['id'] ?? '')) {
                State::save($orderId, ['url' => $session['url'], 'expires_at' => (int) $session['expires_at']]);
            }
        }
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
