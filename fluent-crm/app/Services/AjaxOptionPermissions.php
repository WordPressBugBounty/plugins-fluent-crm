<?php

namespace FluentCrm\App\Services;

/**
 * Permissions for the request-chosen data sources behind the option pickers.
 *
 * GET reports/ajax-options and GET reports/cascade_selections dispatch a key from the
 * request to a data source (an inline branch of OptionsController, or the filters
 * `fluentcrm_ajax_options_{key}` and `fluent_crm/cascade_selection_options_{provider}`).
 * Dashboard access alone must not open those sources: a key needs one of the FluentCRM
 * permissions of the screens that send it. A key that is not listed falls back to
 * `manage_options`, the codebase's default gate, so admins keep third-party pickers and
 * a plugin opens its key to managers through the filters below.
 */
class AjaxOptionPermissions
{
    /**
     * Prefix of the product selector keys (core, pro, and third-party providers).
     */
    const PRODUCT_SELECTOR_PREFIX = 'product_selector_';

    /**
     * The groups that may use the product selector keys.
     */
    const PRODUCT_SELECTOR_GROUPS = ['rich', 'funnel', 'settings'];

    /**
     * Permission groups, keyed by the screens that send the keys.
     *
     * @return array<string, string[]>
     */
    protected static function groups()
    {
        return [
            // Rich filter hosts: contacts, dynamic segments, campaign recipients.
            'rich'     => ['fcrm_read_contacts', 'fcrm_manage_contact_cats', 'fcrm_read_emails'],
            // Automation editor and its condition groups, abandoned cart settings.
            'funnel'   => ['fcrm_read_funnels'],
            // Settings screens, managers, commerce report.
            'settings' => ['fcrm_manage_settings'],
            // Contact importers.
            'import'   => ['fcrm_manage_contacts'],
        ];
    }

    /**
     * The groups that may use each ajax-options key.
     *
     * @return array<string, string[]>
     */
    protected static function optionKeyGroups()
    {
        return [
            'woo_products'                      => ['funnel', 'import'],
            'edd_products'                      => ['funnel', 'import'],
            'fluent_cart_products'              => ['funnel', 'import'],

            'woo_categories'                    => ['funnel'],
            'voxel_product_types'               => ['funnel'],
            'surecart_products'                 => ['funnel'],
            'whatsapp_templates'                => ['funnel'],
            'fluent_cart_coupons'               => ['funnel'],
            'fluent_cart_product_variations'    => ['funnel'],
            'fluent_cart_product_categories'    => ['funnel'],
            'fluent_cart_subscription_products' => ['funnel'],

            'woo_coupons'                       => ['rich', 'funnel'],
            'edd_coupons'                       => ['rich', 'funnel'],
            'event_tracking_keys'               => ['rich', 'funnel'],
            'voxel_products'                    => ['rich', 'funnel'],

            'campaigns'                         => ['rich'],
            'funnels'                           => ['rich'],
            'email_sequences'                   => ['rich'],
            'companies'                         => ['rich'],
            'company_industries'                => ['rich'],
            'company_types'                     => ['rich'],

            // The controller also requires edit_posts for post_type and list_users for users.
            'post_type'                         => ['settings', 'funnel'],
            'users'                             => ['settings'],

            // Fluent Boards: automation triggers and actions in the FluentCRM automation editor.
            'boards'                            => ['funnel'],
            'task_templates'                    => ['funnel'],
            'board_user_templates'              => ['funnel'],
            'board_members'                     => ['funnel'],
            'board_default_templates'           => ['funnel'],

            // Review fix: in-house automation pickers that were unmapped, so they fell back to
            // manage_options and broke these steps for every non-admin automation editor.
            // Fluent Support: Create Ticket action.
            'fs_inboxes'                        => ['funnel'],
            'fs_agents'                         => ['funnel'],
            // Fluent Pipeline: deal trigger and Create Deal action.
            'fluent_pipeline_pipelines'         => ['funnel'],
            'fluent_pipeline_stages'            => ['funnel'],
            'fluent_pipeline_owners'            => ['funnel'],
            'fluent_pipeline_open_stages'       => ['funnel'],

            // Fluent HR: HR screens, whose own REST policies require fcrm_manage_settings.
            'hr_employees'                      => ['settings'],
        ];
    }

    /**
     * The groups that may use each cascade_selections provider.
     *
     * @return array<string, string[]>
     */
    protected static function cascadeProviderGroups()
    {
        return [
            'woo_variations' => ['rich', 'funnel'],
            'fct_variations' => ['rich', 'funnel'],
        ];
    }

    /**
     * Permissions that open an ajax-options key, any one of which is enough.
     *
     * @param mixed $optionKey The `option_key` request value.
     * @return string[] Empty when the key is unknown, which means manage_options only.
     */
    public static function forOptionKey($optionKey)
    {
        $permissions = [];

        if (is_string($optionKey) && $optionKey !== '') {
            $map = static::optionKeyGroups();
            if (isset($map[$optionKey])) {
                $permissions = static::expand($map[$optionKey]);
            } elseif (strpos($optionKey, self::PRODUCT_SELECTOR_PREFIX) === 0) {
                $permissions = static::expand(self::PRODUCT_SELECTOR_GROUPS);
            }
        }

        /**
         * Filter the FluentCRM permissions that open an ajax-options key to managers.
         *
         * Return an empty array to keep the key for administrators (manage_options) only.
         *
         * @param string[] $permissions Any one of these is enough.
         * @param mixed    $optionKey   The requested option key.
         */
        $permissions = apply_filters('fluent_crm/ajax_option_permissions', $permissions, $optionKey);

        return static::normalize($permissions);
    }

    /**
     * Permissions that open a cascade_selections provider, any one of which is enough.
     *
     * @param mixed $provider The `provider` request value.
     * @return string[] Empty when the provider is unknown, which means manage_options only.
     */
    public static function forCascadeProvider($provider)
    {
        $permissions = [];

        if (is_string($provider) && $provider !== '') {
            $map = static::cascadeProviderGroups();
            if (isset($map[$provider])) {
                $permissions = static::expand($map[$provider]);
            }
        }

        /**
         * Filter the FluentCRM permissions that open a cascade selection provider to managers.
         *
         * Return an empty array to keep the provider for administrators (manage_options) only.
         *
         * @param string[] $permissions Any one of these is enough.
         * @param mixed    $provider    The requested provider.
         */
        $permissions = apply_filters('fluent_crm/cascade_selection_permissions', $permissions, $provider);

        return static::normalize($permissions);
    }

    /**
     * Whether the current user holds any of the permissions.
     *
     * An empty list means the source is not mapped, so it falls back to manage_options.
     *
     * @param string[] $permissions
     * @return bool
     */
    public static function currentUserCanUse(array $permissions)
    {
        if (!$permissions) {
            return current_user_can('manage_options');
        }

        foreach ($permissions as $permission) {
            if (PermissionManager::currentUserCan($permission)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param string[] $groupNames
     * @return string[]
     */
    protected static function expand(array $groupNames)
    {
        $groups = static::groups();
        $permissions = [];
        foreach ($groupNames as $groupName) {
            if (isset($groups[$groupName])) {
                $permissions = array_merge($permissions, $groups[$groupName]);
            }
        }

        return array_values(array_unique($permissions));
    }

    /**
     * Keep only non-empty permission strings from a filtered value.
     *
     * @param mixed $permissions
     * @return string[]
     */
    protected static function normalize($permissions)
    {
        if (!is_array($permissions)) {
            return [];
        }

        return array_values(array_unique(array_filter($permissions, function ($permission) {
            return is_string($permission) && $permission !== '';
        })));
    }
}
