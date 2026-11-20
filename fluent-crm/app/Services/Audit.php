<?php

namespace FluentCrm\App\Services;

use FluentCrm\Framework\Support\Arr;

/**
 * Audit log: records important manager actions (who did what, to what, when, from where).
 *
 * Events must be registered on the `fluent_crm/audit_log_events` filter; Audit::log() rejects
 * unknown keys. Writing never throws and is a no-op while the feature is off, so any caller
 * (core, Pro, third parties via `do_action('fluent_crm/audit_log', $key, $args)`) is safe.
 *
 * Design notes: docs/audit-log-plan.md.
 */
class Audit
{
    const SEVERITY_INFO = 1;
    const SEVERITY_IMPORTANT = 2;
    const SEVERITY_CRITICAL = 3;

    /** Max JSON bytes kept in `data`. */
    const DATA_LIMIT = 8192;

    /** Window in which a groupable event bumps the previous row instead of adding one. */
    const GROUP_WINDOW = 600;

    private static $events = null;


    /**
     * Record one audit event.
     *
     * @param string $key  Registered event key, e.g. 'campaign.scheduled'.
     * @param array  $args object_id, object_title, data (array, stored as JSON), user_id (override).
     * @return int|false Row id written or grouped into, false when skipped.
     */
    public static function log($key, $args = [])
    {
        try {
            if (!self::isEnabled()) {
                return false;
            }

            $event = Arr::get(self::events(), $key);
            if (!$event) {
                _doing_it_wrong(__METHOD__, esc_html('Unregistered audit log event: ' . $key), '3.3.0');
                return false;
            }

            $row = self::buildRow($key, $event, is_array($args) ? $args : []);

            /**
             * Filter an audit log row before it is stored. Return false to skip it.
             *
             * @param array|false $row
             * @param array       $event Registered event definition.
             */
            $row = apply_filters('fluent_crm/audit_log_data', $row, $event);
            if (!$row || !is_array($row)) {
                return false;
            }

            global $wpdb;
            $table = $wpdb->prefix . 'fc_audit_logs';

            if (!empty($event['groupable']) && $groupedId = self::groupWithPrevious($row)) {
                return $groupedId;
            }

            if (!$wpdb->insert($table, $row)) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
                error_log('FluentCRM audit log insert failed: ' . $wpdb->last_error);
                return false;
            }

            $row['id'] = (int)$wpdb->insert_id;

            /**
             * Fires after an audit log row is stored. Use it to forward rows elsewhere.
             *
             * @param array $row
             * @param array $event
             */
            do_action('fluent_crm/audit_log_recorded', $row, $event);

            return $row['id'];
        } catch (\Throwable $e) {
            // The action being audited must never fail because of the audit log.
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            error_log('FluentCRM audit log error: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Whether audit logging is on and its table exists.
     *
     * @return bool
     */
    public static function isEnabled()
    {
        return Helper::isExperimentalEnabled('audit_log') && get_option('_fluentcrm_audit_log_db');
    }

    /**
     * All registered events (core, Pro, third parties), resolved once per request.
     *
     * Each event: group, label (may contain one %s for the object title), object_type,
     * severity (1-3 or info|important|critical), groupable (bool, optional).
     *
     * @return array<string, array>
     */
    public static function events()
    {
        if (self::$events !== null) {
            return self::$events;
        }

        $events = apply_filters('fluent_crm/audit_log_events', []);
        $normalized = [];

        foreach ((array)$events as $key => $event) {
            if (!is_string($key) || !is_array($event) || empty($event['label']) || empty($event['object_type'])) {
                continue;
            }

            $event['severity'] = self::normalizeSeverity(Arr::get($event, 'severity', self::SEVERITY_INFO));
            $event['group'] = Arr::get($event, 'group', __('Other', 'fluent-crm'));
            $event['groupable'] = !empty($event['groupable']);
            $normalized[$key] = $event;
        }

        return self::$events = $normalized;
    }

    /**
     * Reset per-request caches. Used by tests and after the event list changes.
     */
    public static function flush()
    {
        self::$events = null;
    }

    /**
     * Readable label for a stored row. Falls back to the humanized key when the
     * plugin that registered the event is no longer active.
     *
     * @param string      $action
     * @param string|null $title
     * @return string
     */
    public static function label($action, $title = null)
    {
        $event = Arr::get(self::events(), $action);
        $title = (string)$title;

        if (!$event) {
            $label = ucfirst(str_replace(['.', '_'], ' ', $action));
            return $title !== '' ? $label . ': ' . $title : $label;
        }

        if (strpos($event['label'], '%s') !== false) {
            // No title (filter dropdowns, deleted objects without a snapshot): drop the placeholder.
            return $title !== '' ? sprintf($event['label'], $title) : trim(preg_replace('/\s+/', ' ', str_replace('%s', '', $event['label'])));
        }

        return $event['label'];
    }

    /**
     * Admin link for a row's object, or null when there is none.
     *
     * @param string   $objectType
     * @param int|null $objectId
     * @return string|null
     */
    public static function objectUrl($objectType, $objectId)
    {
        $paths = [
            'campaign'           => 'email/campaigns/%d/view',
            'funnel'             => 'funnels/funnel/%d/edit',
            'contact'            => 'subscribers/%d',
            'template'           => 'email/templates/%d',
            'list'               => 'lists/%d',
            'tag'                => 'tags/%d',
            'recurring_campaign' => 'email/recurring-campaigns/%d/emails',
            'sequence'           => 'email/sequences/%d',
        ];

        $url = null;
        if ($objectId && isset($paths[$objectType])) {
            $url = fluentcrm_menu_url_base(sprintf($paths[$objectType], $objectId));
        }

        /**
         * Admin link for an audit log object. Third-party object types return their own URL.
         *
         * @param string|null $url
         * @param string      $objectType
         * @param int|null    $objectId
         */
        return apply_filters('fluent_crm/audit_log_object_url', $url, $objectType, $objectId);
    }

    /**
     * Shape a stored row for the API and export: adds label, group, URL and local time.
     *
     * @param \FluentCrm\App\Models\AuditLog $log Its casts already type the ints and decode data.
     * @return array
     */
    public static function format($log)
    {
        $row = $log->toArray();
        $event = Arr::get(self::events(), $row['action'], []);

        $row['data'] = $row['data'] ?: (object)[];
        $row['label'] = self::label($row['action'], $row['object_title']);
        $row['group'] = Arr::get($event, 'group', __('Other', 'fluent-crm'));
        $row['object_url'] = self::objectUrl($row['object_type'], $row['object_id']);
        $row['created_at_gmt'] = $row['created_at'];
        $row['created_at'] = get_date_from_gmt($row['created_at']);

        return $row;
    }

    /**
     * Delete rows past the retention setting in small batches, so the table stays writable.
     * Runs hourly; retention 0 means never delete.
     *
     * @return int Rows deleted.
     */
    public static function prune()
    {
        $days = self::retentionDays();
        if (!$days) {
            return 0;
        }

        return self::deleteBefore(gmdate('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS), 20);
    }

    /**
     * Delete rows created before a GMT datetime, 2000 at a time, within a time budget.
     *
     * @param string $beforeGmt
     * @param int    $timeBudget Seconds.
     * @return int Rows deleted.
     */
    public static function deleteBefore($beforeGmt, $timeBudget = 20)
    {
        global $wpdb;
        $table = $wpdb->prefix . 'fc_audit_logs';
        $start = microtime(true);
        $deleted = 0;

        do {
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $count = (int)$wpdb->query($wpdb->prepare("DELETE FROM {$table} WHERE created_at < %s ORDER BY created_at ASC LIMIT 2000", $beforeGmt));
            $deleted += $count;
        } while ($count === 2000 && (microtime(true) - $start) < $timeBudget);

        return $deleted;
    }

    /**
     * Retention in days: 0 = never delete, otherwise at least 15.
     *
     * @return int
     */
    public static function retentionDays()
    {
        return self::normalizeRetention(Arr::get(Helper::getExperimentalSettings(), 'audit_log_retention_days', 365));
    }

    /**
     * @param mixed $days
     * @return int 0 or a value of at least 30.
     */
    public static function normalizeRetention($days)
    {
        $days = absint($days);
        return $days === 0 ? 0 : min(3650, max(15, $days));
    }

    /**
     * Where the current request came from.
     *
     * @return string admin|mcp|rest_api|cli|cron|system
     */
    public static function source()
    {
        if (defined('WP_CLI') && WP_CLI) {
            return 'cli';
        }

        if (wp_doing_cron() || did_action('action_scheduler_before_execute') > did_action('action_scheduler_after_execute')) {
            return 'cron';
        }

        if (defined('REST_REQUEST') && REST_REQUEST) {
            $uri = isset($_SERVER['REQUEST_URI']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])) : '';
            $restRoute = isset($_GET['rest_route']) ? sanitize_text_field(wp_unslash($_GET['rest_route'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            $mcpPath = '/' . apply_filters('fluent_crm/mcp_server_namespace', 'fluent-crm') . '/' . apply_filters('fluent_crm/mcp_server_route', 'mcp');

            if (strpos($uri . $restRoute, $mcpPath) !== false) {
                return 'mcp';
            }

            if (did_action('application_password_did_authenticate')) {
                return 'rest_api';
            }
        }

        return get_current_user_id() ? 'admin' : 'system';
    }

    private static function buildRow($key, $event, $args)
    {
        $user = wp_get_current_user();
        $userId = isset($args['user_id']) ? (int)$args['user_id'] : (int)$user->ID;

        if (isset($args['user_id']) && $userId !== (int)$user->ID) {
            $user = get_user_by('ID', $userId);
        }

        $title = Arr::get($args, 'object_title');
        $title = $title === null || $title === '' ? null : mb_substr(wp_strip_all_tags((string)$title), 0, 191);

        $data = Arr::get($args, 'data');
        $data = is_array($data) && $data ? self::encodeData(self::redact($data)) : null;

        $ip = null;
        if (Arr::get(Helper::getExperimentalSettings(), 'audit_log_store_ip') === 'yes' && !empty($_SERVER['REMOTE_ADDR'])) {
            $ip = filter_var(wp_unslash($_SERVER['REMOTE_ADDR']), FILTER_VALIDATE_IP) ?: null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
            $ip = apply_filters('fluent_crm/audit_log_client_ip', $ip);
        }

        $objectId = Arr::get($args, 'object_id');

        return [
            'action'       => $key,
            'severity'     => (int)$event['severity'],
            'object_type'  => mb_substr((string)Arr::get($args, 'object_type', $event['object_type']), 0, 191),
            'object_id'    => $objectId ? absint($objectId) : null,
            'object_title' => $title,
            'user_id'      => $userId,
            'user_name'    => $userId && $user ? mb_substr($user->display_name, 0, 191) : 'System',
            'source'       => self::source(),
            'ip'           => $ip,
            'data'         => $data,
            'created_at'   => gmdate('Y-m-d H:i:s'),
        ];
    }

    /**
     * Fold a groupable event into the latest matching row (same action, object and user,
     * under GROUP_WINDOW old): bumps `data.edits` and adds up `data.count`. Lets autosaves
     * and batched bulk actions read as one entry. The only UPDATE the audit log ever runs.
     *
     * @return int|false Grouped row id.
     */
    private static function groupWithPrevious($row)
    {
        global $wpdb;
        $table = $wpdb->prefix . 'fc_audit_logs';

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        if ($row['object_id']) {
            $previous = $wpdb->get_row($wpdb->prepare("SELECT id, action, user_id, object_title, data, created_at FROM {$table} WHERE object_type = %s AND object_id = %d ORDER BY id DESC LIMIT 1", $row['object_type'], $row['object_id']));
        } else {
            $previous = $wpdb->get_row($wpdb->prepare("SELECT id, action, user_id, object_title, data, created_at FROM {$table} WHERE action = %s ORDER BY id DESC LIMIT 1", $row['action']));
        }
        // phpcs:enable

        if (!$previous || $previous->action !== $row['action'] || (int)$previous->user_id !== $row['user_id']
            || (string)$previous->object_title !== (string)$row['object_title']
            || strtotime($previous->created_at . ' UTC') < time() - self::GROUP_WINDOW) {
            return false;
        }

        $data = json_decode((string)$previous->data, true) ?: [];
        $new = $row['data'] ? (json_decode($row['data'], true) ?: []) : [];

        // Numeric tallies add up across grouped batches (count, created, updated, ...).
        foreach (['count', 'created', 'updated'] as $tally) {
            if (isset($new[$tally]) || isset($data[$tally])) {
                $data[$tally] = (int)Arr::get($data, $tally, 0) + (int)Arr::get($new, $tally, 0);
            }
        }
        $data['edits'] = (int)Arr::get($data, 'edits', 1) + 1;
        $data['last_at'] = get_date_from_gmt($row['created_at']); // event-data dates are site-local

        // Only replace the snapshot we read. On contention or deletion, log a separate row.
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET data = %s WHERE id = %d AND BINARY COALESCE(data, '') = %s",
            self::encodeData($data),
            $previous->id,
            (string)$previous->data
        ));

        return $updated === 1 ? (int)$previous->id : false;
    }

    /**
     * Replace values of sensitive keys with ***, recursively.
     */
    private static function redact(array $data)
    {
        $pattern = apply_filters('fluent_crm/audit_log_redact_keys', '/(pass|secret|token|api[_-]?key|auth|license|private)/i');

        foreach ($data as $key => $value) {
            if (is_string($key) && preg_match($pattern, $key)) {
                $data[$key] = '***';
            } elseif (is_array($value)) {
                $data[$key] = self::redact($value);
            }
        }

        return $data;
    }

    /**
     * JSON-encode, shrinking lists and long strings until it fits DATA_LIMIT.
     */
    private static function encodeData(array $data)
    {
        $json = wp_json_encode($data);
        if ($json !== false && strlen($json) <= self::DATA_LIMIT) {
            return $json;
        }

        $shrink = function ($value) use (&$shrink) {
            if (is_array($value)) {
                $isList = array_keys($value) === range(0, count($value) - 1);
                if ($isList && count($value) > 10) {
                    $extra = count($value) - 10;
                    $value = array_slice($value, 0, 10);
                    $value[] = '+' . $extra . ' more';
                }
                return array_map($shrink, $value);
            }
            return is_string($value) && mb_strlen($value) > 500 ? mb_substr($value, 0, 500) . '…' : $value;
        };

        $json = wp_json_encode($shrink($data));
        if ($json !== false && strlen($json) <= self::DATA_LIMIT) {
            return $json;
        }

        return wp_json_encode(['truncated' => true, 'keys' => array_slice(array_keys($data), 0, 50)]);
    }

    private static function normalizeSeverity($severity)
    {
        $map = ['info' => self::SEVERITY_INFO, 'important' => self::SEVERITY_IMPORTANT, 'critical' => self::SEVERITY_CRITICAL];

        if (is_string($severity) && isset($map[$severity])) {
            return $map[$severity];
        }

        return min(3, max(1, (int)$severity));
    }
}
