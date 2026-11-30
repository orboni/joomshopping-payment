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
use Joomla\Database\DatabaseInterface;

/**
 * The one place an order changes for a payment: the webhook, the buyer's
 * return, the cancel link, the Back button, the pay step opened again and
 * the cron all come here. Under the order's lock each payment page is read
 * as Orboni shows it now, and the order follows it, whatever arrives first,
 * twice or out of order.
 *
 * - complete + paid → the "paid" status (Paid by default): the order placed,
 *   as JoomShopping places it after any payment;
 * - on its way (processing), held for the merchant's review, or part paid
 *   → the "waiting" status (Pending): placed, so the store sees it, and a
 *   line in its history;
 * - expired with nothing paid → a line; cancelled after the settings' hours
 *   by the cron, once every page of the order is read and none has money on
 *   it, so a payment sent at the last minute still finds it;
 * - a paid order goes back to waiting only when Orboni says money that paid
 *   it left the chain (the `payment_reversed` event, or the page's
 *   `review_reason`); nothing else downgrades it. Whichever of its pages is
 *   paid in full after that pays it again;
 * - an order whose status was changed in the store before its payment came
 *   is paid all the same, with a word to check it was not paid twice; one
 *   set further by hand keeps its status, one cancelled stays cancelled.
 *
 * Each change is the package's row, JoomShopping's work and a line of the
 * order's history in one transaction ({@see step()}): what was not all done
 * is done by the next call, which Orboni makes by sending the webhook again,
 * the buyer by coming back, or the cron, for three days after the page
 * closed (two after a payment). The webhook's event is taken last.
 */
class Sync
{
    public const REVERSED = 'checkout.session.payment_reversed';

    public const EXTRA = 'checkout.session.extra_received';

    /** Webhook events remembered per order, so a retry or a replay adds nothing twice. */
    public const EVENTS_KEPT = 30;

    /** The order's newest pages that are read back. */
    public const PAGES_READ = 10;

    /** Seconds between two reads of the same order by the cron. */
    public const RECHECK_SECONDS = 3000;

    /** An unpaid order is read back until this long after its page closed. */
    public const OPEN_SECONDS = 259200;

    /** A paid order, or one whose payment left the chain, is read back this long… */
    public const SETTLED_SECONDS = 172800;

    /** …every this many seconds. */
    public const SETTLED_RECHECK_SECONDS = 21600;

    /** What a call did: the page was applied. */
    public const RECEIVED = 'received';

    /** The event was taken before. */
    public const DUPLICATE = 'duplicate';

    /** Not this order's page, or no such order. */
    public const NONE = 'ignored';

    /** Another request has the order. */
    public const BUSY = 'busy';

    /** Orboni could not be asked, or no secret key is saved. */
    public const UNAVAILABLE = 'unavailable';

    /** JoomShopping did not save it all: the next call does the rest. */
    public const FAILED = 'failed';

    /** A page that was paid while another paid the order. */
    public const TWICE = 'twice';

    /** Seconds a request waits for another holding the same order. */
    public const LOCK_WAIT = 5;

    /** Orboni's network keys as people write them; a network added later reads as its key. */
    public const CHAIN_NAMES = [
        'tron' => 'TRON', 'ethereum' => 'Ethereum', 'bsc' => 'BNB Chain', 'solana' => 'Solana', 'ton' => 'TON',
        'polygon' => 'Polygon', 'base' => 'Base', 'arbitrum' => 'Arbitrum', 'optimism' => 'Optimism',
        'avalanche' => 'Avalanche', 'bitcoin' => 'Bitcoin', 'litecoin' => 'Litecoin', 'dogecoin' => 'Dogecoin',
        'bitcoincash' => 'Bitcoin Cash', 'xrp' => 'XRP Ledger', 'stellar' => 'Stellar',
    ];

    /**
     * The pages read back in this request, by id, as Orboni showed them.
     *
     * @var array<string, array<string, mixed>>
     */
    public array $read = [];

    /**
     * Set while the order is being cancelled (the buyer left, the cron gave
     * up): its page that ran out is not noted as such, the cancel follows.
     */
    public bool $closing = false;

    /** The lock this request holds while it works on an order. */
    private string $lock = '';

    /**
     * The step whose transaction is open, finished by finish() if another
     * extension ends the request inside it.
     *
     * @var array<string, mixed>|null
     */
    private static ?array $open = null;

    private static bool $guard = false;

    /**
     * One of the order's pages, as Orboni shows it now, onto the order.
     *
     * @param  string  $event  the webhook's type, when a webhook brought it
     * @param  string  $eventId  the webhook event's id, when a webhook brought it
     * @return string one of the constants above
     */
    public function sync(int $orderId, string $sessionId, string $event = '', string $eventId = ''): string
    {
        return $this->locked($orderId, function (array $state) use ($orderId, $sessionId, $event, $eventId): string {
            if (! \in_array($sessionId, $state['sessions'], true)) {
                return self::NONE;
            }
            if ($eventId !== '' && \in_array($eventId, $state['events'], true)) {
                return self::DUPLICATE;
            }

            $session = $this->api()->getSession($sessionId);
            $this->read[$sessionId] = $session;
            if (! self::belongs($orderId, $state, $session)) {
                Store::log(\sprintf('Order %d: session %s is not this order\'s; left alone.', $orderId, (string) ($session['id'] ?? '')), true);

                return self::NONE;
            }

            $this->apply($orderId, $state, $session, $event);

            $state = State::get($orderId) ?? $state;
            $fields = [];
            // The current page's address and close time, kept for a later return.
            if ($sessionId === $state['session_id'] && \is_string($session['url'] ?? null)) {
                $fields['url'] = $session['url'];
            }
            if ($sessionId === $state['session_id'] && (int) ($session['expires_at'] ?? 0) > 0) {
                $fields['expires_at'] = (int) $session['expires_at'];
            }
            if ($eventId !== '') {
                $fields['events'] = \array_slice(array_merge($state['events'], [$eventId]), -self::EVENTS_KEPT);
            }
            if ($fields !== []) {
                State::save($orderId, $fields);
            }

            return self::RECEIVED;
        });
    }

    /**
     * The order's newest pages, the oldest of them first: a buyer may have
     * paid any of them. Stops at the first Orboni does not answer for.
     *
     * @return string NONE for an order with no page, BUSY, UNAVAILABLE or
     *                FAILED when a page could not be applied, RECEIVED otherwise
     */
    public function check(int $orderId): string
    {
        $state = State::get($orderId);
        if ($state === null || $state['sessions'] === []) {
            return self::NONE;
        }

        $failed = '';
        foreach (\array_slice($state['sessions'], -self::PAGES_READ) as $sessionId) {
            $one = $this->sync($orderId, (string) $sessionId);
            if (\in_array($one, [self::BUSY, self::UNAVAILABLE, self::FAILED], true)) {
                $failed = $one;
            }
            if ($one === self::UNAVAILABLE) {
                break;
            }
        }

        return $failed !== '' ? $failed : self::RECEIVED;
    }

    /**
     * Whether a call's result means the order's pages were not all read and
     * applied.
     */
    public static function unread(string $result): bool
    {
        return \in_array($result, [self::BUSY, self::UNAVAILABLE, self::FAILED], true);
    }

    /**
     * The fields given saved under the order's lock, with the page added to
     * its pages when one is named: a sync running meanwhile keeps its
     * changes, and the page is never lost.
     *
     * @param  array<string, mixed>  $fields
     */
    public function put(int $orderId, array $fields, string $sessionId = ''): void
    {
        $db = self::db();
        $name = $this->lockName($orderId);
        try {
            $got = (int) $db->setQuery('SELECT GET_LOCK('.$db->quote($name).', '.self::LOCK_WAIT.')')->loadResult() === 1;
        } catch (\Throwable $e) {
            $got = false;
        }

        try {
            if ($sessionId !== '') {
                $state = State::get($orderId);
                $fields['sessions'] = array_merge($state !== null ? $state['sessions'] : [], [$sessionId]);
            }
            State::save($orderId, $fields);
        } finally {
            if ($got) {
                $this->release($name);
            }
        }
    }

    /**
     * Closes the order's newest pages at Orboni, so money that still comes
     * to one is held for the merchant's review instead of paying an order
     * that is given up: those read with nothing on them, or, with
     * `$withMoney`, every one not paid. False when Orboni could not be
     * asked.
     */
    public function closeAll(int $orderId, bool $withMoney = false): bool
    {
        $state = State::get($orderId);
        if ($state === null || $state['sessions'] === []) {
            return true;
        }

        try {
            $api = $this->api();
            foreach (\array_slice($state['sessions'], -self::PAGES_READ) as $sessionId) {
                $known = (string) ($state['states'][$sessionId] ?? '');
                $read = $this->read[$sessionId] ?? null;
                if (str_starts_with($known, 'complete:') || $known === self::TWICE
                    || (! $withMoney && (! \is_array($read) || ($read['payment_status'] ?? '') !== 'unpaid'))) {
                    continue;
                }
                $api->expireSession((string) $sessionId);
            }
        } catch (ApiException $e) {
            Store::log(\sprintf('Order %d: its payment pages could not be closed: %s', $orderId, $e->getMessage()), true);

            return false;
        }

        return true;
    }

    /**
     * After {@see check()}: the order cancelled when it was not paid, still
     * waits for its payment, and none of its pages read has money on it,
     * each of them closed. Otherwise what stops it: 'paid', 'money' (some
     * arrived on one of its pages: the order waits), 'closed' (cancelled or
     * failed already), 'kept' (moved on in the store, or to another way to
     * pay) or 'unread' (a page not read, the order busy, or not all saved).
     */
    public function cancelUnpaid(int $orderId, string $comment): string
    {
        $outcome = 'kept';
        $result = $this->locked($orderId, function (array $state) use ($orderId, $comment, &$outcome): string {
            $order = $state['order'];
            if ($state['paid_session'] !== '') {
                $outcome = 'paid';

                return self::RECEIVED;
            }
            foreach (\array_slice($state['sessions'], -self::PAGES_READ) as $sessionId) {
                $session = $this->read[$sessionId] ?? null;
                if ($session === null || ($session['status'] ?? '') === 'open') {
                    $outcome = 'unread';

                    return self::RECEIVED;
                }
                if (($session['payment_status'] ?? '') !== 'unpaid' || ($session['status'] ?? '') === 'complete') {
                    $outcome = 'money';

                    return self::RECEIVED;
                }
            }
            if (Store::isClosed($order)) {
                $outcome = 'closed';

                return self::RECEIVED;
            }
            $current = $this->read[$state['session_id']] ?? null;
            if (! Store::isOurs($order) || ! Store::isWaiting($order) || $current === null) {
                return self::RECEIVED;
            }

            $this->step($orderId, $state, $current, Store::statusCancelled(), $comment, 'cancel', ['finished' => true, 'cancel_at' => 0]);
            Store::log(\sprintf('Order %d cancelled, left unpaid on %s.', $orderId, (string) $current['id']));
            $outcome = 'cancelled';

            return self::RECEIVED;
        });

        return self::unread($result) ? 'unread' : $outcome;
    }

    /**
     * Made for this order by this store: one of the order's own pages, its
     * id as the reference, this site's key in the metadata.
     *
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $session
     */
    public static function belongs(int $orderId, array $state, array $session): bool
    {
        $id = (string) ($session['id'] ?? '');
        $metadata = isset($session['metadata']) && \is_array($session['metadata']) ? $session['metadata'] : [];

        return $id !== ''
            && \in_array($id, $state['sessions'], true)
            && (string) ($session['client_reference_id'] ?? '') === (string) $orderId
            && (string) ($metadata['joomshopping_site'] ?? '') === Store::siteKey();
    }

    /**
     * What the order costs now, in the smallest unit of its currency.
     *
     * @param  array<string, mixed>  $order
     * @return array{0: int, 1: string}
     */
    public static function due(array $order): array
    {
        $currency = strtoupper(trim((string) $order['currency_code_iso']));

        return [Currencies::minor((float) $order['order_total'], $currency), $currency];
    }

    /**
     * The work with the order's row and the order, under a database lock:
     * the webhook, the buyer's return and the cron can land in the same
     * second.
     *
     * @param  callable(array<string, mixed>): string  $work
     */
    private function locked(int $orderId, callable $work): string
    {
        $db = self::db();
        $name = $this->lockName($orderId);
        try {
            if ((int) $db->setQuery('SELECT GET_LOCK('.$db->quote($name).', '.self::LOCK_WAIT.')')->loadResult() !== 1) {
                return self::BUSY;
            }
        } catch (\Throwable $e) {
            Store::log(\sprintf('Order %d: it could not be locked: %s', $orderId, $e->getMessage()), true);

            return self::FAILED;
        }
        $this->lock = $name;

        try {
            $state = State::get($orderId);
            if ($state === null || ! $state['exists']) {
                return self::NONE;
            }

            return $work($state);
        } catch (ApiException $e) {
            Store::log(\sprintf('Order %d: Orboni could not be asked: %s', $orderId, $e->getMessage()), true);

            return self::UNAVAILABLE;
        } catch (\Throwable $e) {
            Store::log(\sprintf('Order %d: not all was saved, the next call does the rest: %s', $orderId, $e->getMessage()), true);

            return self::FAILED;
        } finally {
            $this->lock = '';
            $this->release($name);
        }
    }

    /** @throws ApiException when no secret key is saved */
    private function api(): Api
    {
        $secret = Store::secretKey();
        if ($secret === '') {
            throw new ApiException('no secret key is saved', 'not_configured', 0);
        }

        return new Api($secret);
    }

    /**
     * "status:payment_status".
     *
     * @param  array<string, mixed>  $session
     */
    private function state(array $session): string
    {
        return (string) ($session['status'] ?? '').':'.(string) ($session['payment_status'] ?? '');
    }

    /**
     * @param  array<string, mixed>  $state  {@see State::get()}
     * @param  array<string, mixed>  $session  Orboni's checkout session object
     * @param  string  $event  the webhook's type, when a webhook brought it
     */
    private function apply(int $orderId, array $state, array $session, string $event): void
    {
        Store::language();
        if ($state['paid_session'] !== '') {
            $this->afterPaid($orderId, $state, $session, $event);

            return;
        }

        $id = (string) $session['id'];
        $now = $this->state($session);
        $last = (string) ($state['states'][$id] ?? '');
        if ($last === $now) {
            return;
        }
        $order = $state['order'];

        // An admin moved the order to another way to pay.
        if (! Store::isOurs($order)) {
            if ($now === 'complete:paid') {
                $this->step($orderId, $state, $session, null, Store::text('PM_ORBONI_NOTE_OTHER_METHOD', $id, Currencies::money($session, 'amount_received')),
                    null, ['finished' => true], '', null, true);
                Store::log(\sprintf('Order %d: paid by session %s, but the order now uses another method.', $orderId, $id), true);
            } else {
                $this->keep($orderId, $state, $session);
            }

            return;
        }

        if ($now === 'complete:paid') {
            // A page paid while another paid the order pays it once that one is taken back.
            $this->complete($orderId, $state, $session);

            return;
        }

        $status = (string) ($session['status'] ?? '');
        switch ((string) ($session['payment_status'] ?? '')) {
            case 'processing':
                $this->wait($orderId, $state, $session, Store::text('PM_ORBONI_NOTE_PROCESSING'));

                return;

            case 'held':
                $this->wait($orderId, $state, $session, Store::text('PM_ORBONI_NOTE_HELD', (string) ($session['review_reason'] ?? '—')));

                return;

            case 'partially_paid':
                $this->wait($orderId, $state, $session, Store::text(
                    $status === 'expired' ? 'PM_ORBONI_NOTE_PARTLY_CLOSED' : 'PM_ORBONI_NOTE_PARTLY',
                    Currencies::money($session, 'amount_received'),
                    Currencies::money($session, 'amount_due')
                ));

                return;
        }

        // What was on its way is no longer on the chain, and nothing is paid.
        $gone = (explode(':', $last, 2)[1] ?? '') === 'processing';
        $closed = Store::isClosed($order);

        // An older page of the order running out says nothing about the current one.
        if ($status === 'expired' && $id === $state['session_id'] && ! $closed) {
            if ($this->closing) {
                // Being cancelled: noted with the cancel, or by the next read if it is not.
                return;
            }
            $hours = Store::unpaidHours();
            $this->step($orderId, $state, $session, null,
                ($gone ? Store::text('PM_ORBONI_NOTE_GONE').' ' : '').($hours > 0 ? Store::text('PM_ORBONI_NOTE_EXPIRED', $hours) : Store::text('PM_ORBONI_NOTE_EXPIRED_KEPT')),
                null, $hours > 0 && $state['cancel_at'] === 0 ? ['cancel_at' => time() + $hours * 3600] : []);

            return;
        }
        if ($gone && ! $closed) {
            $this->step($orderId, $state, $session, null, Store::text('PM_ORBONI_NOTE_GONE'));

            return;
        }

        $this->keep($orderId, $state, $session);
    }

    /**
     * Paid in full: the paid status, and the payment among the order's
     * transactions.
     *
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $session
     */
    private function complete(int $orderId, array $state, array $session): void
    {
        $id = (string) $session['id'];
        $order = $state['order'];
        $asked = (int) ($session['amount_total'] ?? 0);
        $askedIn = strtoupper((string) ($session['currency'] ?? ''));
        [$due, $currency] = self::due($order);
        $note = $this->paidNote($session);
        $fields = ['paid_session' => $id, 'finished' => true, 'settled_at' => time()];

        if (Store::isClosed($order)) {
            // Kept, so that what Orboni says next about this money reads as after payment.
            $this->step($orderId, $state, $session, null, Store::text('PM_ORBONI_NOTE_PAID_AFTER_CANCEL', $note), null, $fields, '', null, true);
            Store::log(\sprintf('Order %d was paid by session %s after it was cancelled.', $orderId, $id), true);

            return;
        }

        // The order was edited to cost more (or another currency) after the buyer was sent to pay.
        if ($askedIn !== $currency || $asked < $due) {
            $this->wait($orderId, $state, $session, Store::text(
                'PM_ORBONI_NOTE_TOTAL_CHANGED',
                Currencies::format($asked, $askedIn),
                Currencies::format($due, $currency)
            ));
            Store::log(\sprintf('Order %d totals %s, but session %s asked %s; not marked paid.', $orderId, Currencies::format($due, $currency), $id, Currencies::format($asked, $askedIn)), true);

            return;
        }

        $current = (int) $order['order_status'];
        $moves = Store::isWaiting($order);
        // 1.0.1 and before kept no status: what they left was the new order's or the waiting one.
        $byHand = $state['left_status'] > 0 ? $current !== $state['left_status'] : ! $moves;
        if ($byHand) {
            // Its status changed in the store, not by this package: it may have been paid another way.
            $note .= ' '.Store::text('PM_ORBONI_NOTE_BY_HAND');
        }

        if ($moves) {
            $this->step($orderId, $state, $session, Store::statusPaid(), $note, 'pay', $fields, '', $this->details($session));
        } else {
            // Set further by hand (confirmed, shipped…) before the money came: kept as it is, nobody mailed.
            $this->step($orderId, $state, $session, null, $note, null, $fields, '', $this->details($session), true);
        }
        Store::log(\sprintf('Order %d: paid by session %s.', $orderId, $id));
    }

    /**
     * Money on its way, held or short: the waiting status, which places an
     * order not placed yet; one already further along gets the line only.
     *
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $session
     */
    private function wait(int $orderId, array $state, array $session, string $comment): void
    {
        $order = $state['order'];
        if (Store::isClosed($order)) {
            $this->step($orderId, $state, $session, null, $comment, null, [], '', null, true);

            return;
        }
        if (! (int) $order['order_created'] || (int) $order['order_status'] === Store::defaultStatus()) {
            $this->step($orderId, $state, $session, Store::statusWaiting(), $comment, 'pay');

            return;
        }
        $this->step($orderId, $state, $session, null, $comment);
    }

    /**
     * What Orboni says of an order already paid. A page that only reads as
     * not paid changes nothing: money left the chain when Orboni says so.
     *
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $session
     */
    private function afterPaid(int $orderId, array $state, array $session, string $event): void
    {
        $id = (string) $session['id'];
        $now = $this->state($session);
        $last = (string) ($state['states'][$id] ?? '');
        $paidHere = $now === 'complete:paid';
        $new = ($last === self::TWICE ? 'complete:paid' : $last) !== $now;

        if ($state['paid_session'] !== $id) {
            if ($paidHere && $new) {
                // Another of the order's pages was paid too: the buyer paid twice.
                $this->step($orderId, $state, $session, null, Store::text('PM_ORBONI_NOTE_PAID_TWICE', $id, Currencies::money($session, 'amount_received')),
                    null, [], self::TWICE);
                Store::log(\sprintf('Order %d was paid twice, again by session %s.', $orderId, $id), true);
            } elseif ($new && $last !== self::TWICE) {
                $this->keep($orderId, $state, $session);
            }

            return;
        }

        $left = ! $paidHere && ($event === self::REVERSED || (string) ($session['review_reason'] ?? '') === 'reversed');
        if ($left && $new) {
            // Unpaid again here, so the page that is paid in full next, this one or another, pays it.
            $comment = Store::text('PM_ORBONI_NOTE_REVERSED', Currencies::money($session, 'amount_received'));
            $fields = ['paid_session' => '', 'finished' => false, 'settled_at' => time()];
            if (Store::isClosed($state['order'])) {
                $this->step($orderId, $state, $session, null, $comment, null, $fields);
            } else {
                $this->step($orderId, $state, $session, Store::statusWaiting(), $comment, 'pay', $fields);
            }
            Store::log(\sprintf('Order %d: money that paid it left the chain (session %s).', $orderId, $id), true);
        } elseif ($new) {
            $this->keep($orderId, $state, $session);
        }

        if ($event === self::EXTRA) {
            Store::note($orderId, Store::text('PM_ORBONI_NOTE_EXTRA', Currencies::money($session, 'amount_received')));
        }
    }

    /**
     * Keeps what was applied for the page, with nothing for the order.
     *
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $session
     */
    private function keep(int $orderId, array $state, array $session): void
    {
        State::save($orderId, ['states' => [(string) $session['id'] => $this->state($session)] + $state['states']]);
    }

    /**
     * A change of the order, in one transaction: what this package keeps
     * of the page first, then JoomShopping's work as its step 7 does it for
     * a payment (`$kind` 'pay': the status, the order placed, its coupon) or
     * as its own cancel does it ('cancel'), the payment among the order's
     * transactions, the package's line in the order's history, and last
     * JoomShopping's change of status (the stock, its own line, its mails,
     * its events) and, for an order placed now, its order mail. `$status`
     * null is a line under the status the order has.
     *
     * JoomShopping's tables say a refused row only by their answer, and its
     * code goes on after one, so the step counts only when the order has
     * the status, the package's line is there and, when JoomShopping changed
     * the status, its own line too (written after the stock, before the
     * mails). A mark saved before it names the package's line: when what
     * JoomShopping writes was kept and the package's row was not, the next
     * call finds it by the mark and saves only the rest, so the buyer is
     * never mailed twice. Another extension failing after JoomShopping's
     * own line was written leaves the step kept.
     *
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $session
     * @param  array<string, mixed>  $fields  saved with it
     * @param  string  $kept  what is kept as applied, the page's state if empty
     * @param  array<string, mixed>|null  $transaction  the payment's details, kept among the order's transactions
     * @param  bool  $visible  the order placed for the store to see, its status as it is
     */
    private function step(int $orderId, array $state, array $session, ?int $status, string $comment, ?string $kind = null, array $fields = [], string $kept = '', ?array $transaction = null, bool $visible = false): void
    {
        $db = self::db();
        $config = JSFactory::getConfig();
        $id = (string) $session['id'];
        $now = $this->state($session);
        $order = $state['order'];
        $current = (int) $order['order_status'];
        $kind = $status !== null ? ($kind ?? 'pay') : null;
        $target = $status ?? $current;
        $fields['states'] = [$id => $kept !== '' ? $kept : $now] + $state['states'];
        $fields['step'] = '';
        if ($status !== null) {
            $fields['left_status'] = $target;
        }
        $place = $kind === 'pay' && ! \in_array($target, (array) $config->payment_status_no_create_order);
        // JoomShopping writes its own line when it changes the status, or places the order.
        $theirs = $kind === 'cancel' || ($kind === 'pay' && (($place && ! (int) $order['order_created']) || $target !== $current));

        $mark = explode('|', $state['step']);
        if (\count($mark) === 4 && $mark[0] === $id && $mark[1] === $now && $this->written($orderId, (int) $mark[2], $mark[3], $target, $theirs)) {
            State::save($orderId, $fields);

            return;
        }

        $since = $this->lastHistoryId($orderId);
        $hash = sha1($comment);
        State::save($orderId, ['step' => implode('|', [$id, $now, $since, $hash])]);

        self::$open = ['sync' => $this, 'order' => $orderId, 'since' => $since, 'hash' => $hash, 'status' => $target, 'theirs' => $theirs, 'placing' => false];
        if (! self::$guard) {
            self::$guard = true;
            register_shutdown_function([self::class, 'finish']);
        }

        $db->transactionStart(true);
        try {
            // First, so a row the database refuses stops the step before JoomShopping mails anyone.
            State::save($orderId, $fields);
        } catch (\Throwable $e) {
            self::$open = null;
            $db->transactionRollback(true);

            throw $e;
        }

        $failure = null;
        $placing = false;
        try {
            $previous = $current;
            $created = (bool) (int) $order['order_created'];
            if ($kind !== null) {
                [$previous, $created] = Store::moveTo($orderId, $target, $place);
                if ($place && ! $created) {
                    Store::useCoupon($orderId);
                }
            }
            if ($visible) {
                Store::makeVisible($orderId);
            }
            if ($transaction !== null) {
                Store::transaction($orderId, $id, $target, $transaction);
            }
            Store::line($orderId, $target, $comment);

            if ($kind === 'pay' && $place && ! $created) {
                $placing = true;
                self::$open['placing'] = true;
                Store::changeStatus($orderId, $target, 0, $previous, 1);
            } elseif ($kind === 'pay' && $previous !== $target) {
                $email = $created && ! \in_array($target, (array) $config->payment_status_no_send_mail_status);
                Store::changeStatus($orderId, $target, $email ? 1 : 0, $previous, $email ? 1 : 0);
            } elseif ($kind === 'cancel') {
                $send = $created ? 1 : 0;
                Store::changeStatus($orderId, $target, $send, $previous, $send);
                Store::cancelled($orderId, $target, $send);
            }
        } catch (\Throwable $e) {
            $failure = $e;
        }
        // The order mail once JoomShopping's own line is there, though an extension failed after it.
        if ($placing && ($failure === null || $this->written($orderId, $since, $hash, $target, $theirs))) {
            try {
                Store::orderMail($orderId);
            } catch (\Throwable $e) {
                $failure = $failure ?? $e;
            }
        }

        try {
            if (! $this->written($orderId, $since, $hash, $target, $theirs) || ! $this->holdsLock()) {
                throw $failure ?: new \RuntimeException('JoomShopping did not save the order\'s status and history');
            }
            $db->transactionCommit(true);
        } catch (\Throwable $e) {
            self::$open = null;
            $db->transactionRollback(true);

            throw $e;
        }
        self::$open = null;

        if ($failure !== null) {
            Store::log(\sprintf('Order %d: JoomShopping saved it, then another extension failed: %s', $orderId, $failure->getMessage()), true);
        }
    }

    /**
     * Another extension ended the request inside a step: kept whole when
     * JoomShopping saved the order, with the order mail of an order placed
     * by it, or none of it. On the test's Joomla 5.4
     * the database connection was gone by then (Joomla connected again),
     * and the open transaction with it: nothing is kept, and the answer is
     * a 503, so Orboni sends the webhook again.
     */
    public static function finish(): void
    {
        $open = self::$open;
        self::$open = null;
        if ($open === null) {
            return;
        }

        $db = self::db();
        try {
            if ($open['sync']->written($open['order'], $open['since'], $open['hash'], $open['status'], $open['theirs'])) {
                $db->transactionCommit(true);
                Store::log(\sprintf('Order %d: another extension ended the request after JoomShopping saved it; kept.', $open['order']), true);
                // The order mail the step would have sent next.
                if ($open['placing']) {
                    Store::orderMail($open['order']);
                }
            } else {
                $db->transactionRollback(true);
                if (! headers_sent()) {
                    http_response_code(503);
                }
                Store::log(\sprintf('Order %d: another extension ended the request inside the step; nothing kept, the next call does it.', $open['order']), true);
            }
        } catch (\Throwable $e) {
            Store::log(\sprintf('Order %d: the request ended halfway: %s', $open['order'], $e->getMessage()), true);
        }
    }

    /**
     * Whether the order has the status, with the package's line after
     * `$since` (the comment hashed) and, when `$theirs`, JoomShopping's own
     * line for the status.
     */
    public function written(int $orderId, int $since, string $hash, int $status, bool $theirs): bool
    {
        $db = self::db();
        $now = $db->setQuery($db->getQuery(true)
            ->select($db->quoteName('order_status'))
            ->from($db->quoteName('#__jshopping_orders'))
            ->where($db->quoteName('order_id').' = '.$orderId))->loadResult();
        if ((int) $now !== $status) {
            return false;
        }

        $lines = (array) $db->setQuery($db->getQuery(true)
            ->select($db->quoteName(['order_status_id', 'comments']))
            ->from($db->quoteName('#__jshopping_order_history'))
            ->where($db->quoteName('order_id').' = '.$orderId)
            ->where($db->quoteName('order_history_id').' > '.$since))->loadAssocList();
        $ours = false;
        $other = false;
        foreach ($lines as $line) {
            if (hash_equals($hash, sha1((string) $line['comments']))) {
                $ours = true;
            } elseif ((int) $line['order_status_id'] === $status) {
                $other = true;
            }
        }

        return $ours && (! $theirs || $other);
    }

    private function lastHistoryId(int $orderId): int
    {
        $db = self::db();

        return (int) $db->setQuery($db->getQuery(true)
            ->select('MAX('.$db->quoteName('order_history_id').')')
            ->from($db->quoteName('#__jshopping_order_history'))
            ->where($db->quoteName('order_id').' = '.$orderId))->loadResult();
    }

    /**
     * Whether this request still holds the order's lock: Joomla connects
     * again by itself when the connection drops, and the lock and the
     * transaction go with the old one.
     */
    private function holdsLock(): bool
    {
        $db = self::db();

        return $this->lock !== ''
            && (int) $db->setQuery('SELECT IS_USED_LOCK('.$db->quote($this->lock).') = CONNECTION_ID()')->loadResult() === 1;
    }

    private function release(string $name): void
    {
        $db = self::db();
        try {
            $db->setQuery('SELECT RELEASE_LOCK('.$db->quote($name).')')->execute();
        } catch (\Throwable $e) {
            // The connection is gone, and its lock with it.
        }
    }

    /** One lock per order, apart from other sites on the same database server. */
    private function lockName(int $orderId): string
    {
        $db = self::db();

        return 'orboni_jsh_'.substr(hash('sha256', Factory::getApplication()->get('db').'|'.$db->getPrefix().'|'.$orderId), 0, 40);
    }

    /**
     * What the order's payment transaction keeps: the session, what was paid
     * and in what, test or live.
     *
     * @param  array<string, mixed>  $session
     * @return array<string, mixed>
     */
    private function details(array $session): array
    {
        $payment = isset($session['payment']) && \is_array($session['payment']) ? $session['payment'] : [];

        return array_filter([
            'provider' => 'Orboni',
            'session' => (string) $session['id'],
            'amount_received' => Currencies::money($session, 'amount_received'),
            'coin' => isset($payment['coin']) ? (string) $payment['coin'] : null,
            'network' => isset($payment['chain']) ? self::chainName((string) $payment['chain']) : null,
            'coin_amount' => isset($payment['amount']) ? (string) $payment['amount'] : null,
            'test' => empty($session['livemode']) ? 'yes' : null,
        ], static fn ($value) => $value !== null);
    }

    /**
     * "Paid with 25.00 USDT on TRON (25.00 USD) through Orboni, session cs_live_…."
     *
     * @param  array<string, mixed>  $session
     */
    private function paidNote(array $session): string
    {
        $payment = isset($session['payment']) && \is_array($session['payment']) ? $session['payment'] : [];
        $note = isset($payment['coin'], $payment['amount'])
            ? Store::text(
                'PM_ORBONI_NOTE_PAID_WITH',
                (string) $payment['amount'],
                (string) $payment['coin'],
                self::chainName((string) ($payment['chain'] ?? '')),
                Currencies::money($session, 'amount_received'),
                (string) $session['id']
            )
            : Store::text('PM_ORBONI_NOTE_PAID', Currencies::money($session, 'amount_received'), (string) $session['id']);

        if (empty($session['livemode'])) {
            $note .= ' '.Store::text('PM_ORBONI_NOTE_TEST');
        }
        if (! empty($session['paid_late'])) {
            $note .= ' '.Store::text('PM_ORBONI_NOTE_LATE');
        }

        return $note;
    }

    private static function chainName(string $chain): string
    {
        return self::CHAIN_NAMES[$chain] ?? ucfirst($chain);
    }

    private static function db(): DatabaseInterface
    {
        return Factory::getContainer()->get(DatabaseInterface::class);
    }
}
