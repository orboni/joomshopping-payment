<?php

/**
 * Orboni for JoomShopping: crypto payments through Orboni's payment page.
 *
 * @copyright 2026 Orboni
 * @license   GNU General Public License version 2 or later; see LICENSE
 */
\defined('_JEXEC') or exit;

use Joomla\CMS\Factory;
use Orboni\JoomShopping\Gateway;
use Orboni\JoomShopping\Store;
use Orboni\JoomShopping\Sync;

require_once __DIR__.'/lib/autoload.php';

/**
 * The payment method JoomShopping loads by its class, `pm_orboni`. Step 3
 * refuses it where it cannot be paid; step 6 sends the buyer to Orboni's
 * payment page for the order JoomShopping has just made; the package's own
 * addresses (the buyer's return, the page's cancel link, the webhook, the
 * cron) are JoomShopping's step 7 with `js_paymentclass=pm_orboni`, answered
 * here before step 7 does anything of its own.
 */
class pm_orboni extends PaymentRoot
{
    /**
     * Step 3: no key saved, a currency Orboni does not take, or under its
     * least: a sentence instead of the next step.
     */
    public function checkPaymentInfo($params, $pmconfigs)
    {
        $refusal = Gateway::refusal();
        if ($refusal !== '') {
            $this->setErrorMessage($refusal);

            return 0;
        }

        return 1;
    }

    /** The method's settings in the admin (Components → JoomShopping → Options → Payments). */
    public function showAdminFormParams($params)
    {
        Store::language();
        $params = \is_array($params) ? $params : [];
        include __DIR__.'/adminparamsform.php';
    }

    /** Step 6: to Orboni's payment page, or back to the last step with a sentence. */
    public function showEndForm($pmconfigs, $order)
    {
        $page = Gateway::page($order);
        if (isset($page['url'])) {
            Factory::getApplication()->redirect($page['url']);

            exit;
        }
        Gateway::giveBack((int) $order->order_id, (string) ($page['error'] ?? ''));
    }

    /**
     * Step 7: the package's addresses. Each answers and ends the request;
     * any other `act` leads nowhere (order 0), as step 7 expects.
     */
    public function getUrlParams($pmconfigs)
    {
        switch (Factory::getApplication()->getInput()->getCmd('act', '')) {
            case 'notify':
                Gateway::webhook();

                break;

            case 'cron':
                Gateway::cron();

                break;

            case 'return':
                Gateway::buyerReturn();

                break;

            case 'cancel':
                Gateway::cancelLink();

                break;
        }

        return ['order_id' => 0, 'hash' => '', 'checkHash' => 0, 'checkReturnParams' => 0];
    }

    /** Never reached: the package changes orders itself ({@see Sync}). */
    public function checkTransaction($pmconfigs, $order, $act)
    {
        return [0, '', '', []];
    }

    public function getStatusFromResCode($rescode, $pmconfigs)
    {
        return 0;
    }

    /** JoomShopping cancels the order (the buyer came back with Back): the page is closed first. */
    public function beforeCancel($pmconfigs, $order, $payment)
    {
        Gateway::beforeCancel((int) $order->order_id);
    }
}
