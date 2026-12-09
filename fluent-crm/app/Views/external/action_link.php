<?php

defined('ABSPATH') || exit;

/*
 * Hand-off page for an email link that runs actions (Smart Link or funnel Link Click goal).
 * The script posts the form at once. The POST applies the actions and redirects to the target.
 * See \FluentCrm\App\Services\ActionLinkGuard.
 *
 * @var string $action      URL the form posts to
 * @var array  $fields      hidden fields, including the nonce
 * @var bool   $auto_submit false for a request that looks like a scanner
 * @var string $storage_key sessionStorage key that marks this link as already opened in this tab
 */
?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
    <meta charset="utf-8"/>
    <meta name="viewport" content="width=device-width, initial-scale=1"/>
    <meta name="robots" content="noindex, nofollow"/>
    <meta name="referrer" content="no-referrer"/>
    <meta name="color-scheme" content="light dark"/>
    <title><?php esc_html_e('Opening your link', 'fluent-crm'); ?></title>
    <style>
        body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center; background: #f5f7fa; color: #1f2937; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; }
        .fc_al_box { text-align: center; padding: 24px 16px; max-width: 420px; }
        .fc_al_box p { margin: 0 0 16px; font-size: 15px; line-height: 1.5; }
        .fc_al_box button { cursor: pointer; border: 0; border-radius: 6px; padding: 10px 24px; font-size: 15px; background: #2563eb; color: #fff; }
        .fc_al_box button:hover, .fc_al_box button:focus { background: #1d4ed8; }
        /* With the automatic submit, the page normally leaves before this shows. */
        .fc_al_delayed { animation: fc_al_show 0s 1.5s both; }
        @keyframes fc_al_show { from { visibility: hidden; } to { visibility: visible; } }
        @media (prefers-color-scheme: dark) {
            body { background: #111827; color: #e5e7eb; }
            .fc_al_box button { background: #3b82f6; }
            .fc_al_box button:hover, .fc_al_box button:focus { background: #2563eb; }
        }
    </style>
</head>
<body>
<div class="fc_al_box<?php echo $auto_submit ? ' fc_al_delayed' : ''; ?>">
    <form id="fc_action_link_form" method="post" action="<?php echo esc_url($action); ?>">
        <?php foreach ($fields as $fieldName => $fieldValue): ?>
            <input type="hidden" name="<?php echo esc_attr($fieldName); ?>" value="<?php echo esc_attr($fieldValue); ?>"/>
        <?php endforeach; ?>
        <p><?php esc_html_e('Press Continue to open your link.', 'fluent-crm'); ?></p>
        <button type="submit"><?php esc_html_e('Continue', 'fluent-crm'); ?></button>
    </form>
</div>
<?php
if ($auto_submit) {
    $script = '(function () {
        var form = document.getElementById("fc_action_link_form");
        var key = ' . wp_json_encode($storage_key) . ';
        var nav = window.performance && performance.getEntriesByType ? performance.getEntriesByType("navigation")[0] : null;
        var seen = false;
        try { seen = !!window.sessionStorage.getItem(key); } catch (e) {}
        if (navigator.webdriver || seen || (nav && nav.type === "back_forward")) {
            return;
        }
        try { window.sessionStorage.setItem(key, "1"); } catch (e) {}
        form.submit();
    })();';
    wp_print_inline_script_tag($script);
}
?>
</body>
</html>
