<?php

namespace FluentCrm\App\Services;

use FluentCrm\App\Hooks\Handlers\RedirectionHandler;
use FluentCrm\App\Models\CampaignEmail;
use FluentCrm\App\Models\CampaignUrlMetric;
use FluentCrm\App\Models\UrlStores;
use FluentCrm\Framework\Support\Arr;

/**
 * Keeps email security scanners from running Smart Link and funnel "Link Click" goal actions.
 *
 * Scanners (Microsoft Defender Safe Links, Mimecast, Proofpoint and others) send a GET to every link
 * in an email soon after delivery, with an ordinary browser User-Agent. These links used to apply
 * their actions on that GET, so a scanner tagged contacts and moved them through automations.
 *
 * decide() picks one answer for the GET of an email action link, in this order:
 * 1. HEAD request: empty 200, nothing runs.
 * 2. Strong scanner signal (scanner User-Agent, scanner network IP, burst of clicks on this email):
 *    the hand-off page without the automatic submit. A person can still press Continue; scanners
 *    do not press buttons.
 * 3. Known visitor (the request carries a cookie only a past visit by a person leaves: FluentCRM's
 *    fc_hash_secure, a WordPress login, a comment or a cart, see isKnownVisitor()): direct, the
 *    actions run on the GET as before.
 * 4. Weak User-Agent signal (version strings real browsers do not send): the page without submit.
 * 5. Anyone else: the page submits itself at once, and the POST runs the actions.
 *
 * Step 2 comes before step 3 on purpose: every tracked click sets fc_hash_secure, including a
 * scanner's GET of an ordinary link in the same email, so a scanner can carry a valid cookie by the
 * time it reaches the Smart Link.
 *
 * The POST must carry the nonce that the GET set in this link's cookie. The nonce is signed and
 * time-stamped, so its 2-minute life is checked on the server; it is not single-use, so a client
 * can repeat its own POST within that time, which only repeats its own click. The email token
 * (mid + fch) still decides whose actions run. The page script does not submit when
 * navigator.webdriver is true or on a back/forward navigation.
 * fluent_crm/action_link_filtered and fluent_crm/action_link_confirmed report each decision.
 */
class ActionLinkGuard
{
    const COOKIE = 'fc_action_link';

    const ROUTE = 'action_link';

    /**
     * Whether this request arrived with a fc_hash_secure cookie, read before trackUrlClick() sets
     * one. Logged so a site can see whether scanners carry cookies from link to link.
     *
     * @var bool|null
     */
    protected static $arrivedWithCookie = null;

    /** Seconds a hand-off nonce stays valid: long enough to press Continue. */
    const NONCE_TTL = 120;

    /** Two hits on different links of one email within this many seconds count as a burst. */
    const BURST_SECONDS = 15;

    /**
     * Whether a stored URL runs actions when clicked (Smart Link or Link Click goal).
     *
     * @param string $url
     * @return bool
     */
    public static function isActionUrl($url)
    {
        $url = (string)$url;
        return strpos($url, 'route=smart_url') !== false || strpos($url, 'route=bnu') !== false;
    }

    /**
     * Whether the guard is on. A site can return false to restore the old apply-on-GET behavior.
     *
     * @return bool
     */
    public static function isEnabled()
    {
        return (bool)apply_filters('fluent_crm/guard_action_links', true);
    }

    /**
     * Whether the request carries a cookie that only a past visit by a person leaves. No queries,
     * and no match against the email's recipient: the actions always go to the recipient, and
     * this only decides whether the JavaScript step can be skipped. A forged or borrowed cookie
     * skips nothing the strong scanner checks in decide() have not already looked at.
     *
     * Must run before trackUrlClick() sets fc_hash_secure for this click. Cookies a plain page
     * view sets are left out, because a scanner collects them on the links it opened before:
     * FluentCart's fct_cart_hash is set on every front-end request, so it is not in this list.
     *
     * @return bool
     */
    public static function isKnownVisitor()
    {
        return self::visitorProof() !== '';
    }

    /**
     * Which kind of proof of a past visit by a person the request carries, read the same way as
     * isKnownVisitor().
     *
     * fc_hash_secure alone is the weaker proof: every tracked click sets it, so a scanner that keeps
     * a cookie jar can hold one from an ordinary link it fetched earlier. decide() still runs the
     * weak User-Agent check for it. A login, comment or cart cookie needs a person's action.
     *
     * @return string "person" (login, comment or cart cookie), "email_cookie" (fc_hash_secure only)
     *                or "" (none)
     */
    public static function visitorProof()
    {
        self::$arrivedWithCookie = !empty($_COOKIE['fc_hash_secure']);

        $prefixes = apply_filters('fluent_crm/action_link_visitor_cookies', [
            'fc_hash_secure',            // clicked a FluentCRM email link before
            'wordpress_logged_in_',      // logged in, even if that session has since expired
            'wp-settings-',              // set at login, kept for a year after logout
            'comment_author_',           // left a comment
            'woocommerce_items_in_cart', // WooCommerce cart with items
            'wp_woocommerce_session_',   // WooCommerce session (add to cart, checkout)
            'edd_items_in_cart',         // Easy Digital Downloads cart with items
        ]);

        $proof = '';
        foreach (array_keys($_COOKIE) as $name) {
            foreach ((array)$prefixes as $prefix) {
                if ($prefix && strpos((string)$name, (string)$prefix) === 0) {
                    if ($prefix !== 'fc_hash_secure') {
                        return 'person';
                    }
                    $proof = 'email_cookie';
                }
            }
        }

        return $proof;
    }

    /**
     * Picks the answer for the GET of an email action link. See the class comment for the order.
     * Cheapest checks first; the one database query (burst) runs only when nothing before it
     * has decided.
     *
     * @param CampaignEmail $campaignEmail
     * @param object $urlData fc_url_stores row
     * @param string|bool $knownVisitor visitorProof(), read before this click set any cookie;
     *                                  true stands for "person", false for none
     * @return string known_visitor (run the actions now), "auto", or the reason
     *                for the page without submit (head_request, empty_user_agent, scanner_user_agent,
     *                scanner_ip, burst, suspicious_user_agent)
     */
    public static function decide($campaignEmail, $urlData, $knownVisitor)
    {
        $proof = $knownVisitor === true ? 'person' : (string)$knownVisitor;
        $reason = self::scannerReason();

        if (!$reason && self::isScannerClientIp()) {
            $reason = 'scanner_ip';
        }

        if (!$reason && self::isBurst($campaignEmail, $urlData)) {
            $reason = 'burst';
        }

        // fc_hash_secure alone can come from a scanner's cookie jar: it gets the weak check first.
        if (!$reason && $proof === 'email_cookie' && self::isSuspiciousAgent()) {
            $reason = 'suspicious_user_agent';
        }

        if (!$reason && $proof !== '') {
            return 'known_visitor';
        }

        if (!$reason && self::isSuspiciousAgent()) {
            $reason = 'suspicious_user_agent';
        }

        return $reason ?: 'auto';
    }

    /**
     * The strong request-shape reason this request looks like a scanner, or an empty string.
     *
     * @return string head_request | empty_user_agent | scanner_user_agent | ''
     */
    public static function scannerReason()
    {
        $method = strtoupper((string)Arr::get($_SERVER, 'REQUEST_METHOD', 'GET'));
        if ($method === 'HEAD') {
            return 'head_request';
        }

        $agent = self::userAgent();
        if ($agent === '' || $agent === '-') {
            return 'empty_user_agent';
        }

        // Explicit names only. A generic "bot" match would also hit real phones (the Cubot brand).
        $patterns = apply_filters('fluent_crm/action_link_scanner_agents', [
            'mimecast',
            'barracuda',
            'proofpoint',
            'urldefense',
            'safelinks',
            'bingpreview',
            'headlesschrome',
            'phantomjs',
            'python-requests',
            'python-urllib',
            'go-http-client',
            'curl/',
            'wget/',
            'libwww-perl',
            'okhttp',
            'java/',
            'apache-httpclient',
            'ruby',
            'xtpt/',
        ]);

        foreach ((array)$patterns as $pattern) {
            if ($pattern && stripos($agent, (string)$pattern) !== false) {
                return 'scanner_user_agent';
            }
        }

        return '';
    }

    /**
     * Version strings that real browsers do not send, but Microsoft's scanner does. Weak on its
     * own (about 4% of real clicks in the wpmanageninja.com logs), so a known visitor skips it.
     *
     * @return bool
     */
    public static function isSuspiciousAgent()
    {
        $agent = self::userAgent();

        // Chrome and Edge freeze the macOS version at 10_15_7. Safari (AppleWebKit/605) is not matched.
        if (preg_match('~Intel Mac OS X 1[1-9]_\d+(_\d+)?\) AppleWebKit/537~', $agent)) {
            return true;
        }

        // Desktop Chrome sends Chrome/NNN.0.0.0. Android WebView ("wv") still sends the full build.
        if (preg_match('~Chrome/\d+\.0\.(?!0\.0)\d+\.\d+~', $agent) && stripos($agent, 'Android') === false) {
            return true;
        }

        // Chrome 109 was the last release for Windows 7.
        if (strpos($agent, 'Windows NT 6.1') !== false && preg_match('~Chrome/(\d+)~', $agent, $m) && (int)$m[1] >= 110) {
            return true;
        }

        return false;
    }

    /**
     * Whether this request comes from a scanner network. When the connecting IP is on the list but
     * the request carries a forwarding header, the connecting IP is a proxy in front of the site
     * (Azure Front Door, Application Gateway), not the client: the forwarded client IP is checked
     * instead, so a site behind such a proxy does not flag every click.
     *
     * @return bool
     */
    public static function isScannerClientIp()
    {
        if (!self::isScannerIp(FluentCrm('request')->getIp())) {
            return false;
        }

        foreach (['HTTP_X_AZURE_CLIENTIP', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP'] as $header) {
            if (empty($_SERVER[$header])) {
                continue;
            }
            // X-Forwarded-For lists the client first.
            $client = trim(explode(',', (string)wp_unslash($_SERVER[$header]))[0]);
            if (filter_var($client, FILTER_VALIDATE_IP)) {
                return self::isScannerIp($client);
            }
        }

        return true;
    }

    /**
     * Whether the IP belongs to an email link scanner network. Core ships no list: FluentCampaign
     * Pro, which owns Smart Links and Link Click goals, answers the filter from its generated
     * ScannerIpRanges. A false match only costs that visitor one Continue press.
     *
     * @param string $ip
     * @return bool
     */
    public static function isScannerIp($ip)
    {
        $ip = (string)$ip;
        // Dual-stack servers report IPv4 clients as ::ffff:a.b.c.d; the ranges list them as IPv4.
        if (stripos($ip, '::ffff:') === 0 && filter_var(substr($ip, 7), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $ip = substr($ip, 7);
        }
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return false;
        }

        /**
         * Whether an IP belongs to an email link scanner network.
         *
         * @param bool   $isScanner default false
         * @param string $ip        the client IP
         */
        return (bool)apply_filters('fluent_crm/action_link_is_scanner_ip', false, $ip);
    }

    /**
     * Whether another link of this email got a click in the last BURST_SECONDS. Scanners fetch all
     * links of an email within seconds; people rarely do. trackUrlClick() has already written this
     * click's own row, so that URL is excluded. Anonymous clicks write no rows and are not covered.
     *
     * @param CampaignEmail $campaignEmail
     * @param object $urlData
     * @return bool
     */
    public static function isBurst($campaignEmail, $urlData)
    {
        if (!$campaignEmail->campaign_id || !$campaignEmail->subscriber_id) {
            return false;
        }

        // updated_at is written in site time (freshTimestamp), so compare with site time.
        // current_time('timestamp') is site time as a number; strtotime() of a site-time string
        // would depend on PHP's default timezone, which plugins can change.
        $since = gmdate('Y-m-d H:i:s', current_time('timestamp') - self::BURST_SECONDS);

        return CampaignUrlMetric::where('subscriber_id', $campaignEmail->subscriber_id)
            ->where('campaign_id', $campaignEmail->campaign_id)
            ->where('type', 'click')
            ->where('url_id', '!=', $urlData->id)
            ->where('updated_at', '>=', $since)
            ->exists();
    }

    /**
     * Answers the GET of an action link (or a failed POST) and exits. A HEAD request gets an empty
     * response. Any other request gets the hand-off page and a fresh nonce cookie for this link.
     *
     * @param array $fields ns (URL slug), mid, fch, signed_hash, ano, retry: posted back to confirm().
     * @param CampaignEmail|null $campaignEmail
     * @param object $urlData fc_url_stores row
     * @param string $decision decide(): "auto", or the reason for the page without submit
     * @return void
     */
    public static function renderHandOff($fields, $campaignEmail, $urlData, $decision = 'auto')
    {
        // The page carries a per-visitor nonce: page caches must never store it.
        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }
        do_action('litespeed_control_set_nocache', 'nocache due to fluentcrm action link');
        nocache_headers();

        if ($decision !== 'auto') {
            self::report('fluent_crm/action_link_filtered', $decision, $campaignEmail, $urlData);
        }

        header('X-Robots-Tag: noindex, nofollow', true);
        header('Referrer-Policy: no-referrer', true);

        if ($decision === 'head_request') {
            status_header(200);
            exit;
        }

        $slug = (string)Arr::get($fields, 'ns', '');
        $mailId = (int)Arr::get($fields, 'mid', 0);
        $nonce = self::issueNonce($slug, $mailId);
        self::setCookie(self::cookieName($slug, $mailId), $nonce, time() + self::NONCE_TTL);

        $fields = array_filter(array_merge($fields, ['nonce' => $nonce]), function ($value) {
            return $value !== null && $value !== '';
        });

        status_header(200);
        header('Content-Type: text/html; charset=utf-8', true);

        fluentCrm('view')->render('external.action_link', [
            'action'      => self::actionUrl(),
            'fields'      => $fields,
            'auto_submit' => $decision === 'auto',
            'storage_key' => 'fc_al_' . md5($slug . '|' . $mailId),
        ]);
        exit;
    }

    /**
     * Where the hand-off form posts: a relative URL, so the POST stays on the host and path the
     * email link was opened on. home_url() can be another host than site_url(), which builds the
     * email links, and the host-only nonce cookie would not reach it.
     *
     * @return string
     */
    public static function actionUrl()
    {
        return '?' . http_build_query([
            FLUENTCRM_EXTERNAL_URL_PARAM => 1,
            'route'                      => self::ROUTE,
        ]);
    }

    /**
     * Cookie name for one link of one email. Each link gets its own, so links opened in several
     * tabs do not overwrite each other's nonce.
     *
     * @param string $slug fc_url_stores short
     * @param int $mailId fc_campaign_emails id
     * @return string
     */
    public static function cookieName($slug, $mailId)
    {
        return self::COOKIE . '_' . substr(md5((string)$slug . '|' . (int)$mailId), 0, 12);
    }

    /**
     * A nonce bound to this link and email, signed with the site's salt and stamped with the time,
     * so confirm() can check its age on the server without storing anything.
     *
     * @param string $slug
     * @param int $mailId
     * @param int|null $time issue time, for tests
     * @return string time.random.signature
     */
    public static function issueNonce($slug, $mailId, $time = null)
    {
        $time = $time === null ? time() : (int)$time;
        $random = wp_generate_password(16, false);

        return $time . '.' . $random . '.' . self::signNonce($time, $random, $slug, $mailId);
    }

    /**
     * Whether a nonce was issued by this site for this link and email in the last NONCE_TTL seconds.
     *
     * @param string $nonce
     * @param string $slug
     * @param int $mailId
     * @return bool
     */
    public static function verifyNonce($nonce, $slug, $mailId)
    {
        $parts = explode('.', (string)$nonce);
        if (count($parts) !== 3 || !ctype_digit($parts[0]) || $parts[1] === '') {
            return false;
        }

        [$time, $random, $signature] = $parts;
        $age = time() - (int)$time;
        if ($age < -60 || $age > self::NONCE_TTL) {
            return false;
        }

        return hash_equals(self::signNonce((int)$time, $random, $slug, $mailId), $signature);
    }

    private static function signNonce($time, $random, $slug, $mailId)
    {
        return hash_hmac('sha256', $time . '|' . $random . '|' . (string)$slug . '|' . (int)$mailId, wp_salt('nonce'));
    }

    /**
     * Handles the POST from the hand-off page: checks the nonce, applies the link's actions for the
     * email's recipient, then redirects with 303 so the browser GETs the target.
     *
     * A failed nonce check shows the Continue page again with a new nonce. It never falls back to
     * the stored link, because that path acts on whichever contact's cookie is current and drops
     * the auto-login signature. A press on that retry page needs only a valid signed nonce, not
     * the cookie, so browsers that block cookies still get their actions.
     *
     * @return void
     */
    public static function confirm()
    {
        nocache_headers();

        $method = strtoupper((string)Arr::get($_SERVER, 'REQUEST_METHOD', 'GET'));
        if ($method !== 'POST') {
            wp_safe_redirect(home_url('/'), 303);
            exit;
        }

        $slug = sanitize_text_field((string)Arr::get($_POST, 'ns', ''));
        $mailId = intval(Arr::get($_POST, 'mid'));
        // Same cache key as RedirectionHandler::redirect(), so a persistent object cache serves
        // the row the GET just loaded.
        $urlData = $slug ? fluentCrmGetFromCache('url_' . $slug, function () use ($slug) {
            return UrlStores::getRowByShort($slug);
        }) : null;

        if (!$urlData || !self::isActionUrl($urlData->url)) {
            wp_safe_redirect(home_url('/'), 303);
            exit;
        }

        // Pro's handlers redirect with 307, which makes the browser repeat the POST at the target.
        // After a POST the only right answer is 303 See Other.
        add_filter('wp_redirect_status', function () {
            return 303;
        }, PHP_INT_MAX - 1);

        $cookieName = self::cookieName($slug, $mailId);
        $cookieNonce = (string)Arr::get($_COOKIE, $cookieName, '');
        $postedNonce = sanitize_text_field((string)Arr::get($_POST, 'nonce', ''));

        $fields = [
            'ns'          => $slug,
            'mid'         => $mailId,
            'fch'         => sanitize_text_field((string)Arr::get($_POST, 'fch', '')),
            'signed_hash' => sanitize_text_field((string)Arr::get($_POST, 'signed_hash', '')),
            'ano'         => !empty($_POST['ano']) ? 1 : '',
        ];

        $isRetry = !empty($_POST['retry']);
        $cookieMatches = $cookieNonce !== '' && $postedNonce !== '' && hash_equals($cookieNonce, $postedNonce);

        // The automatic POST must bring the cookie. The retry page needs a press of Continue, which
        // scanners do not do, so there a valid signed nonce is enough: browsers that block cookies
        // still get their actions.
        if (!self::verifyNonce($postedNonce, $slug, $mailId) || (!$cookieMatches && !$isRetry)) {
            self::renderHandOff(array_merge($fields, ['retry' => 1]), null, $urlData, $isRetry ? 'nonce_mismatch_retry' : 'nonce_mismatch');
        }

        self::setCookie($cookieName, '', time() - HOUR_IN_SECONDS);

        $urlData->url_token = $fields['fch'];

        $redirectUrl = (new RedirectionHandler())->confirmActionLink(
            $mailId,
            $urlData,
            $fields['signed_hash'],
            (bool)$fields['ano']
        );

        $redirectUrl = trim(htmlspecialchars_decode((string)$redirectUrl));
        wp_redirect($redirectUrl ?: home_url('/'));
        exit;
    }

    /**
     * Fires a guard decision for measuring. With the fluent_crm/action_link_guard_log filter on,
     * it also writes one line to the PHP error log.
     *
     * @param string $hook fluent_crm/action_link_filtered or fluent_crm/action_link_confirmed
     * @param string $reason filter reason, or "confirmed"
     * @param CampaignEmail|null $campaignEmail
     * @param object $urlData
     * @return void
     */
    public static function report($hook, $reason, $campaignEmail, $urlData)
    {
        $secondsSinceSend = null;
        if ($campaignEmail && $campaignEmail->scheduled_at) {
            // scheduled_at is stored in site time, so compare it with site time.
            $secondsSinceSend = strtotime(current_time('mysql')) - strtotime($campaignEmail->scheduled_at);
        }

        $context = [
            'reason'             => $reason,
            'campaign_email_id'  => $campaignEmail ? (int)$campaignEmail->id : null,
            'url_id'             => $urlData ? (int)$urlData->id : null,
            'seconds_since_send' => $secondsSinceSend,
            'method'             => strtoupper((string)Arr::get($_SERVER, 'REQUEST_METHOD', '')),
            'ip'                 => FluentCrm('request')->getIp(fluentCrmWillAnonymizeIp()),
            'arrived_with_cookie' => self::$arrivedWithCookie,
            'user_agent'         => isset($_SERVER['HTTP_USER_AGENT']) ? substr(sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT'])), 0, 255) : '',
        ];

        do_action($hook, $context, $campaignEmail, $urlData);

        if (apply_filters('fluent_crm/action_link_guard_log', false)) {
            error_log('[FluentCRM action link] ' . $hook . ' ' . wp_json_encode($context)); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
        }
    }

    private static function userAgent()
    {
        return isset($_SERVER['HTTP_USER_AGENT']) ? trim((string)wp_unslash($_SERVER['HTTP_USER_AGENT'])) : '';
    }

    private static function setCookie($name, $value, $expires)
    {
        if (headers_sent()) {
            return;
        }

        setcookie($name, $value, self::cookieOptions($expires));
    }

    /**
     * Options for the per-link nonce cookie.
     *
     * @param int $expires
     * @return array
     */
    public static function cookieOptions($expires)
    {
        return [
            'expires'  => $expires,
            // '/', not COOKIEPATH: the POST goes to the email link's path (site_url), which
            // need not sit under the home path. The cookie is per link and lives 2 minutes.
            'path'     => '/',
            'domain'   => COOKIE_DOMAIN ?: '',
            'secure'   => is_ssl(),
            'httponly' => true,
            'samesite' => 'Lax',
        ];
    }
}
