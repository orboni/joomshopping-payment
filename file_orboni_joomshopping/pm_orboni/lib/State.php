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
 * (`#__orboni_joomshopping`, one row per JoomShopping order): every payment
 * page made for it (a buyer may still pay an older one), what was applied
 * of each, the webhook events taken, the page that paid the order, the
 * status the package left the order in, and the buyer's key back to the
 * store.
 *
 * Most of it is one JSON column, `data`, read and written whole: what
 * changes it runs under the order's lock ({@see Sync}). The columns the cron
 * reads are written on their own: `open` (not paid, with a page),
 * `expires_at` (its current page's close), `checked_at`, `cancel_at` (when an
 * order whose page ran out unpaid is cancelled) and `settled_at` (when it
 * was paid, or its payment left the chain).
 */
class State
{
    public const TABLE = '#__orboni_joomshopping';

    /** What `data` holds. */
    public const DEFAULTS = [
        'token' => '', 'session_id' => '', 'url' => '', 'sessions' => [], 'amount' => 0, 'currency' => '', 'attempt' => 0,
        'states' => [], 'paid_session' => '', 'events' => [], 'finished' => false, 'step' => '', 'left_status' => 0,
    ];

    /** The table's own columns. */
    public const COLUMNS = ['expires_at', 'checked_at', 'cancel_at', 'settled_at'];

    /** The order's fields the package reads, from `#__jshopping_orders`. */
    private const ORDER_FIELDS = [
        'order_id', 'order_number', 'order_total', 'currency_code_iso', 'order_status', 'order_created',
        'payment_method_id', 'email', 'lang', 'order_hash', 'order_date', 'user_id',
    ];

    /** Whether this request has seen the table as 1.0.2 needs it. */
    private static bool $table = false;

    /**
     * The package's state for an order, with the order's own fields under
     * `order` and whether the package has a row for it under `exists`; null
     * for an order that does not exist.
     *
     * @return array<string, mixed>|null
     */
    public static function get(int $orderId): ?array
    {
        $order = self::order($orderId);
        if ($order === null) {
            return null;
        }

        $row = self::row($orderId);
        $data = $row !== null ? json_decode((string) $row['data'], true) : [];
        $data = \is_array($data) ? $data : [];
        // 1.0.1 kept the last state applied, "id:status:payment_status", as that page's.
        if (! isset($data['states']) && ! empty($data['state'])) {
            $last = explode(':', (string) $data['state'], 2);
            if (\count($last) === 2 && $last[0] !== '') {
                $data['states'] = [$last[0] => $last[1]];
            }
        }

        $state = [];
        foreach (self::DEFAULTS as $key => $default) {
            $value = \array_key_exists($key, $data) ? $data[$key] : $default;
            $state[$key] = match (true) {
                \is_array($default) => (array) $value,
                \is_int($default) => (int) $value,
                \is_bool($default) => (bool) $value,
                default => (string) $value,
            };
        }
        foreach (self::COLUMNS as $column) {
            $state[$column] = $row !== null ? (int) $row[$column] : 0;
        }
        $state['exists'] = $row !== null;
        $state['order'] = $order;

        return $state;
    }

    /**
     * Saves the fields given, and only them: names of {@see DEFAULTS} (kept
     * in `data`, read and written whole: only under the order's lock) and of
     * {@see COLUMNS}. A row is made when there is none.
     *
     * @param  array<string, mixed>  $fields
     */
    public static function save(int $orderId, array $fields): void
    {
        $db = self::db();
        $row = self::row($orderId);
        $data = $row !== null ? json_decode((string) $row['data'], true) : [];
        $data = \is_array($data) ? $data : [];
        unset($data['state']);

        $columns = [];
        $changed = false;
        foreach ($fields as $key => $value) {
            if (\in_array($key, self::COLUMNS, true)) {
                $columns[$key] = (int) $value;
            } elseif (\array_key_exists($key, self::DEFAULTS)) {
                if ($key === 'sessions') {
                    $value = array_values(array_unique(array_map('strval', (array) $value)));
                } elseif ($key === 'events') {
                    $value = array_values((array) $value);
                } elseif ($key === 'states') {
                    $value = (object) (array) $value;
                }
                $data[$key] = $value;
                $changed = true;
            }
        }
        if ($changed || $row === null) {
            // Read back by the cron as unpaid while it has a page and nothing has finished it.
            $columns['open'] = empty($data['finished']) && (string) ($data['paid_session'] ?? '') === '' && (string) ($data['session_id'] ?? '') !== '' ? 1 : 0;
            $columns['data'] = (string) json_encode((object) $data);
            if (! empty($data['finished'])) {
                $columns['cancel_at'] = 0;
            }
        }
        if ($columns === []) {
            return;
        }

        if ($row === null) {
            $columns += ['expires_at' => 0, 'checked_at' => 0, 'cancel_at' => 0, 'settled_at' => 0, 'created_at' => time()];
            $query = $db->getQuery(true)
                ->insert($db->quoteName(self::TABLE))
                ->columns($db->quoteName(array_merge(['order_id'], array_keys($columns))))
                ->values(implode(', ', array_merge([(string) $orderId], array_map(
                    static fn ($name, $value) => $name === 'data' ? $db->quote((string) $value) : (string) (int) $value,
                    array_keys($columns),
                    $columns
                ))));
        } else {
            $query = $db->getQuery(true)
                ->update($db->quoteName(self::TABLE))
                ->where($db->quoteName('order_id').' = '.$orderId);
            foreach ($columns as $name => $value) {
                $query->set($db->quoteName($name).' = '.($name === 'data' ? $db->quote((string) $value) : (string) (int) $value));
            }
        }
        $db->setQuery($query)->execute();
    }

    /**
     * What the cron reads back, the longest unread first: orders not paid,
     * until three days after their page closed, every 50 minutes; and paid
     * ones (or ones whose payment left the chain) for two days, every six
     * hours. A new page counts as read 40 minutes before it was made, so its
     * first check comes ten minutes after it.
     *
     * @return list<int>
     */
    public static function due(int $limit): array
    {
        self::table();
        $db = self::db();
        $now = time();
        $query = $db->getQuery(true)
            ->select($db->quoteName('order_id'))
            ->from($db->quoteName(self::TABLE))
            ->where('(('.$db->quoteName('open').' = 1'
                .' AND '.$db->quoteName('expires_at').' > '.($now - Sync::OPEN_SECONDS)
                .' AND '.$db->quoteName('checked_at').' < '.($now - Sync::RECHECK_SECONDS).')'
                .' OR ('.$db->quoteName('settled_at').' > '.($now - Sync::SETTLED_SECONDS)
                .' AND '.$db->quoteName('checked_at').' < '.($now - Sync::SETTLED_RECHECK_SECONDS).'))')
            ->order($db->quoteName('checked_at').' ASC');

        return array_map('intval', (array) $db->setQuery($query, 0, $limit)->loadColumn());
    }

    /**
     * Orders whose page ran out unpaid longer ago than the settings' hours.
     *
     * @return list<int>
     */
    public static function cancelDue(int $limit): array
    {
        self::table();
        $db = self::db();
        $now = time();
        $query = $db->getQuery(true)
            ->select($db->quoteName('order_id'))
            ->from($db->quoteName(self::TABLE))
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
     * The table as this version needs it: made when it is missing, and the
     * column 1.0.2 added when the update's SQL did not run.
     */
    public static function table(): void
    {
        if (self::$table) {
            return;
        }
        $db = self::db();
        if (! \in_array($db->replacePrefix(self::TABLE), (array) $db->getTableList(), true)) {
            $db->setQuery('CREATE TABLE IF NOT EXISTS '.$db->quoteName(self::TABLE).' ('
                .'`order_id` int unsigned NOT NULL,'
                .'`data` mediumtext NOT NULL,'
                .'`open` tinyint NOT NULL DEFAULT 0,'
                .'`expires_at` int unsigned NOT NULL DEFAULT 0,'
                .'`checked_at` int unsigned NOT NULL DEFAULT 0,'
                .'`cancel_at` int unsigned NOT NULL DEFAULT 0,'
                .'`created_at` int unsigned NOT NULL DEFAULT 0,'
                .'`settled_at` int unsigned NOT NULL DEFAULT 0,'
                .'PRIMARY KEY (`order_id`),'
                .'KEY `idx_open` (`open`, `checked_at`),'
                .'KEY `idx_cancel` (`cancel_at`),'
                .'KEY `idx_settled` (`settled_at`)'
                .') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 DEFAULT COLLATE=utf8mb4_unicode_ci')->execute();
        } elseif (! \array_key_exists('settled_at', $db->getTableColumns(self::TABLE))) {
            $db->setQuery('ALTER TABLE '.$db->quoteName(self::TABLE)
                .' ADD COLUMN `settled_at` int unsigned NOT NULL DEFAULT 0, ADD KEY `idx_settled` (`settled_at`)')->execute();
        }
        self::$table = true;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function row(int $orderId): ?array
    {
        self::table();
        $db = self::db();
        $query = $db->getQuery(true)
            ->select($db->quoteName(array_merge(['data'], self::COLUMNS)))
            ->from($db->quoteName(self::TABLE))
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
