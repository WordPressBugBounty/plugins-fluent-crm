<?php

namespace FluentCrmMigrations;

/**
 * Audit log table: one append-only row per important manager action.
 *
 * See docs/audit-log-plan.md for the design. Column notes:
 * - VARCHAR(191) on indexed columns: the widest utf8mb4 key that fits MySQL 5.6's 767-byte limit.
 * - `data` is JSON text (json_encode) in LONGTEXT, not the JSON type: MySQL 5.6 has no JSON
 *   type and nothing filters inside it, so the native type would only add cost.
 * - `created_at` is stored in GMT so a site timezone change never shifts history.
 */
class AuditLogs
{
    public static function migrate()
    {
        global $wpdb;

        $charsetCollate = $wpdb->get_charset_collate();
        $table = $wpdb->prefix . 'fc_audit_logs';

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        if ($wpdb->get_var("SHOW TABLES LIKE '$table'") != $table) {
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $sql = "CREATE TABLE $table (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `action` VARCHAR(191) NOT NULL,
                `severity` TINYINT UNSIGNED NOT NULL DEFAULT 1,
                `object_type` VARCHAR(191) NOT NULL,
                `object_id` BIGINT UNSIGNED NULL,
                `object_title` VARCHAR(191) NULL,
                `user_id` BIGINT UNSIGNED NOT NULL DEFAULT 0,
                `user_name` VARCHAR(191) NULL,
                `source` VARCHAR(20) NOT NULL DEFAULT 'system',
                `ip` VARCHAR(45) NULL,
                `data` LONGTEXT NULL,
                `created_at` DATETIME NOT NULL,
                PRIMARY KEY  (`id`),
                KEY `created_at` (`created_at`),
                KEY `user_id` (`user_id`, `id`),
                KEY `object` (`object_type`, `object_id`, `id`),
                KEY `action` (`action`, `id`)
            ) $charsetCollate;";

            if (!function_exists('dbDelta')) {
                require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
            }

            dbDelta($sql);
        }

        // Audit::log() checks this flag instead of the table, so a site where the
        // table could not be created never errors on write.
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        update_option('_fluentcrm_audit_log_db', $wpdb->get_var("SHOW TABLES LIKE '$table'") == $table ? 1 : 0, 'yes');
    }
}
