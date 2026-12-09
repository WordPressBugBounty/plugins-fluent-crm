<?php

/**
 * @var \FluentCrm\Framework\Foundation\Application $app
 */

/*
 * Register hooks with add_action() / add_filter() and a [$object, 'method'] callback.
 * Handler classes live in FluentCrm\App\Hooks\Handlers.
 */

// Init scheduled tasks

\FluentCrm\App\Hooks\Handlers\Scheduler::register();
(new \FluentCrm\App\Hooks\Handlers\FluentBlockEditorHandler())->register();
(new \FluentCrm\App\Hooks\Handlers\FluentConditionalContentBlockHandler())->register();
(new \FluentCrm\App\Modules\AbandonCart\AbandonCart())->register();


(new \FluentCrm\App\Hooks\Handlers\AutoSubscribeHandler())->register();

// The WhatsApp module is initialized by FluentCampaign Pro.

add_action('fluentcrm_contacts_filter_subscriber', function ($query, $filters) {
    return (new \FluentCrm\App\Models\Subscriber)->buildGeneralPropertiesFilterQuery($query, $filters);
}, 10, 2);

add_action('fluentcrm_contacts_filter_segment', function ($query, $filters) {
    return (new \FluentCrm\App\Models\Subscriber)->buildSegmentFilterQuery($query, $filters);
}, 10, 2);

add_action('fluentcrm_contacts_filter_custom_fields', function ($query, $filters) {
    return (new \FluentCrm\App\Models\Subscriber)->buildCustomFieldsFilterQuery($query, $filters);
}, 10, 2);

add_action('fluentcrm_contacts_filter_activities', function ($query, $filters) {
    return (new \FluentCrm\App\Models\Subscriber)->buildActivitiesFilterQuery($query, $filters);
}, 10, 2);


// Add admin init

(new \FluentCrm\App\Hooks\Handlers\AdminMenu())->register();
(new \FluentCrm\App\Hooks\Handlers\ExternalPages())->register();
(new \FluentCrm\App\Hooks\Handlers\PrefFormHandler())->register();



/*
 * Integrations & Funnels Handler Init
 */

(new \FluentCrm\App\Hooks\Handlers\FunnelHandler())->register();

// FluentCart's modal checkout calls die() during init@10, so CheckoutSubscription registers at init@1.
add_action('init', function () {
    if (defined('FLUENTCART_VERSION')) {
        (new \FluentCrm\App\Services\ExternalIntegrations\FluentCart\CheckoutSubscription())->init();
    }
}, 1);

// All external integrations (FluentCart::init() runs here too, minus CheckoutSubscription)
add_action('init', function () {
    (new \FluentCrm\App\Hooks\Handlers\Integrations())->register();
}, 10);



/*
 * Cleanup Hooks
 */
(new \FluentCrm\App\Hooks\Handlers\Cleanup())->register();

add_action('fluent_crm/debug_log', function ($logData) {
    if (!is_array($logData) || empty($logData['title'])) {
        return;
    }

    \FluentCrm\App\Services\Helper::debugLog($logData['title'], \FluentCrm\Framework\Support\Arr::get($logData, 'description', ''), \FluentCrm\Framework\Support\Arr::get($logData, 'type', 'info'));
});

/*
 * Admin Bar
 */
(new \FluentCrm\App\Hooks\Handlers\AdminBar())->register();

add_action('wp_ajax_nopriv_fluentcrm-post-campaigns-emails-processing', function () use ($app) {
    $campaignId = isset($_REQUEST['campaign_id']) ? intval($_REQUEST['campaign_id']) : 0;

    if ($campaignId) {
        // Continue processing a specific campaign — skip housekeeping/discovery
        \FluentCrm\App\Hooks\Handlers\Scheduler::processCampaignById($campaignId);
    } else {
        // No campaign ID — run full discovery (backward compat)
        \FluentCrm\App\Hooks\Handlers\Scheduler::processFiveMinutes();
    }

    wp_send_json_success([
        'message' => 'success',
        'time'    => time()
    ]);
});

// Continues a funnel processor run that stopped with due jobs left. The processor lock is the guard.
add_action('wp_ajax_nopriv_fluentcrm-post-automation-processing', function () {
    do_action('fluent_crm_process_automation');

    nocache_headers();
    wp_send_json_success([
        'message' => 'success',
        'time'    => time()
    ]);
});

/*
 * For Short URL Redirect
 */
add_action('wp_loaded', function () use ($app) {
    if (isset($_GET['ns_url'])) {
        (new \FluentCrm\App\Hooks\Handlers\RedirectionHandler())->redirect($_GET);
    }
});

/*
 * Contact Activity Logger Class Init
 */
add_action('init', function () {
    (new \FluentCrm\App\Hooks\Handlers\ContactActivityLogger())->register();
    (new \FluentCrm\App\Hooks\Handlers\ActivityLogHandler())->register();
    (new \FluentCrm\App\Hooks\Handlers\AuditLogHandler())->register();
});

/*
 * Setup-wizard
 */
if (!empty($_GET['page']) && 'fluentcrm-setup' == $_GET['page']) {
    add_action('admin_menu', function () {
        add_dashboard_page('FluentCRM Setup', 'FluentCRM Setup', 'manage_options', 'fluentcrm-setup', function () {
            return '';
        });
    });

    add_action('current_screen', function () {
        new \FluentCrm\App\Hooks\Handlers\SetupWizard();
    }, 999);
}


// These requests can render contact-specific shortcodes and builder conditions into public pages.
add_action('send_headers', function () {
    if (empty($_COOKIE['fc_hash_secure']) && empty($_REQUEST['_fc_secure_hash'])) {
        return;
    }

    /**
     * Filter whether pages requested by a cookie-identified contact are kept out of shared caches.
     * Return false only when no public page renders contact-specific content, or the page cache
     * already varies on the fc_hash_secure cookie.
     *
     * @param bool Whether to send no-cache headers. Default true.
     */
    if (!apply_filters('fluent_crm/no_cache_for_identified_contact', true)) {
        return;
    }

    if (!defined('DONOTCACHEPAGE')) {
        define('DONOTCACHEPAGE', true);
    }
    nocache_headers();
});

add_shortcode('fluentcrm_pref', function ($atts, $content) {
    return (new \FluentCrm\App\Hooks\Handlers\PrefFormHandler())->handleShortCode($atts, $content);
});

add_shortcode('fluentcrm_content', function ($atts, $content) {
    $result = (new \FluentCrm\App\Hooks\Handlers\PrefFormHandler())->handleDynamicContentShortCode($atts, $content);
    return wp_kses_post($result);
});

// require the CLI
if (defined('WP_CLI') && WP_CLI) {
    \WP_CLI::add_command('fluent_crm', '\FluentCrm\App\Hooks\CLI\Commands');
}

add_action('admin_notices', function () {
    if (defined('FLUENTCAMPAIGN_FRAMEWORK_VERSION') && FLUENTCAMPAIGN_FRAMEWORK_VERSION < 3) {
        $updateUrl = admin_url('plugins.php?s=fluentcampaign=pro&plugin_status=all&fluentcrm_pro_check_update=' . time());
        echo '<div class="fc_notice notice notice-error fc_notice_error"><h3>' . esc_html__('Update FluentCRM Pro Plugin', 'fluent-crm') . '</h3><p>' . sprintf(
                /* translators: %1$s: opening link tag to the plugin update screen, %2$s: closing link tag */
                esc_html__('You are using an out-of-date version of FluentCRM Pro. %1$sPlease update FluentCRM Pro to the latest version%2$s.', 'fluent-crm'),
                '<a href="' . esc_url($updateUrl) . '">',
                '</a>'
            ) . '</p></div>';
    }
});

/*
 * For REST API Nonce Renew
 */
add_action('wp_ajax_fluentcrm_renew_rest_nonce', function () {
    if (!\FluentCrm\App\Services\PermissionManager::currentUserPermissions()) {
        wp_send_json([
            'error' => 'You do not have permission to do this'
        ], 403);
    }
    wp_send_json([
        'nonce' => wp_create_nonce('wp_rest'),
        'time'  => time()
    ], 200);
});

/*
 * Add custom CSS for fcrm_notice
 */
add_action('admin_head', function () {
    echo '<style>
        .fcrm_notice {
            background: #ffffff;
            border: 1px solid #E1E4EA;
            border-left: 3px solid #FB3748;
            padding: 10px 12px !important;
            border-radius: 8px;
            margin-bottom: 5px;
        }
    </style>';
});

/*
 * MCP: register abilities for the WordPress Abilities API.
 * Skipped when wp_register_ability is undefined or the mcp_enabled option is off.
 */
add_action('init', function () {
    if (!function_exists('wp_register_ability')) {
        return;
    }

    if (fluentcrm_get_option('mcp_enabled', 'yes') !== 'yes') {
        return;
    }

    (new \FluentCrm\App\Modules\MCP\MCPInit())->init();
}, 5);
