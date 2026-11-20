<?php

namespace FluentCrm\App\Http\Controllers;

use FluentCrm\App\Models\AuditLog;
use FluentCrm\App\Services\Audit;
use FluentCrm\Framework\Http\Request\Request;
use FluentCrm\Framework\Support\Arr;

/**
 * Audit log REST endpoints: list, filter options, CSV export and admin-only purge.
 *
 * List and export share buildQuery() so the CSV always matches the screen. Paging is keyset
 * (`cursor` = last id seen) with no COUNT, so it stays fast on very large tables.
 */
class AuditLogController extends Controller
{
    const SOURCES = ['admin', 'mcp', 'rest_api', 'cli', 'cron', 'system'];

    /**
     * Whether fc_audit_logs exists. It is created only when a site first turns the audit log on,
     * so these endpoints must not query it before then. Old entries stay readable after the log
     * is turned off again.
     */
    private static function hasTable()
    {
        return (bool)get_option('_fluentcrm_audit_log_db');
    }

    public function index(Request $request)
    {
        if (!self::hasTable()) {
            return [
                'logs'        => [],
                'has_more'    => false,
                'next_cursor' => null,
                'enabled'     => false,
                'timezone'    => $this->timezoneLabel(),
            ];
        }

        $perPage = max(10, min(100, (int)$request->get('per_page', 50)));

        $rows = $this->buildQuery($request)
            ->limit($perPage + 1)
            ->get();

        $hasMore = count($rows) > $perPage;
        $rows = $hasMore ? $rows->slice(0, $perPage) : $rows;

        $logs = [];
        foreach ($rows as $row) {
            $logs[] = Audit::format($row);
        }

        return [
            'logs'        => $logs,
            'has_more'    => $hasMore,
            'next_cursor' => $hasMore && $logs ? end($logs)['id'] : null,
            'enabled'     => Audit::isEnabled(),
            'timezone'    => $this->timezoneLabel(),
        ];
    }

    /**
     * Options for the filter bar: grouped events, sources, and the people seen in the log.
     */
    public function filters(Request $request)
    {
        $groups = [];
        foreach (Audit::events() as $key => $event) {
            $groups[$event['group']][] = [
                'value'    => $key,
                'label'    => Audit::label($key, ''),
                'severity' => $event['severity'],
            ];
        }

        $options = [];
        foreach ($groups as $group => $events) {
            $options[] = ['label' => $group, 'options' => $events];
        }

        $users = self::hasTable() ? get_transient('fc_audit_log_users') : [];
        if (!is_array($users)) {
            global $wpdb;
            $table = $wpdb->prefix . 'fc_audit_logs';
            // Latest row per person, answered from the (user_id, id) index alone so a large log is
            // never scanned; then that row's name snapshot (the newest display name) for each.
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
            $latestIds = array_map('intval', $wpdb->get_col("SELECT MAX(id) FROM {$table} GROUP BY user_id LIMIT 500"));
            $users = $latestIds
                ? $wpdb->get_results("SELECT user_id, user_name FROM {$table} WHERE id IN (" . implode(',', $latestIds) . ") ORDER BY user_name ASC", ARRAY_A)
                : [];
            // phpcs:enable
            set_transient('fc_audit_log_users', $users, HOUR_IN_SECONDS);
        }

        return [
            'events'  => $options,
            'users'   => array_map(function ($user) {
                return ['id' => (int)$user['user_id'], 'name' => $user['user_name'] ?: __('System', 'fluent-crm')];
            }, $users),
            'sources' => self::SOURCES,
        ];
    }

    /**
     * Stream the filtered rows as CSV, 1000 rows per chunk, then log the export.
     * POST-only so the REST nonce never appears in a URL or browser history.
     */
    public function export(Request $request)
    {
        if (!self::hasTable()) {
            return $this->sendError(['message' => __('The audit log has not been turned on yet.', 'fluent-crm')], 422);
        }

        $query = $this->buildQuery($request, false);
        $exported = 0;
        $lastId = PHP_INT_MAX;

        if (function_exists('set_time_limit')) {
            @set_time_limit(0); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
        }

        while (ob_get_level()) {
            if (!@ob_end_clean()) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                break;
            }
        }

        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="fluentcrm-audit-log-' . gmdate('Y-m-d') . '.csv"');
        header('X-Content-Type-Options: nosniff');

        $output = fopen('php://output', 'w');
        fwrite($output, "\xEF\xBB\xBF");
        fputcsv($output, [
            'Time', 'Time (GMT)', 'Manager', 'User ID', 'Event', 'Description', 'Severity',
            'Object type', 'Object ID', 'Object title', 'Object URL', 'Source', 'IP', 'Data'
        ], ',', '"', '\\');

        $severities = [1 => 'info', 2 => 'important', 3 => 'critical'];

        do {
            $rows = (clone $query)->where('id', '<', $lastId)->limit(1000)->get();
            $count = count($rows);

            foreach ($rows as $row) {
                $lastId = (int)$row->id;
                $row = Audit::format($row);
                fputcsv($output, array_map([$this, 'csvCell'], [
                    $row['created_at'],
                    $row['created_at_gmt'],
                    $row['user_name'],
                    $row['user_id'],
                    $row['action'],
                    $row['label'],
                    Arr::get($severities, $row['severity'], $row['severity']),
                    $row['object_type'],
                    $row['object_id'],
                    $row['object_title'],
                    $row['object_url'],
                    $row['source'],
                    $row['ip'],
                    wp_json_encode($row['data']),
                ]), ',', '"', '\\');
                $exported++;
            }

            fflush($output);
            flush();
        } while ($count === 1000 && !connection_aborted());

        fclose($output);

        Audit::log('audit_log.exported', ['data' => [
            'rows'    => $exported,
            'filters' => $this->readableFilters($this->filterInput($request)),
        ]]);

        exit;
    }

    /**
     * Delete rows older than a date. Needs manage_options (SettingsPolicy::purgeAuditLogs),
     * so managers being audited cannot clear their own trail. The purge itself is logged.
     */
    public function purgeAuditLogs(Request $request)
    {
        if (!self::hasTable()) {
            return $this->sendError(['message' => __('The audit log has not been turned on yet.', 'fluent-crm')], 422);
        }

        $before = sanitize_text_field($request->get('before', ''));

        if (!$this->isDate($before)) {
            return $this->sendError([
                'message' => __('Please select a valid date.', 'fluent-crm')
            ], 422);
        }

        // "Before" is inclusive of the chosen site-local day.
        $beforeGmt = get_gmt_from_date($before . ' 23:59:59');
        $deleted = Audit::deleteBefore($beforeGmt, 25);

        Audit::log('audit_log.purged', ['data' => ['before' => $before, 'rows' => $deleted]]);
        delete_transient('fc_audit_log_users');

        return [
            // translators: %d: number of deleted audit log entries
            'message' => sprintf(_n('%d audit log entry has been deleted.', '%d audit log entries have been deleted.', $deleted, 'fluent-crm'), $deleted),
            'deleted' => $deleted,
        ];
    }

    /**
     * Shared filter query for index and export. Date, user, action and object filters use
     * indexes; source and the title search narrow rows inside the (default 30-day) date range.
     *
     * @param Request $request
     * @param bool    $withCursor
     * @return \FluentCrm\Framework\Database\Orm\Builder
     */
    private function buildQuery(Request $request, $withCursor = true)
    {
        global $wpdb;
        $filters = $this->filterInput($request);
        $query = AuditLog::orderBy('id', 'DESC');

        // Default to the last 30 days so the first load never scans the whole table.
        $from = $filters['date_from'] ?: gmdate('Y-m-d', current_time('timestamp') - 30 * DAY_IN_SECONDS);
        $query->where('created_at', '>=', get_gmt_from_date($from . ' 00:00:00'));

        if ($filters['date_to']) {
            $query->where('created_at', '<=', get_gmt_from_date($filters['date_to'] . ' 23:59:59'));
        }

        if ($filters['user_id']) {
            $query->whereIn('user_id', $filters['user_id']);
        }

        $actions = $filters['action'];
        if ($filters['group']) {
            foreach (Audit::events() as $key => $event) {
                if ($event['group'] === $filters['group']) {
                    $actions[] = $key;
                }
            }
            $actions = $actions ?: ['__none__'];
        }
        if ($actions) {
            $query->whereIn('action', array_values(array_unique($actions)));
        }

        if ($filters['severity'] > 1) {
            $query->where('severity', '>=', $filters['severity']);
        }

        if ($filters['object_type']) {
            $query->where('object_type', $filters['object_type']);
            if ($filters['object_id']) {
                $query->where('object_id', $filters['object_id']);
            }
        }

        if ($filters['source']) {
            $query->whereIn('source', $filters['source']);
        }

        if ($filters['search'] !== '') {
            $query->where('object_title', 'LIKE', '%' . $wpdb->esc_like($filters['search']) . '%');
        }

        if ($withCursor && $filters['cursor']) {
            $query->where('id', '<', $filters['cursor']);
        }

        return $query;
    }

    /**
     * Sanitized filter values from the request.
     *
     * @return array
     */
    private function filterInput(Request $request)
    {
        $list = function ($value) {
            if (is_string($value)) {
                $value = $value === '' ? [] : explode(',', $value);
            }
            return is_array($value) ? $value : [];
        };

        $dateFrom = sanitize_text_field((string)$request->get('date_from', ''));
        $dateTo = sanitize_text_field((string)$request->get('date_to', ''));
        $search = $request->get('search', '');

        return [
            'date_from'   => $this->isDate($dateFrom) ? $dateFrom : '',
            'date_to'     => $this->isDate($dateTo) ? $dateTo : '',
            'user_id'     => array_values(array_filter(array_map('absint', $list($request->get('user_id'))), function ($id) {
                return $id >= 0;
            })),
            'action'      => array_values(array_filter(array_map('sanitize_text_field', $list($request->get('action'))))),
            'group'       => sanitize_text_field((string)$request->get('group', '')),
            'severity'    => min(3, max(1, (int)$request->get('severity', 1))),
            'object_type' => sanitize_key((string)$request->get('object_type', '')),
            'object_id'   => absint($request->get('object_id', 0)),
            'source'      => array_values(array_intersect(self::SOURCES, $list($request->get('source')))),
            'search'      => is_scalar($search) ? trim(sanitize_text_field($search)) : '',
            'cursor'      => absint($request->get('cursor', 0)),
        ];
    }

    /**
     * Site timezone as shown next to times: the zone name, or "UTC+06:00" for a manual offset.
     */
    private function timezoneLabel()
    {
        $zone = wp_timezone_string();

        return in_array($zone[0], ['+', '-'], true) ? 'UTC' . $zone : $zone;
    }

    /**
     * Filters as stored on the audit_log.exported row: only the ones applied, with words
     * instead of internal values (severity 1 means "all" and is left out).
     */
    private function readableFilters($filters)
    {
        $severities = [2 => 'important and critical', 3 => 'critical only'];
        $filters['severity'] = isset($severities[$filters['severity']]) ? $severities[$filters['severity']] : null;
        unset($filters['cursor']);

        return array_filter($filters);
    }

    private function isDate($value)
    {
        $date = \DateTime::createFromFormat('Y-m-d', (string)$value);
        return $date && $date->format('Y-m-d') === $value;
    }

    /**
     * Neutralize spreadsheet formulas: titles and emails are user-controlled.
     */
    private function csvCell($value)
    {
        $value = (string)$value;
        if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'" . $value;
        }
        return $value;
    }
}
