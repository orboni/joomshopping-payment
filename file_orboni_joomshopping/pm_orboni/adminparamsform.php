<?php

/**
 * Orboni for JoomShopping: the method's settings, drawn inside JoomShopping's
 * payment method form. The two secrets are never printed back: an empty
 * field keeps the saved one (the "JoomShopping - Orboni" plugin puts it
 * back when the form is saved).
 *
 * @copyright 2026 Orboni
 * @license   GNU General Public License version 2 or later; see LICENSE
 *
 * @var array<string, mixed> $params
 */
\defined('_JEXEC') or exit;

use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\Component\Jshopping\Site\Lib\JSFactory;
use Orboni\JoomShopping\Signature;
use Orboni\JoomShopping\Store;

$e = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$secretKey = trim((string) ($params['secret_key'] ?? ''));
$webhookSecret = trim((string) ($params['webhook_secret'] ?? ''));
$statuses = JSFactory::getModel('orders')->getAllOrderStatus();
$statusList = static function (string $name, int $default, string $description) use ($params, $statuses, $e): string {
    $selected = (int) ($params[$name] ?? 0);

    return HTMLHelper::_('select.genericlist', $statuses, 'pm_params['.$name.']',
        'class="inputbox form-select" style="max-width:280px"', 'status_id', 'name', $selected > 0 ? $selected : $default, 'orboni_'.$name)
        .'<div class="small text-muted">'.$e(Text::_($description)).'</div>';
};
$webhookUrl = Store::url('notify', ['no_lang' => 1]);
$cronUrl = $secretKey !== '' ? Store::url('cron', ['no_lang' => 1, 'key' => Signature::cronKey($secretKey)]) : '';
$hours = isset($params['unpaid_hours']) && $params['unpaid_hours'] !== '' ? (int) $params['unpaid_hours'] : 24;
?>
<div class="col100">
<fieldset class="adminform">
<p><?php echo $e(Text::_('PM_ORBONI_ADMIN_INTRO')); ?>
    <a href="https://orboni.com/docs/joomshopping" target="_blank" rel="noopener"><?php echo $e(Text::_('PM_ORBONI_ADMIN_GUIDE')); ?></a></p>
<table class="admintable" width="100%">
    <tr>
        <td style="width:250px;" class="key"><label for="orboni_secret_key"><?php echo $e(Text::_('PM_ORBONI_SECRET_KEY')); ?></label></td>
        <td>
            <input type="password" class="inputbox form-control" id="orboni_secret_key" name="pm_params[secret_key]" value="" autocomplete="new-password" spellcheck="false" style="max-width:420px"
                placeholder="<?php echo $e($secretKey !== '' ? Text::_('PM_ORBONI_SAVED_KEEP') : 'sk_test_… / sk_live_…'); ?>" />
            <div class="small text-muted"><?php echo $e(Text::_($secretKey !== '' ? ('PM_ORBONI_SECRET_KEY_SAVED_'.(str_starts_with($secretKey, 'sk_live_') ? 'LIVE' : 'TEST')) : 'PM_ORBONI_SECRET_KEY_DESC')); ?></div>
        </td>
    </tr>
    <tr>
        <td class="key"><label for="orboni_webhook_secret"><?php echo $e(Text::_('PM_ORBONI_WEBHOOK_SECRET')); ?></label></td>
        <td>
            <input type="password" class="inputbox form-control" id="orboni_webhook_secret" name="pm_params[webhook_secret]" value="" autocomplete="new-password" spellcheck="false" style="max-width:420px"
                placeholder="<?php echo $e($webhookSecret !== '' ? Text::_('PM_ORBONI_SAVED_KEEP') : 'whsec_…'); ?>" />
            <div class="small text-muted"><?php echo $e(Text::_('PM_ORBONI_WEBHOOK_SECRET_DESC')); ?></div>
        </td>
    </tr>
    <tr>
        <td class="key"><label for="orboni_webhook_url"><?php echo $e(Text::_('PM_ORBONI_WEBHOOK_URL')); ?></label></td>
        <td>
            <input type="text" class="inputbox form-control" id="orboni_webhook_url" value="<?php echo $e($webhookUrl); ?>" readonly onfocus="this.select()" style="width:100%;max-width:720px" />
            <div class="small text-muted"><?php echo $e(Text::_('PM_ORBONI_WEBHOOK_URL_DESC')); ?></div>
        </td>
    </tr>
    <tr>
        <td class="key"><label for="orboni_cron_url"><?php echo $e(Text::_('PM_ORBONI_CRON_URL')); ?></label></td>
        <td>
            <?php if ($cronUrl !== '') { ?>
                <input type="text" class="inputbox form-control" id="orboni_cron_url" value="<?php echo $e($cronUrl); ?>" readonly onfocus="this.select()" style="width:100%;max-width:720px" />
                <div class="small text-muted"><?php echo $e(Text::_('PM_ORBONI_CRON_URL_DESC')); ?></div>
            <?php } else { ?>
                <div class="small text-muted" id="orboni_cron_url"><?php echo $e(Text::_('PM_ORBONI_CRON_URL_LATER')); ?></div>
            <?php } ?>
        </td>
    </tr>
    <tr>
        <td class="key"><?php echo $e(Text::_('PM_ORBONI_STATUS_PAID')); ?></td>
        <td><?php echo $statusList('transaction_end_status', Store::statusPaid(), 'PM_ORBONI_STATUS_PAID_DESC'); ?></td>
    </tr>
    <tr>
        <td class="key"><?php echo $e(Text::_('PM_ORBONI_STATUS_WAITING')); ?></td>
        <td><?php echo $statusList('transaction_pending_status', Store::statusWaiting(), 'PM_ORBONI_STATUS_WAITING_DESC'); ?></td>
    </tr>
    <tr>
        <td class="key"><?php echo $e(Text::_('PM_ORBONI_STATUS_CANCELLED')); ?></td>
        <td><?php echo $statusList('transaction_failed_status', Store::statusCancelled(), 'PM_ORBONI_STATUS_CANCELLED_DESC'); ?></td>
    </tr>
    <tr>
        <td class="key"><label for="orboni_unpaid_hours"><?php echo $e(Text::_('PM_ORBONI_UNPAID_HOURS')); ?></label></td>
        <td>
            <input type="number" min="0" max="720" step="1" class="inputbox form-control" id="orboni_unpaid_hours" name="pm_params[unpaid_hours]" value="<?php echo $hours; ?>" style="max-width:120px" />
            <div class="small text-muted"><?php echo $e(Text::_('PM_ORBONI_UNPAID_HOURS_DESC')); ?></div>
        </td>
    </tr>
    <tr>
        <td class="key"><?php echo $e(Text::_('PM_ORBONI_DEBUG')); ?></td>
        <td>
            <?php echo HTMLHelper::_('select.booleanlist', 'pm_params[debug]', 'class="inputbox"', (int) ($params['debug'] ?? 0)); ?>
            <div class="small text-muted"><?php echo $e(Text::_('PM_ORBONI_DEBUG_DESC')); ?></div>
        </td>
    </tr>
</table>
</fieldset>
</div>
