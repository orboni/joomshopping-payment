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
 * An Orboni checkout session, read back, onto its JoomShopping order. The
 * one place an order changes for a payment: the webhook, the buyer's return,
 * the cancel link and the cron all come here with the session as Orboni
 * shows it now, so the order follows the payment whatever arrives first,
 * twice or out of order.
 *
 * - complete + paid → the "paid" status (Paid by default): the order is
 *   placed, as JoomShopping places it after any payment;
 * - on its way (processing), held for the merchant's review, or part paid
 *   → the "waiting" status (Pending): placed, so the store sees it, and a
 *   line in its history;
 * - expired with nothing paid → a line; cancelled after the settings'
 *   hours by the cron, so a payment sent at the last minute still finds it;
 * - a paid order goes back to waiting only when Orboni says money that
 *   paid it left the chain (`payment_reversed`).
 */
class Sync
{
    public const REVERSED = 'checkout.session.payment_reversed';

    public const EXTRA = 'checkout.session.extra_received';

    /** Seconds after a read before the cron reads the same order again. */
    public const RECHECK_SECONDS = 3000;

    /** Webhook events remembered per order, so a retry or a replay adds nothing twice. */
    public const EVENTS_KEPT = 30;

    /** Orboni's network keys as people write them; a network added later reads as its key. */
    public const CHAIN_NAMES = [
        'tron' => 'TRON', 'ethereum' => 'Ethereum', 'bsc' => 'BNB Chain', 'solana' => 'Solana', 'ton' => 'TON',
        'polygon' => 'Polygon', 'base' => 'Base', 'arbitrum' => 'Arbitrum', 'optimism' => 'Optimism',
        'avalanche' => 'Avalanche', 'bitcoin' => 'Bitcoin', 'litecoin' => 'Litecoin', 'dogecoin' => 'Dogecoin',
        'bitcoincash' => 'Bitcoin Cash', 'xrp' => 'XRP Ledger', 'stellar' => 'Stellar',
    ];

    /**
     * Runs `$work` with the order's state read fresh, under a lock on the
     * order: the webhook and the buyer's return can land in the same second.
     * Null when the order is busy or gone.
     *
     * @template T
     *
     * @param  callable(array<string, mixed>): T  $work
     * @return T|null
     */
    public static function locked(int $orderId, callable $work)
    {
        $db = Factory::getDbo();
        $locks = stripos((string) $db->getServerType(), 'mysql') !== false;
        $lock = $db->quote('orboni_jsh_'.substr(hash('sha256', $db->getPrefix().$orderId), 0, 40));
        if ($locks && (int) $db->setQuery('SELECT GET_LOCK('.$lock.', 5)')->loadResult() !== 1) {
            return null;
        }

        try {
            $state = State::get($orderId);

            return $state === null ? null : $work($state);
        } finally {
            if ($locks) {
                $db->setQuery('SELECT RELEASE_LOCK('.$lock.')')->execute();
            }
        }
    }

    /**
     * @param  array<string, mixed>  $session
     * @return bool|null true applied, false an event already taken, null the order is busy or gone
     */
    public static function applyLocked(int $orderId, array $session, string $event = '', string $eventId = ''): ?bool
    {
        return self::locked($orderId, static function (array $state) use ($orderId, $session, $event, $eventId) {
            if ($eventId !== '') {
                if (\in_array($eventId, $state['events'], true)) {
                    return false;
                }
                $state['events'][] = $eventId;
                State::save($orderId, ['events' => \array_slice($state['events'], -self::EVENTS_KEPT)]);
            }

            self::apply($orderId, $state, $session, $event);

            return true;
        });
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
     * @param  array<string, mixed>  $state  {@see State::get()}
     * @param  array<string, mixed>  $session  Orboni's checkout session object
     * @param  string  $event  the webhook's type, when a webhook brought it
     */
    public static function apply(int $orderId, array $state, array $session, string $event = ''): void
    {
        Store::language();
        $id = (string) ($session['id'] ?? '');
        if (! self::belongs($orderId, $state, $session)) {
            Store::log(\sprintf('Order %d: session %s is not this order\'s; left alone.', $orderId, $id), true);

            return;
        }

        $status = (string) ($session['status'] ?? '');
        $payment = (string) ($session['payment_status'] ?? '');
        $seen = $id.':'.$status.':'.$payment;
        $paidHere = $status === 'complete' && $payment === 'paid';
        $order = $state['order'];

        // An admin moved the order to another way to pay.
        if (! Store::isOurs($order)) {
            if ($paidHere && $state['state'] !== $seen) {
                State::save($orderId, ['state' => $seen, 'finished' => true]);
                Store::makeVisible($orderId);
                Store::note($orderId, Store::text('PM_ORBONI_NOTE_OTHER_METHOD', $id, Currencies::money($session, 'amount_received')));
                Store::log(\sprintf('Order %d: paid by session %s, but the order now uses another method.', $orderId, $id), true);
            }

            return;
        }

        if ($state['paid_session'] !== '') {
            self::afterPaid($orderId, $state, $session, $event, $paidHere, $seen);

            return;
        }

        $previous = (string) $state['state'];
        if ($previous === $seen) {
            return;
        }
        State::save($orderId, ['state' => $seen]);

        if ($paidHere) {
            self::complete($orderId, $state, $session);

            return;
        }

        switch ($payment) {
            case 'processing':
                self::wait($orderId, $order, Store::text('PM_ORBONI_NOTE_PROCESSING'));

                return;

            case 'held':
                self::wait($orderId, $order, Store::text('PM_ORBONI_NOTE_HELD', (string) ($session['review_reason'] ?? '—')));

                return;

            case 'partially_paid':
                self::wait($orderId, $order, Store::text(
                    $status === 'expired' ? 'PM_ORBONI_NOTE_PARTLY_CLOSED' : 'PM_ORBONI_NOTE_PARTLY',
                    Currencies::money($session, 'amount_received'),
                    Currencies::money($session, 'amount_due')
                ));

                return;
        }

        // An older page of the order running out says nothing about the current one.
        if ($payment === 'unpaid' && $id === $state['session_id']) {
            if ($status === 'expired') {
                $hours = Store::unpaidHours();
                if ($hours > 0 && (int) $state['cancel_at'] === 0 && ! Store::isClosed($order)) {
                    State::save($orderId, ['cancel_at' => time() + $hours * 3600]);
                }
                if (! Store::isClosed($order)) {
                    Store::note($orderId, $hours > 0
                        ? Store::text('PM_ORBONI_NOTE_EXPIRED', $hours)
                        : Store::text('PM_ORBONI_NOTE_EXPIRED_KEPT'));
                }
            } elseif ($status === 'open' && str_ends_with($previous, ':processing')) {
                Store::note($orderId, Store::text('PM_ORBONI_NOTE_DROPPED'));
            }
        }
    }

    /**
     * Paid in full: the paid status, and the payment among the order's
     * transactions.
     *
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $session
     */
    private static function complete(int $orderId, array $state, array $session): void
    {
        $id = (string) $session['id'];
        $order = $state['order'];
        $asked = (int) ($session['amount_total'] ?? 0);
        $askedIn = strtoupper((string) ($session['currency'] ?? ''));
        [$due, $currency] = self::due($order);
        $note = self::paidNote($session);

        if (Store::isClosed($order)) {
            // Kept, so that what Orboni says next about this money reads as after payment.
            State::save($orderId, ['paid_session' => $id, 'finished' => true]);
            Store::makeVisible($orderId);
            Store::note($orderId, Store::text('PM_ORBONI_NOTE_PAID_AFTER_CANCEL', $note));
            Store::log(\sprintf('Order %d was paid by session %s after it was cancelled.', $orderId, $id), true);

            return;
        }

        // The order was edited to cost more (or another currency) after the buyer was sent to pay.
        if ($askedIn !== $currency || $asked < $due) {
            self::wait($orderId, $order, Store::text(
                'PM_ORBONI_NOTE_TOTAL_CHANGED',
                Currencies::format($asked, $askedIn),
                Currencies::format($due, $currency)
            ));
            Store::log(\sprintf('Order %d totals %s, but session %s asked %s; not marked paid.', $orderId, Currencies::format($due, $currency), $id, Currencies::format($asked, $askedIn)), true);

            return;
        }

        State::save($orderId, ['paid_session' => $id, 'finished' => true]);
        $status = Store::statusPaid();
        Store::transaction($orderId, $id, $status, self::details($session));
        Store::setStatus($orderId, $status, $note);
        Store::log(\sprintf('Order %d: paid by session %s.', $orderId, $id));
    }

    /**
     * Money on its way, held or short: the waiting status, which places an
     * order not placed yet; one already further along gets the line only.
     *
     * @param  array<string, mixed>  $order
     */
    private static function wait(int $orderId, array $order, string $comment): void
    {
        if (Store::isClosed($order)) {
            Store::makeVisible($orderId);
            Store::note($orderId, $comment);

            return;
        }
        if (! (int) $order['order_created'] || (int) $order['order_status'] === (int) JSFactory::getConfig()->default_status_order) {
            Store::setStatus($orderId, Store::statusWaiting(), $comment);

            return;
        }
        Store::note($orderId, $comment);
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $session
     */
    private static function afterPaid(int $orderId, array $state, array $session, string $event, bool $paidHere, string $seen): void
    {
        $id = (string) $session['id'];

        if ($state['paid_session'] === $id) {
            if ($event === self::REVERSED && ! $paidHere) {
                // Not paid any more: the session paid in full again completes it again.
                State::save($orderId, ['paid_session' => '', 'state' => $seen, 'finished' => false]);
                $comment = Store::text('PM_ORBONI_NOTE_REVERSED', Currencies::money($session, 'amount_received'));
                if (Store::isClosed($state['order'])) {
                    Store::note($orderId, $comment);
                } else {
                    Store::setStatus($orderId, Store::statusWaiting(), $comment);
                }
                Store::log(\sprintf('Order %d: money that paid it left the chain (session %s).', $orderId, $id), true);
            } elseif ($event === self::EXTRA) {
                Store::note($orderId, Store::text('PM_ORBONI_NOTE_EXTRA', Currencies::money($session, 'amount_received')));
            }

            return;
        }

        // Another of the order's pages paid too: the buyer paid twice.
        if ($paidHere && $state['state'] !== $seen) {
            State::save($orderId, ['state' => $seen]);
            Store::note($orderId, Store::text('PM_ORBONI_NOTE_PAID_TWICE', $id, Currencies::money($session, 'amount_received')));
            Store::log(\sprintf('Order %d was paid twice, again by session %s.', $orderId, $id), true);
        }
    }

    /**
     * The buyer left the payment page without paying, or the cron gave up on
     * it: cancelled when the session, as Orboni shows it now, is the order's
     * current one, closed and unpaid, and the order still waits for it.
     *
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $session
     */
    public static function cancelUnpaid(int $orderId, array $state, array $session, string $comment): bool
    {
        $unpaid = ($session['status'] ?? '') === 'expired' && ($session['payment_status'] ?? '') === 'unpaid';
        $order = $state['order'];
        if (! $unpaid || ! self::belongs($orderId, $state, $session) || (string) $session['id'] !== $state['session_id']
            || $state['paid_session'] !== '' || ! Store::isOurs($order) || Store::isClosed($order) || ! Store::isWaiting($order)) {
            return false;
        }

        State::save($orderId, ['state' => $session['id'].':expired:unpaid', 'finished' => true]);
        Store::cancel($orderId, $comment);
        Store::log(\sprintf('Order %d cancelled, left unpaid on %s.', $orderId, $session['id']));

        return true;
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
     * What the order's payment transaction keeps: the session, what was paid
     * and in what, test or live.
     *
     * @param  array<string, mixed>  $session
     * @return array<string, mixed>
     */
    private static function details(array $session): array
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
    private static function paidNote(array $session): string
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
}
