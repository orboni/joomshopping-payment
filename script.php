<?php

/**
 * Orboni for JoomShopping: what the installer cannot do from the manifests.
 *
 * @copyright 2026 Orboni
 * @license   GNU General Public License version 2 or later; see LICENSE
 */
\defined('_JEXEC') or exit;

use Joomla\CMS\Factory;
use Joomla\CMS\Installer\InstallerAdapter;
use Joomla\CMS\Language\Text;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

/**
 * Before: JoomShopping must be there. After an install or update: the
 * plugin enabled (Joomla installs plugins off) and the payment method's row
 * in JoomShopping, unpublished until a key is saved — made once, kept on an
 * update. On uninstall the row is unpublished, not deleted: past orders
 * still name their payment method.
 */
class Pkg_Orboni_joomshoppingInstallerScript
{
    private const CLASS_NAME = 'pm_orboni';

    private const NAME = 'Crypto (USDT, USDC, BTC, ETH and more)';

    private const DESCRIPTION = 'Pay with USDT, USDC, BTC, ETH or another coin from any wallet or exchange: you will see the amount on the next page.';

    public function preflight(string $type, InstallerAdapter $adapter): bool
    {
        if ($type === 'uninstall') {
            return true;
        }
        if (version_compare(PHP_VERSION, '8.1.0', '<')) {
            Factory::getApplication()->enqueueMessage('Orboni for JoomShopping needs PHP 8.1 or later.', 'error');

            return false;
        }
        if (! $this->hasTable('#__jshopping_payment_method')) {
            Factory::getApplication()->enqueueMessage(Text::_('PKG_ORBONI_JOOMSHOPPING_NEEDS_JOOMSHOPPING'), 'error');

            return false;
        }

        return true;
    }

    public function postflight(string $type, InstallerAdapter $adapter): void
    {
        if ($type !== 'install' && $type !== 'update' && $type !== 'discover_install') {
            return;
        }
        $db = $this->db();

        $query = $db->getQuery(true)
            ->update($db->quoteName('#__extensions'))
            ->set($db->quoteName('enabled').' = 1')
            ->where($db->quoteName('type').' = '.$db->quote('plugin'))
            ->where($db->quoteName('folder').' = '.$db->quote('jshopping'))
            ->where($db->quoteName('element').' = '.$db->quote('orboni'));
        $db->setQuery($query)->execute();

        $this->ensureMethod();

        if ($type === 'install') {
            Factory::getApplication()->enqueueMessage(Text::_('PKG_ORBONI_JOOMSHOPPING_INSTALLED'), 'message');
        }
    }

    public function uninstall(InstallerAdapter $adapter): void
    {
        if (! $this->hasTable('#__jshopping_payment_method')) {
            return;
        }
        $db = $this->db();
        $query = $db->getQuery(true)
            ->update($db->quoteName('#__jshopping_payment_method'))
            ->set($db->quoteName('payment_publish').' = 0')
            ->where($db->quoteName('payment_class').' = '.$db->quote(self::CLASS_NAME));
        $db->setQuery($query)->execute();
    }

    /** The method's row, made with a name in each of the shop's languages. */
    private function ensureMethod(): void
    {
        $db = $this->db();
        $table = '#__jshopping_payment_method';
        $query = $db->getQuery(true)
            ->select($db->quoteName('payment_id'))
            ->from($db->quoteName($table))
            ->where($db->quoteName('payment_class').' = '.$db->quote(self::CLASS_NAME));
        $existing = (int) $db->setQuery($query, 0, 1)->loadResult();
        if ($existing > 0) {
            // The script that runs it and the kind of method (a payment page), whatever was edited.
            $query = $db->getQuery(true)
                ->update($db->quoteName($table))
                ->set($db->quoteName('scriptname').' = '.$db->quote(self::CLASS_NAME))
                ->set($db->quoteName('payment_type').' = 2')
                ->where($db->quoteName('payment_id').' = :id')
                ->bind(':id', $existing, ParameterType::INTEGER);
            $db->setQuery($query)->execute();

            return;
        }

        // The shop's own paid status, where its settings name one (a key-value table).
        $paid = 6;
        if ($this->hasTable('#__jshopping_configs')) {
            $query = $db->getQuery(true)
                ->select($db->quoteName('value'))
                ->from($db->quoteName('#__jshopping_configs'))
                ->where($db->quoteName('key').' = '.$db->quote('payment_status_paid'));
            $value = (int) $db->setQuery($query, 0, 1)->loadResult();
            $paid = $value > 0 ? $value : $paid;
        }
        $ordering = (int) $db->setQuery($db->getQuery(true)->select('MAX('.$db->quoteName('payment_ordering').')')->from($db->quoteName($table)))->loadResult() + 1;

        $row = (object) [
            'payment_code' => 'orboni',
            'payment_class' => self::CLASS_NAME,
            'scriptname' => self::CLASS_NAME,
            'payment_publish' => 0,
            'access' => 1,
            'payment_ordering' => $ordering,
            'payment_params' => (string) json_encode([
                'transaction_end_status' => $paid,
                'transaction_pending_status' => 1,
                'transaction_failed_status' => 3,
                'unpaid_hours' => 24,
                'debug' => 0,
            ]),
            'payment_type' => 2,
            'price' => 0,
            'price_type' => 0,
            'tax_id' => 0,
            'image' => '',
            'show_descr_in_email' => 0,
            'order_description' => '',
        ];
        foreach (array_keys($db->getTableColumns($table)) as $column) {
            if (str_starts_with($column, 'name_')) {
                $row->$column = self::NAME;
            } elseif (str_starts_with($column, 'description_')) {
                $row->$column = self::DESCRIPTION;
            }
        }
        $db->insertObject($table, $row);
    }

    private function hasTable(string $table): bool
    {
        $db = $this->db();

        return \in_array(str_replace('#__', $db->getPrefix(), $table), $db->getTableList(), true);
    }

    private function db(): DatabaseInterface
    {
        return Factory::getContainer()->get(DatabaseInterface::class);
    }
}
