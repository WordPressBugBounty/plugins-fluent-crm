<?php

namespace FluentCrm\App\Hooks\Handlers;

use FluentCrm\App\Models\Campaign;
use FluentCrm\App\Models\CampaignEmail;
use FluentCrm\App\Models\CampaignUrlMetric;
use FluentCrm\App\Models\UrlStores;
use FluentCrm\App\Services\ActionLinkGuard;
use FluentCrm\Framework\Support\Arr;

/**
 *  RedirectionHandler Class
 *
 * @package FluentCrm\App\Hooks
 *
 * @version 1.0.0
 */
class RedirectionHandler
{
    /**
     * Make the verified contact available to this request even if response headers have been sent.
     */
    private function setVerifiedClickCookies($campaignEmail)
    {
        if ($this->wasSentToCurrentAddress($campaignEmail)) {
            $secureHash = fluentCrmGetContactSecureHash($campaignEmail->subscriber_id);
            $_COOKIE['fc_hash_secure'] = $secureHash;
            if (!headers_sent()) {
                setcookie('fc_hash_secure', $secureHash, time() + 90 * DAY_IN_SECONDS, COOKIEPATH, COOKIE_DOMAIN, is_ssl(), true);
            }
        }
        if ($campaignEmail->campaign_id && !headers_sent()) {
            $this->setCampaignAttributionCookies($campaignEmail->campaign_id);
        }
    }

    /**
     * Keep the numeric campaign cookie for addons and authenticate it for FluentCart.
     */
    private function setCampaignAttributionCookies($campaignId)
    {
        $expires = time() + 28 * DAY_IN_SECONDS;
        $signature = wp_hash('fluentcrm-attribution|' . $campaignId . '|' . $expires, 'auth');
        setcookie('fc_cid', $campaignId, $expires, COOKIEPATH, COOKIE_DOMAIN, is_ssl(), true);
        setcookie('fc_cid_proof', $expires . '.' . $signature, $expires, COOKIEPATH, COOKIE_DOMAIN, is_ssl(), true);
    }

    /**
     * Set by trackUrlClick() when the link runs actions and the actions wait for the hand-off POST.
     *
     * @var CampaignEmail|null
     */
    protected $pendingActionEmail = null;

    /**
     * How redirect() answers instead of a plain redirect: an ActionLinkGuard::decide() result
     * ("auto" or a scanner reason) or head_request. Null for a plain redirect.
     *
     * @var string|null
     */
    protected $pendingDecision = null;

    public function redirect($data)
    {
        nocache_headers();

        $mailId = false;
        $urlSlug = sanitize_text_field($data['ns_url']);

        if (isset($data['mid'])) {
            $mailId = intval($data['mid']);
        }

        $urlData = fluentCrmGetFromCache('url_' . $urlSlug, function () use ($urlSlug) {
            return UrlStores::getRowByShort($urlSlug);
        });

        if (!$urlData) {
            return;
        }

        if (isset($data['fch'])) {
            $urlData->url_token = $data['fch'];
        }

        $isAnonymousClick = isset($data['ano']);

        $redirectUrl = trim($this->trackUrlClick($mailId, $urlData, $isAnonymousClick));
        $redirectUrl = htmlspecialchars_decode($redirectUrl);

        if ($this->pendingDecision !== null) {
            if ($this->pendingDecision !== 'head_request') {
                do_action('fluentcrm_email_url_click', $redirectUrl, $mailId, $urlData);
            }
            ActionLinkGuard::renderHandOff([
                'ns'          => $urlSlug,
                'mid'         => $mailId,
                'fch'         => $urlData->url_token,
                'signed_hash' => sanitize_text_field((string)Arr::get($data, 'signed_hash', '')),
                'ano'         => $isAnonymousClick ? 1 : '',
            ], $this->pendingActionEmail, $urlData, $this->pendingDecision);
        }

        if (!$redirectUrl) {
            wp_redirect(home_url(), 307);
            exit;
        }

        // remove zero width space
        $redirectUrl = str_replace(["\xE2\x80\x8B", '%E2%80%8B'], '', $redirectUrl);
        if (!self::isHeadRequest()) {
            do_action('fluentcrm_email_url_click', $redirectUrl, $mailId, $urlData);
        }
        wp_redirect($redirectUrl, 307);
        exit;
    }

    public function trackUrlClick($mailId, $urlData, $isAnonymousClick = false)
    {
        // A HEAD request only checks the link: no click, no open, no cookie, no actions. An action
        // link answers an empty 200, so the HEAD learns nothing about where it leads.
        if (self::isHeadRequest()) {
            if (ActionLinkGuard::isActionUrl($urlData->url)) {
                $this->pendingDecision = 'head_request';
            }
            return $urlData->url;
        }

        if (!$mailId) {
            return $urlData->url;
        }

        $campaignEmail = CampaignEmail::with(['subscriber'])->find($mailId);

        if (!$campaignEmail || !$campaignEmail->subscriber) {
            return $urlData->url;
        }

        $campaign = fluentCrmGetFromCache('campaign_' . $campaignEmail->campaign_id, function () use ($campaignEmail) {
            return Campaign::withoutGlobalScopes()->find($campaignEmail->campaign_id);
        });

        if (!$campaign) {
            return $urlData->url;
        }

        // Without a valid fch token, redirect but record no metrics.
        if (empty($urlData->url_token) || substr($campaignEmail->email_hash, 0, 8) !== $urlData->url_token) {
            return $urlData->url;
        }

        // Read the visitor's cookies before this click sets fc_hash_secure below.
        $knownVisitor = ActionLinkGuard::isActionUrl($urlData->url) ? ActionLinkGuard::visitorProof() : '';

        // A tracked click also counts as an open, unless the campaign's review step set opens to
        // anonymous or off: an identified open would then name a contact the setting keeps out.
        $clickCountsAsOpen = !$isAnonymousClick && !Campaign::sanitizeTrackingChoice(Arr::get((array) $campaign->settings, 'open_tracking'));

        if (!$campaignEmail->is_open && $clickCountsAsOpen) {
            do_action('fluent_crm/email_opened', $campaignEmail);
        }

        if (!$isAnonymousClick) {
            CampaignUrlMetric::maybeInsert([
                'url_id'        => $urlData->id,
                'campaign_id'   => $campaignEmail->campaign_id,
                'subscriber_id' => $campaignEmail->subscriber_id,
                'type'          => 'click',
                'ip_address'    => FluentCrm('request')->getIp(fluentCrmWillAnonymizeIp())
            ]);
        }

        $url = $urlData->url;

        $url = str_replace('&amp;', '&', $url);
        $url = esc_url_raw($url);

        $decision = (ActionLinkGuard::isActionUrl($url) && ActionLinkGuard::isEnabled())
            ? ActionLinkGuard::decide($campaignEmail, $urlData, $knownVisitor)
            : 'direct';

        // The hand-off POST sets the tracking cookies. Setting them on this GET would let a scanner
        // that fetches the same link again come back as a known visitor.
        $waitsForPost = !in_array($decision, ['direct', 'known_visitor'], true);

        $tokenVerified = false;

        /**
         * Filter whether to use cookies for FluentCRM redirection.
         *
         * This filter allows you to control whether cookies should be used for tracking
         * FluentCRM redirection. By default, it is set to true.
         *
         * @param bool Whether to use cookies for redirection. Default true.
         * @since 2.8.44
         *
         */
        if (!$waitsForPost && apply_filters('fluent_crm/will_use_cookie', true) && !empty($urlData->url_token)) {
            // validate the URL token here
            if (substr($campaignEmail->email_hash, 0, 8) === $urlData->url_token) {
                $tokenVerified = true;
                $this->setVerifiedClickCookies($campaignEmail);
            }
        }

        (new Cleanup())->clearUnverifiedEmailOnClick($campaignEmail);

        do_action('fluent_crm/email_url_clicked', $campaignEmail, $urlData);

        $args = $campaign->getUtmParams();

        if (!$isAnonymousClick) {
            // One UPDATE in MySQL, so two clicks at once both count. COALESCE: most rows start
            // with click_counter NULL, and NULL + 1 stays NULL.
            $columns = ['click_counter' => fluentCrmDb()->raw('COALESCE(`click_counter`, 0) + 1')];
            if ($clickCountsAsOpen) {
                $columns['is_open'] = 1;
            }
            CampaignEmail::where('id', $campaignEmail->id)->update($columns);

            $campaignEmail->click_counter = (int)$campaignEmail->click_counter + 1;
            if ($clickCountsAsOpen) {
                $campaignEmail->is_open = 1;
            }
            $campaignEmail->syncOriginalAttributes(['click_counter', 'is_open']);
            if ($campaignEmail->isDirty()) {
                $campaignEmail->save(); // anything a hook changed on the model before this point
            }
            // A click proves the address receives mail.
            (new Cleanup())->resetSoftBounceCount($campaignEmail->subscriber);
        } else {
            do_action('fluent_crm/anonymous_email_url_clicked', $url, $campaign, $campaignEmail);
        }

        if ($isAnonymousClick) {
            // Anonymous click tracking: the activity log stores the IP anonymized (wp_privacy_anonymize_ip).
            $forceAnonymizedIp = function () {
                return true;
            };
            add_filter('fluent_crm/anonymize_ip', $forceAnonymizedIp, PHP_INT_MAX);
            do_action('fluent_crm/track_activity_by_subscriber', $campaignEmail->subscriber);
            remove_filter('fluent_crm/anonymize_ip', $forceAnonymizedIp, PHP_INT_MAX);
        } else {
            do_action('fluent_crm/track_activity_by_subscriber', $campaignEmail->subscriber);
        }

        if ($waitsForPost) {
            // The actions wait for the hand-off POST.
            $this->pendingActionEmail = $campaignEmail;
            $this->pendingDecision = $decision;
        } else {
            if ($decision !== 'direct') {
                ActionLinkGuard::report('fluent_crm/action_link_confirmed', $decision, $campaignEmail, $urlData);
            }
            $args = $this->runActionLinkHooks($campaignEmail, $urlData, $url, $tokenVerified, (string)Arr::get($_REQUEST, 'signed_hash', ''), $args);
        }

        if ($args) {
            $url = add_query_arg($args, $url);
        }

        return $url;
    }

    /**
     * Whether the email went to the address its contact holds now.
     *
     * Only such a click sets fc_hash_secure. The cookie stands for "this browser read the contact's
     * inbox" (Helper::hasSecureCookieForEmail()), and an email sent to an address the contact has
     * since left shows nothing about the new one. An email with no stored address is accepted.
     *
     * @param \FluentCrm\App\Models\CampaignEmail $campaignEmail with its subscriber loaded
     * @return bool
     */
    private function wasSentToCurrentAddress($campaignEmail)
    {
        $sentTo = (string)$campaignEmail->email_address;

        return !$sentTo || strtolower($sentTo) === strtolower((string)$campaignEmail->subscriber->email);
    }

    /**
     * Applies an action link's hooks after the hand-off POST (see ActionLinkGuard::confirm()).
     *
     * Checks the email token again, because the POST comes from the client. The click itself was
     * already recorded on the GET, so this records no metric. Pro's listeners usually redirect and
     * exit inside the hooks; when nothing exits, the return value is where to send the browser.
     *
     * @param int $mailId fc_campaign_emails id
     * @param object $urlData fc_url_stores row, with url_token set from the posted fch
     * @param string $signedHash signed_hash from the original email link, for Smart Link auto-login
     * @param bool $isAnonymousClick
     * @return string redirect URL
     */
    public function confirmActionLink($mailId, $urlData, $signedHash = '', $isAnonymousClick = false)
    {
        $campaignEmail = $mailId ? CampaignEmail::with(['subscriber'])->find($mailId) : null;

        if (!$campaignEmail || !$campaignEmail->subscriber) {
            return $urlData->url;
        }

        if (empty($urlData->url_token) || substr($campaignEmail->email_hash, 0, 8) !== $urlData->url_token) {
            return $urlData->url;
        }

        $campaign = fluentCrmGetFromCache('campaign_' . $campaignEmail->campaign_id, function () use ($campaignEmail) {
            return Campaign::withoutGlobalScopes()->find($campaignEmail->campaign_id);
        });

        $tokenVerified = false;

        // Same cookie rule as trackUrlClick(): Pro's auto-login needs the current contact to match.
        if (apply_filters('fluent_crm/will_use_cookie', true)) {
            $tokenVerified = true;
            $this->setVerifiedClickCookies($campaignEmail);
        }

        ActionLinkGuard::report('fluent_crm/action_link_confirmed', $isAnonymousClick ? 'confirmed_anonymous' : 'confirmed', $campaignEmail, $urlData);

        $url = esc_url_raw(str_replace('&amp;', '&', $urlData->url));
        $args = $campaign ? $campaign->getUtmParams() : [];

        $args = $this->runActionLinkHooks($campaignEmail, $urlData, $url, $tokenVerified, $signedHash, $args);

        if ($args) {
            $url = add_query_arg($args, $url);
        }

        return $url;
    }

    /**
     * Fires the Smart Link and Link Click goal hooks for a verified email click.
     *
     * @param CampaignEmail $campaignEmail
     * @param object $urlData
     * @param string $url sanitized stored URL
     * @param bool $tokenVerified the fch token matched and the tracking cookie is set
     * @param string $signedHash
     * @param array $args query args for the fallback redirect
     * @return array $args, with the goal's cache-busting timer added for a Link Click goal URL
     */
    protected function runActionLinkHooks($campaignEmail, $urlData, $url, $tokenVerified, $signedHash, $args)
    {
        if (strpos($url, 'route=smart_url') !== false) {
            $url_components = wp_parse_url($url);
            parse_str(Arr::get($url_components, 'query', ''), $params);

            if (!empty($params['slug'])) {
                $subscriber = $campaignEmail->subscriber;

                $isSecure = $tokenVerified && $signedHash && \FluentCrm\App\Services\Helper::verifySmartUrlHash($campaignEmail->email_hash, $signedHash);

                if ($isSecure) {
                    do_action('fluent_crm/smart_link_verified', $subscriber);
                }

                do_action('fluentcrm_smartlink_clicked_direct', sanitize_text_field($params['slug']), $subscriber, $campaignEmail);
            }
        }

        if (strpos($urlData->url, 'route=bnu') !== false) {
            $url_components = wp_parse_url($url);
            parse_str(Arr::get($url_components, 'query', ''), $params);
            if (!empty($params['aid'])) {
                $benchmarkActionId = intval($params['aid']);
                // Hook name typo kept for backward compatibility with Pro.
                do_action('fluencrm_benchmark_link_clicked', $benchmarkActionId, $campaignEmail->subscriber);
            }
            $args['bnu_timer_' . time()] = time();
        }

        return $args;
    }

    /**
     * Whether this is a HEAD request: a link check, not a click.
     *
     * @return bool
     */
    public static function isHeadRequest()
    {
        return strtoupper((string)Arr::get($_SERVER, 'REQUEST_METHOD', '')) === 'HEAD';
    }
}
