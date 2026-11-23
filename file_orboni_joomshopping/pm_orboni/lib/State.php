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
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

/**
 * What the package keeps about an order, in its own table
 * (`#__orboni_joomshopping`, one row per JoomShopping order): its payment
 * pages, what was last applied, the webhook events taken, the session that
 * paid it, and the buyer's key back to the store. `open` and `checked_at`
 * are what the cron reads; `cancel_at` is when an order whose page ran out
 * unpaid is cancelled.
 */
class State
{
    public const DEFAULTS = [
        'token' => '', 'session_id' => '', 'url' => '', 'sessions' => [], 'amount' => 0, 'currency' => '', 'attempt' => 0,
        'state' => '', 'paid_session' => '', 'events' => [], 'finished' => false,
    ];

    /** The order's fields the package reads, from `#__jshopping_orders`. */
    private const ORDER_FIELDS = [
        'order_id', 'order_number', 'order_total', 'currency_code_iso', 'order_status', 'order_created',
        'payment_method_id', 'email', 'lang', 'order_hash', 'order_date', 'user_id',
    ];

    /**
     * The package's state for an order, with the order's own fields under
     * `order` — null for an order that does not exist.
     *
     * @return array<string, mixed>|null
     */
    public static function get(int $orderId): ?array
    {
        $order = self::order($orderId);
        if ($order === null) {
            return null;
        }

        $state = self::DEFAULTS;
        $state['expires_at'] = 0;
        $state['checked_at'] = 0;
        $state['cancel_at'] = 0;
        $state['exists'] = false;
        $row = self::row($orderId);
        if ($row !== null) {
            $data = json_decode((string) $row['data'], true);
            foreach (self::DEFAULTS as $key => $default) {
                if (\is_array($data) && \array_key_exists($key, $data)) {
                    $state[$key] = \is_array($default) ? (array) $data[$key] : $data[$key];
                }
            }
            $state['expires_at'] = (int) $row['expires_at'];
            $state['checked_at'] = (int) $row['checked_at'];
            $state['cancel_at'] = (int) $row['cancel_at'];
            $state['exists'] = true;
        }
        $state['order'] = $order;

        return $state;
    }

    /**
     * @param  array<string, mixed>  $fields  names of {@see DEFAULTS}, and `expires_at` / `checked_at` / `cancel_at`
     */
    public static function save(int $orderId, array $fields): void
    {
        $db = self::db();
        $row = self::row($orderId);
        $data = $row !== null ? json_decode((string) $row['data'], true) : [];
        $data = \is_array($data) ? $data : [];
        $times = [
            'expires_at' => $row !== null ? (int) $row['expires_at'] : 0,
            'checked_at' => $row !== null ? (int) $row['checked_at'] : 0,
            'cancel_at' => $row !== null ? (int) $row['cancel_at'] : 0,
        ];

        foreach ($fields as $key => $value) {
            if (\array_key_exists($key, $times)) {
                $times[$key] = (int) $value;
            } elseif (\array_key_exists($key, self::DEFAULTS)) {
                if ($key === 'sessions') {
                    $value = array_values(array_unique((array) $value));
                } elseif ($key === 'events') {
                    $value = array_values((array) $value);
                }
                $data[$key] = $value;
            }
        }

        // Read back by the cron while a page may still be paid and nothing has finished the order.
        $open = empty($data['finished']) && ($data['session_id'] ?? '') !== '' ? 1 : 0;
        if (! empty($data['finished'])) {
            $times['cancel_at'] = 0;
        }
        $json = (string) json_encode($data);

        if ($row === null) {
            $now = time();
            $query = $db->getQuery(true)
                ->insert($db->quoteName('#__orboni_joomshopping'))
                ->columns($db->quoteName(['order_id', 'data', 'open', 'expires_at', 'checked_at', 'cancel_at', 'created_at']))
                ->values(':order, :data, :open, :expires, :checked, :cancel, :created')
                ->bind(':order', $orderId, ParameterType::INTEGER)
                ->bind(':data', $json)
                ->bind(':open', $open, ParameterType::INTEGER)
                ->bind(':expires', $times['expires_at'], ParameterType::INTEGER)
                ->bind(':checked', $times['checked_at'], ParameterType::INTEGER)
                ->bind(':cancel', $times['cancel_at'], ParameterType::INTEGER)
                ->bind(':created', $now, ParameterType::INTEGER);
        } else {
            $query = $db->getQuery(true)
                ->update($db->quoteName('#__orboni_joomshopping'))
                ->set($db->quoteName('data').' = :data')
                ->set($db->quoteName('open').' = :open')
                ->set($db->quoteName('expires_at').' = :expires')
                ->set($db->quoteName('checked_at').' = :checked')
                ->set($db->quoteName('cancel_at').' = :cancel')
                ->where($db->quoteName('order_id').' = :order')
                ->bind(':data', $json)
                ->bind(':open', $open, ParameterType::INTEGER)
                ->bind(':expires', $times['expires_at'], ParameterType::INTEGER)
                ->bind(':checked', $times['checked_at'], ParameterType::INTEGER)
                ->bind(':cancel', $times['cancel_at'], ParameterType::INTEGER)
                ->bind(':order', $orderId, ParameterType::INTEGER);
        }
        $db->setQuery($query)->execute();
    }

    /**
     * Orders whose payment page may still be paid, least recently read first:
     * a page closed less than two days ago, made in the last fourteen, not
     * read in the last 50 minutes. A new page counts as read 40 minutes
     * before it was made, so its first check comes ten minutes after.
     *
     * @return list<int>
     */
    public static function open(int $limit): array
    {
        $db = self::db();
        $since = time() - 14 * 86400;
        $closed = time() - 2 * 86400;
        $read = time() - Sync::RECHECK_SECONDS;
        $query = $db->getQuery(true)
            ->select($db->quoteName('order_id'))
            ->from($db->quoteName('#__orboni_joomshopping'))
            ->where($db->quoteName('open').' = 1')
            ->where($db->quoteName('created_at').' > :since')
            ->where($db->quoteName('expires_at').' > :closed')
            ->where($db->quoteName('checked_at').' < :read')
            ->order($db->quoteName('checked_at').' ASC')
            ->bind(':since', $since, ParameterType::INTEGER)
            ->bind(':closed', $closed, ParameterType::INTEGER)
            ->bind(':read', $read, ParameterType::INTEGER);

        return array_map('intval', (array) $db->setQuery($query, 0, $limit)->loadColumn());
    }

    /**
     * Orders whose page ran out unpaid longer ago than the settings' hours.
     *
     * @return list<int>
     */
    public static function due(int $limit): array
    {
        $db = self::db();
        $now = time();
        $query = $db->getQuery(true)
            ->select($db->quoteName('order_id'))
            ->from($db->quoteName('#__orboni_joomshopping'))
            ->where($db->quoteName('cancel_at').' > 0')
            ->where($db->quoteName('cancel_at').' <= :now')
            ->order($db->quoteName('cancel_at').' ASC')
            ->bind(':now', $now, ParameterType::INTEGER);

        return array_map('intval', (array) $db->setQuery($query, 0, $limit)->loadColumn());
    }

    /**
     * The order as JoomShopping keeps it now.
     *
     * @return array<string, mixed>|null
     */
    public static function order(int $orderId): ?array
    {
        if ($orderId <= 0) {
            return null;
        }
        $db = self::db();
        $query = $db->getQuery(true)
            ->select($db->quoteName(self::ORDER_FIELDS))
            ->from($db->quoteName('#__jshopping_orders'))
            ->where($db->quoteName('order_id').' = :order')
            ->bind(':order', $orderId, ParameterType::INTEGER);
        $row = $db->setQuery($query)->loadAssoc();

        return \is_array($row) ? $row : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function row(int $orderId): ?array
    {
        $db = self::db();
        $query = $db->getQuery(true)
            ->select($db->quoteName(['data', 'expires_at', 'checked_at', 'cancel_at']))
            ->from($db->quoteName('#__orboni_joomshopping'))
            ->where($db->quoteName('order_id').' = :order')
            ->bind(':order', $orderId, ParameterType::INTEGER);
        $row = $db->setQuery($query)->loadAssoc();

        return \is_array($row) ? $row : null;
    }

    private static function db(): DatabaseInterface
    {
        return Factory::getContainer()->get(DatabaseInterface::class);
    }
}
