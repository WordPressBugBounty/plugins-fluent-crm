<?php

namespace FluentCrm\App\Services;

class PermissionManager
{
    public static function getReadablePermissions()
    {
        /**
         * Filter the readable permissions for FluentCRM.
         *
         * This filter allows modification of the readable permissions array used in FluentCRM.
         *
         * @since 2.8.02
         *
         * @param array {
         *     An associative array of permissions.
         *
         *     @type array {
         *         @type string $title   The title of the permission.
         *         @type string $description Optional. Shown as a tooltip; says what else the permission reveals.
         *         @type array  $depends An array of permissions that this permission depends on.
         *         @type string $group   The group to which this permission belongs.
         *     }
         * }
         */
        return apply_filters('fluent_crm/readable_permissions', [
            'fcrm_view_dashboard'             => [
                'title'   => __('CRM Dashboard', 'fluent-crm'),
                'description' => __('The dashboard also shows the latest contacts, automations and campaigns with their details, even without the matching view permissions.', 'fluent-crm'),
                'depends' => [],
                'group'   => 'dashboard'
            ],
            'fcrm_read_contacts'              => [
                'title'   => __('View contacts', 'fluent-crm'),
                'depends' => [],
                'group'   => 'contacts'
            ],
            'fcrm_manage_contacts'            => [
                'title'   => __('Add, update and import contacts', 'fluent-crm'),
                'depends' => [
                    'fcrm_read_contacts'
                ],
                'group'   => 'contacts'
            ],
            'fcrm_manage_contacts_delete'     => [
                'title'   => __('Delete contacts', 'fluent-crm'),
                'depends' => [
                    'fcrm_read_contacts'
                ],
                'group'   => 'contacts'
            ],
            'fcrm_manage_contacts_export'     => [
                'title'   => __('Export contacts', 'fluent-crm'),
                'depends' => [
                    'fcrm_read_contacts'
                ],
                'group'   => 'contacts'
            ],
            'fcrm_manage_contact_cats'        => [
                'title'   => __('Create and update tags, lists, companies and segments', 'fluent-crm'),
                'depends' => [
                    'fcrm_read_contacts'
                ],
                'group'   => 'segments'
            ],
            'fcrm_manage_contact_cats_delete' => [
                'title'   => __('Delete tags, lists, companies and segments', 'fluent-crm'),
                'depends' => [
                    'fcrm_read_contacts'
                ],
                'group'   => 'segments'
            ],
            'fcrm_read_emails'                => [
                'title'   => __('View emails', 'fluent-crm'),
                'description' => __('Also shows the contact details of everyone who received an email or is in an email sequence, even without the View contacts permission.', 'fluent-crm'),
                'depends' => [],
                'group'   => 'emailing'
            ],
            'fcrm_manage_emails'              => [
                'title'   => __('Write and send emails', 'fluent-crm'),
                'description' => __('Test emails and previews are filled in with real contact data, even without the View contacts permission.', 'fluent-crm'),
                'depends' => [
                    'fcrm_read_emails'
                ],
                'group'   => 'emailing'
            ],
            'fcrm_manage_email_templates'     => [
                'title'   => __('Manage email templates', 'fluent-crm'),
                'depends' => [],
                'group'   => 'emailing'
            ],
            'fcrm_manage_email_delete'        => [
                'title'   => __('Delete emails', 'fluent-crm'),
                'depends' => [],
                'group'   => 'emailing'
            ],
            'fcrm_manage_forms'               => [
                'title'   => __('Manage Forms', 'fluent-crm'),
                'depends' => [],
                'group'   => 'forms'
            ],
            'fcrm_read_funnels'               => [
                'title'   => __('View automations', 'fluent-crm'),
                'description' => __('Also shows the contact details of everyone in an automation, even without the View contacts permission.', 'fluent-crm'),
                'depends' => [],
                'group'   => 'automations'
            ],
            'fcrm_write_funnels'              => [
                'title'   => __('Create and edit automations', 'fluent-crm'),
                'description' => __('Test webhooks send real contact data, even without the View contacts permission.', 'fluent-crm'),
                'depends' => [
                    'fcrm_read_funnels'
                ],
                'group'   => 'automations'
            ],
            'fcrm_delete_funnels'             => [
                'title'   => __('Delete automations', 'fluent-crm'),
                'depends' => [
                    'fcrm_read_funnels'
                ],
                'group'   => 'automations'
            ],
            'fcrm_manage_settings'            => [
                'title'   => __('Manage CRM Settings', 'fluent-crm'),
                'depends' => [],
                'group'   => 'settings'
            ]
        ]);
    }

    public static function pluginPermissions()
    {
        /**
         * Filter the permissions available in FluentCRM.
         *
         * This filter allows modification of the permissions used within the FluentCRM plugin.
         *
         * @since 2.8.02
         *
         * @param array {
         *     An array of permissions.
         *
         *     @type string 'fcrm_view_dashboard'             Permission to view the dashboard.
         *     @type string 'fcrm_read_contacts'              Permission to read contacts.
         *     @type string 'fcrm_manage_contacts'            Permission to manage contacts.
         *     @type string 'fcrm_manage_contacts_delete'     Permission to delete contacts.
         *     @type string 'fcrm_manage_contacts_export'     Permission to export contacts.
         *     @type string 'fcrm_manage_contact_cats'        Permission to manage contact categories.
         *     @type string 'fcrm_manage_contact_cats_delete' Permission to delete contact categories.
         *     @type string 'fcrm_read_emails'                Permission to read emails.
         *     @type string 'fcrm_manage_emails'              Permission to manage emails.
         *     @type string 'fcrm_manage_email_delete'        Permission to delete emails.
         *     @type string 'fcrm_manage_email_templates'     Permission to manage email templates.
         *     @type string 'fcrm_manage_forms'               Permission to manage forms.
         *     @type string 'fcrm_read_funnels'               Permission to read funnels.
         *     @type string 'fcrm_write_funnels'              Permission to write funnels.
         *     @type string 'fcrm_delete_funnels'             Permission to delete funnels.
         *     @type string 'fcrm_manage_settings'            Permission to manage settings.
         * }
         */
        return apply_filters('fluent_crm/plugin_permissions', [
            'fcrm_view_dashboard',
            'fcrm_read_contacts',
            'fcrm_manage_contacts',
            'fcrm_manage_contacts_delete', // New
            'fcrm_manage_contacts_export', // New
            'fcrm_manage_contact_cats',
            'fcrm_manage_contact_cats_delete', // New
            'fcrm_read_emails',
            'fcrm_manage_emails',
            'fcrm_manage_email_delete', // New
            'fcrm_manage_email_templates',
            'fcrm_manage_forms',
            'fcrm_read_funnels',
            'fcrm_write_funnels',
            'fcrm_delete_funnels', // New
            'fcrm_manage_settings'
        ]);
    }

    public static function attachPermissions($user, $permissions)
    {
        if (is_numeric($user)) {
            $user = get_user_by('ID', $user);
        }

        if (!$user) {
            return false;
        }

        if (user_can($user, 'manage_options')) {
            return $user;
        }

        $allPermissions = self::pluginPermissions();

        // Remove any lingering WP caps from the old permission system
        foreach ($allPermissions as $cap) {
            $user->remove_cap($cap);
        }

        $previous = fluentcrm_get_meta($user->ID, 'FluentCrm\App\Models\User', 'manager_permissions');
        $previous = $previous ? (array)$previous->value : null;

        // Validate and store in meta (new permission system)
        $permissions = array_values(array_intersect($allPermissions, $permissions));
        fluentcrm_update_meta($user->ID, 'FluentCrm\App\Models\User', 'manager_permissions', $permissions);

        /**
         * Fires after a manager's FluentCRM permissions are saved.
         *
         * @param \WP_User   $user
         * @param array|null $previous Previous permissions, null when the user was not a manager yet.
         * @param array      $permissions
         */
        do_action('fluent_crm/manager_permissions_updated', $user, $previous, $permissions);

        return $user;
    }

    public static function deleteManagerPermissions($userId)
    {
        $user = is_numeric($userId) ? get_user_by('ID', $userId) : $userId;

        if (!$user) {
            return false;
        }

        // Remove WP caps (cleanup)
        foreach (self::pluginPermissions() as $cap) {
            $user->remove_cap($cap);
        }

        fluentcrm_delete_meta($user->ID, 'FluentCrm\App\Models\User', 'manager_permissions');

        do_action('fluent_crm/manager_permissions_updated', $user, [], null);

        return true;
    }

    public static function getUserPermissions($user = false)
    {
        if (is_numeric($user)) {
            $user = get_user_by('ID', $user);
        }

        if (!$user) {
            return [];
        }

        $pluginPermission = self::pluginPermissions();

        if ($user->has_cap('manage_options')) {
            $pluginPermission[] = 'administrator';
            $permissions = $pluginPermission;
        } else {
            $metaModel = fluentcrm_get_meta($user->ID, 'FluentCrm\App\Models\User', 'manager_permissions');

            if ($metaModel !== null) {
                // Meta row exists — authoritative even when value is an empty array
                $permissions = is_array($metaModel->value) ? $metaModel->value : [];
            } else {
                // No meta row yet — migrate from WP caps on the spot
                $permissions = self::migrateUserFromWpCaps($user);
            }
        }

        /**
         * Filter the user permissions in FluentCRM.
         *
         * This filter allows modification of the user permissions array.
         *
         * @since 2.7.0
         *
         * @param array  $permissions The current permissions array.
         * @param object $user        The current user object.
         */
        $permissions = apply_filters('fluent_crm/user_permissions', $permissions, $user);
        return array_values($permissions);
    }

    /**
     * Reads WP caps for a user, writes them to meta, removes the old caps.
     * Called once per user — subsequent calls hit meta directly.
     */
    private static function migrateUserFromWpCaps($user)
    {
        $allPermissions = self::pluginPermissions();

        $legacyPermissions = array_values(array_intersect(array_keys($user->allcaps), $allPermissions ));

        if(!$legacyPermissions) {
            return [];
        }


        foreach ($legacyPermissions as $cap) {
            $user->remove_cap($cap);
        }

        // Always write a meta row so next call skips this path even when $found is empty
        fluentcrm_update_meta($user->ID, 'FluentCrm\App\Models\User', 'manager_permissions', $legacyPermissions);

        return $legacyPermissions;
    }

    /**
     * The current user's CRM permissions, cached per user id for the request.
     *
     * The cache is keyed by user because the current user can change mid-request: WordPress
     * drops a REST request without a valid nonce to user 0 after `init`, and anything that read
     * the cookie user's permissions before that must not lend them to user 0.
     *
     * @param bool $cached false to re-read the permissions from the database
     * @return array
     */
    public static function currentUserPermissions($cached = true)
    {
        static $permissions = [];

        $userId = get_current_user_id();

        if ($cached && isset($permissions[$userId])) {
            return $permissions[$userId];
        }

        $permissions[$userId] = self::getUserPermissions($userId);

        return $permissions[$userId];
    }

    public static function currentUserCan($permission)
    {
        if (current_user_can('manage_options')) {
            /**
             * Filter whether the current admin has the specified permission.
             *
             * This filter allows you to modify the permission check for the current admin.
             *
             * @since 2.8.30
             *
             * @param bool   Whether the current admin has the specified permission. Default true.
             * @param string $permission The permission to check.
             */
            return apply_filters('fluentcrm_current_admin_can', true, $permission);
        }

        return in_array($permission, self::currentUserPermissions());
    }
}
