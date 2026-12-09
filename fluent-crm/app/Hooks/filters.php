<?php

/**
 * @var $app \FluentCrm\Framework\Foundation\Application $app
 */

/*
 * Register hooks with add_action() / add_filter() and a [$object, 'method'] callback.
 * Handler classes live in FluentCrm\App\Hooks\Handlers.
 */

add_filter('fluent_crm/countries', [new \FluentCrm\App\Hooks\Handlers\CountryNames(), 'get']);

(new \FluentCrm\App\Hooks\Handlers\EmailDesignTemplates())->register();

$purchaseHistory = new \FluentCrm\App\Hooks\Handlers\PurchaseHistory();
add_filter('fluent_crm/purchase_history_woocommerce', [$purchaseHistory, 'wooOrders'], 10, 2);
add_filter('fluent_crm/purchase_history_edd', [$purchaseHistory, 'eddOrders'], 10, 2);
add_filter('fluent_crm/purchase_history_payform', [$purchaseHistory, 'payformSubmissions'], 10, 2);
add_filter('fluent_crm/purchase_history_pmpro', [$purchaseHistory, 'pmproOrders'], 10, 2);

// Fluent Forms Integration
(new \FluentCrm\App\Hooks\Handlers\FormSubmissions())->register();

/*
 * The optional third argument is the smartcode level (basic, private or credential; see
 * ShortcodeParser::parse()). It defaults to private; only an email to the contact's own inbox passes credential.
 */
add_filter('fluent_crm/parse_campaign_email_text', function ($text, $subscriber, $level = 'private') {
    return \FluentCrm\App\Services\Libs\Parser\Parser::parse($text, $subscriber, $level);
}, 10, 3);

/*
 * Smartcode parsing for stored notes (contact notes, automation activity notes). Private level: the
 * result is readable by every contact reader, so access-token smartcodes never resolve.
 */
add_filter('fluent_crm/parse_contact_note_text', function ($text, $subscriber) {
    return \FluentCrm\App\Services\Libs\Parser\Parser::parse($text, $subscriber, 'private');
}, 10, 2);

add_filter('fluent_crm/parse_extended_crm_text', function ($text, $subscriber, $level = 'private') {
    if (!$subscriber) {
        return $text;
    }

    return \FluentCrm\App\Services\Libs\Parser\Parser::parseCrmValue($text, $subscriber, $level);
}, 10, 3);



(new \FluentCrm\App\Hooks\Handlers\FluentBlockPatternHandler())->register();

/*
 * deprecated Hooks
 * @todo: Remove this by January 2023
 */
add_filter('fluentcrm_parse_campaign_email_text', function ($text, $subscriber) {
    if (!$subscriber) {
        return $text;
    }

    _deprecated_hook('fluentcrm_parse_campaign_email_text', '2.6.6', 'fluent_crm/parse_campaign_email_text', 'Use fluent_crm/parse_campaign_email_text filter hook instead');

    return \FluentCrm\App\Services\Libs\Parser\Parser::parse($text, $subscriber);
}, 10, 2);

add_filter('fluentcrm_email-design-template-plain', function ($emailBody, $templateData, $campaign) {
    _deprecated_hook('fluentcrm_email-design-template-plain', '2.6.6', 'fluent_crm/email-design-template-plain', 'Use fluent_crm/email-design-template-plain filter hook instead');
    return (new \FluentCrm\App\Hooks\Handlers\EmailDesignTemplates())->addPlainTemplate($emailBody, $templateData, $campaign);
}, 10, 3);

add_filter('fluentcrm_email-design-template-simple', function ($emailBody, $templateData, $campaign) {
    _deprecated_hook('fluentcrm_email-design-template-simple', '2.6.6', 'fluent_crm/email-design-template-simple', 'Use fluent_crm/email-design-template-simple filter hook instead');
    return (new \FluentCrm\App\Hooks\Handlers\EmailDesignTemplates())->addSimpleTemplate($emailBody, $templateData, $campaign);
}, 10, 3);

add_filter('fluentcrm_email-design-template-classic', function ($emailBody, $templateData, $campaign) {
    _deprecated_hook('fluentcrm_email-design-template-classic', '2.6.6', 'fluent_crm/email-design-template-classic', 'Use fluent_crm/email-design-template-classic filter hook instead');
    return (new \FluentCrm\App\Hooks\Handlers\EmailDesignTemplates())->addClassicTemplate($emailBody, $templateData, $campaign);
}, 10, 3);

add_filter('fluentcrm_email-design-template-raw_classic', function ($emailBody, $templateData, $campaign) {
    _deprecated_hook('fluentcrm_email-design-template-raw_classic', '2.6.6', 'fluent_crm/email-design-template-raw_classic', 'Use fluent_crm/email-design-template-raw_classic filter hook instead');
    return (new \FluentCrm\App\Hooks\Handlers\EmailDesignTemplates())->addRawClassicTemplate($emailBody, $templateData, $campaign);
}, 10, 3);

add_filter('fluentcrm_email-design-template-web_preview', function ($emailBody, $templateData, $campaign) {
    _deprecated_hook('fluentcrm_email-design-template-web_preview', '2.6.6', 'fluent_crm/email-design-template-web_preview', 'Use fluent_crm/email-design-template-web_preview filter hook instead');
    return (new \FluentCrm\App\Hooks\Handlers\EmailDesignTemplates())->addWebPreviewTemplate($emailBody, $templateData, $campaign);
}, 10, 3);

/*
 * </deprecated_hooks_end>
 */
