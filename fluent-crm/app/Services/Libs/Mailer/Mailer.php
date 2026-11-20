<?php

namespace FluentCrm\App\Services\Libs\Mailer;

use FluentCrm\App\Services\Helper;
use FluentCrm\Framework\Support\Arr;

class Mailer
{
    public static function send($data, $subscriber = null, $emailModel = null, $preThrottled = false)
    {
        // A host can turn off FluentCRM email for a site, for example until the site has its own email provider:
        // define('FLUENTCRM_DISABLE_BULK_EMAIL', true). Despite the name, this covers every email sent through here:
        // queued ones (campaigns, sequences, automations), which are marked failed and can be resent later, and single
        // ones (double opt-in, test emails, link requests). A constant, not a filter: this runs for every email.
        if (defined('FLUENTCRM_DISABLE_BULK_EMAIL') && FLUENTCRM_DISABLE_BULK_EMAIL) {
            return new \WP_Error('fluentcrm_bulk_email_disabled', __('Email sending is turned off on this site.', 'fluent-crm'));
        }

        $headers = static::buildHeaders($data, $subscriber, $emailModel);

        if (apply_filters('fluent_crm/is_simulated_mail', false, $data, $headers)) {
            return true;
        }

        $to = $data['to']['email'];

        if (!$to) {
            return false;
        }

        if (self::willIncludeName()) {
            if ($name = static::cleanDisplayName(Arr::get($data, 'to.name'))) {
                $to = $name . ' <' . $to . '>';
            }
        }

        // Global rate cap for every send. Bulk handlers throttle earlier and pass $preThrottled.
        if (!$preThrottled) {
            GlobalRateLimiter::throttle($data);
        }

        return wp_mail(
            $to,
            $data['subject'],
            $data['body'],
            $headers
        );
    }

    protected static function buildHeaders($data, $subscriber = null, $emailModel = null)
    {
        $data = apply_filters('fluent_crm/email_data_before_headers', $data, $subscriber, $emailModel);

        $headers = [];

        $contentType = Arr::get($data, 'headers.Content-Type');
        if ($contentType) {
            $headers[] = "Content-Type: {$contentType}";
        } else {
            $headers[] = "Content-Type: text/html; charset=UTF-8";
        }

        $from = Arr::get($data, 'headers.From');
        $replyTo = Arr::get($data, 'headers.Reply-To');

        if ($from) {
            $headers[] = "From: {$from}";
        }

        // Set Reply-To Header
        if ($replyTo) {
            $headers[] = "Reply-To: {$replyTo}";
        }

        if ($subscriber && apply_filters('fluent_crm/enable_unsub_header', true, $data, $subscriber, $emailModel)) {
            $campaign = ($emailModel && $emailModel->campaign) ? $emailModel->campaign : null;
            $isTransactional = $campaign && Arr::get($campaign->settings, 'is_transactional') == 'yes';
            if (!$isTransactional) {
                $args = [
                    FLUENTCRM_EXTERNAL_URL_PARAM => 1,
                    'route'                      => 'unsubscribe',
                    'secure_hash'                => fluentCrmGetContactManagedHash($subscriber->id)
                ];
                if ($emailModel) {
                    $args['ce_id'] = $emailModel->id;
                }

                $unsubscribeUrl = add_query_arg($args, Helper::getSiteUrl('index.php'));

                $headers[] = "List-Unsubscribe: <{$unsubscribeUrl}>";
                $headers[] = "List-Unsubscribe-Post: List-Unsubscribe=One-Click";
            }
        }

        return apply_filters('fluent_crm/email_headers', $headers, $data, $subscriber, $emailModel);
    }

    /**
     * Make a contact name safe to use as the display name in a "Name <email>" To value.
     *
     * wp_mail() and most SMTP plugins split a string To value on every comma and ignore
     * quotes, so a name such as "x,someone@example.com,y" would add a recipient. Contacts
     * can set their own name through public forms, so the address separators and quoting
     * characters are replaced with spaces instead of being quoted.
     *
     * @param mixed $name
     * @return string Empty when nothing printable is left.
     */
    protected static function cleanDisplayName($name)
    {
        if (!is_string($name) || $name === '') {
            return '';
        }

        $name = str_replace([',', ';', '<', '>', '"', '\\'], ' ', sanitize_text_field($name));

        return trim(preg_replace('/\s+/', ' ', $name));
    }

    private static function willIncludeName()
    {
        static $status = null;
        if ($status !== null) {
            return $status;
        }
        $status = apply_filters('fluent_crm/enable_mailer_to_name', true);
        return $status;
    }
}
