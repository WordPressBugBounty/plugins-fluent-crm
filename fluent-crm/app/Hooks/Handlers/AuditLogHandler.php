<?php

namespace FluentCrm\App\Hooks\Handlers;

use FluentCrm\App\Models\Subscriber;
use FluentCrm\App\Services\Audit;
use FluentCrm\Framework\Support\Arr;

/**
 * Registers the core audit log events and maps FluentCRM's domain hooks to Audit::log().
 *
 * Only manager actions are logged; contact-level hooks are listened to only when a logged-in
 * user triggered them, so automations, forms and cron never fill the audit log.
 */
class AuditLogHandler
{
    public function register()
    {
        add_filter('fluent_crm/audit_log_events', [$this, 'coreEvents'], 5);

        if (!Audit::isEnabled()) {
            return;
        }

        add_action('fluent_crm/audit_log', [Audit::class, 'log'], 10, 2);
        add_action('fluentcrm_scheduled_hourly_tasks', [Audit::class, 'prune']);

        $this->registerCampaignListeners();
        $this->registerFunnelListeners();
        $this->registerContactListeners();
        $this->registerSettingsListeners();
    }

    /**
     * Core event catalog. Pro and third parties add theirs on the same filter.
     */
    public function coreEvents($events)
    {
        $campaigns = __('Email campaigns', 'fluent-crm');
        $automations = __('Automations', 'fluent-crm');
        $contacts = __('Contacts', 'fluent-crm');
        $segments = __('Lists and tags', 'fluent-crm');
        $templates = __('Templates', 'fluent-crm');
        $team = __('Managers and API', 'fluent-crm');
        $settings = __('Settings', 'fluent-crm');
        $audit = __('Audit log', 'fluent-crm');

        $core = [
            // translators: %s: campaign title
            'campaign.created'            => [$campaigns, __('Created campaign %s', 'fluent-crm'), 'campaign', 1],
            // translators: %s: campaign title
            'campaign.duplicated'         => [$campaigns, __('Duplicated campaign %s', 'fluent-crm'), 'campaign', 1],
            // translators: %s: campaign title
            'campaign.recipients_changed' => [$campaigns, __('Changed recipients of campaign %s', 'fluent-crm'), 'campaign', 2, true],
            // translators: %s: campaign title
            'campaign.scheduled'          => [$campaigns, __('Scheduled campaign %s', 'fluent-crm'), 'campaign', 2],
            // translators: %s: campaign title
            'campaign.sent_now'           => [$campaigns, __('Started sending campaign %s', 'fluent-crm'), 'campaign', 3],
            // translators: %s: campaign title
            'campaign.paused'             => [$campaigns, __('Paused campaign %s', 'fluent-crm'), 'campaign', 2],
            // translators: %s: campaign title
            'campaign.resumed'            => [$campaigns, __('Resumed campaign %s', 'fluent-crm'), 'campaign', 2],
            // translators: %s: campaign title
            'campaign.unscheduled'        => [$campaigns, __('Unscheduled campaign %s', 'fluent-crm'), 'campaign', 2],
            // translators: %s: campaign title
            'campaign.archived'           => [$campaigns, __('Archived campaign %s', 'fluent-crm'), 'campaign', 1],
            // translators: %s: campaign title
            'campaign.deleted'            => [$campaigns, __('Deleted campaign %s', 'fluent-crm'), 'campaign', 3],

            // translators: %s: automation title
            'funnel.created'              => [$automations, __('Created automation %s', 'fluent-crm'), 'funnel', 1],
            // translators: %s: automation title
            'funnel.published'            => [$automations, __('Published automation %s', 'fluent-crm'), 'funnel', 2],
            // translators: %s: automation title
            'funnel.paused'               => [$automations, __('Set automation %s to draft', 'fluent-crm'), 'funnel', 2],
            // translators: %s: automation title
            'funnel.steps_updated'        => [$automations, __('Edited steps of live automation %s', 'fluent-crm'), 'funnel', 2, true],
            // translators: %s: automation title
            'funnel.contacts_removed'     => [$automations, __('Removed contacts from automation %s', 'fluent-crm'), 'funnel', 2, true],
            // translators: %s: automation title
            'funnel.deleted'              => [$automations, __('Deleted automation %s', 'fluent-crm'), 'funnel', 3],

            'contacts.deleted'            => [$contacts, __('Deleted contacts', 'fluent-crm'), 'contact', 3, true],
            'contacts.imported'           => [$contacts, __('Imported contacts', 'fluent-crm'), 'contact', 2, true],
            // translators: %s: bulk action name, e.g. add_to_tags
            'contacts.bulk_action'        => [$contacts, __('Ran bulk action %s on contacts', 'fluent-crm'), 'contact', 2, true],

            // translators: %s: list title
            'list.deleted'                => [$segments, __('Deleted list %s', 'fluent-crm'), 'list', 2],
            // translators: %s: tag title
            'tag.deleted'                 => [$segments, __('Deleted tag %s', 'fluent-crm'), 'tag', 2],
            // translators: %s: template title
            'template.deleted'            => [$templates, __('Deleted email template %s', 'fluent-crm'), 'template', 2],

            // translators: %s: manager name
            'manager.added'               => [$team, __('Added manager %s', 'fluent-crm'), 'manager', 3],
            // translators: %s: manager name
            'manager.permissions_changed' => [$team, __('Changed permissions of manager %s', 'fluent-crm'), 'manager', 3],
            // translators: %s: manager name
            'manager.removed'             => [$team, __('Removed manager %s', 'fluent-crm'), 'manager', 3],
            // translators: %s: REST API key name
            'api_key.created'             => [$team, __('Created REST API key %s', 'fluent-crm'), 'api_key', 3],
            // translators: %s: REST API key name
            'api_key.deleted'             => [$team, __('Deleted REST API key %s', 'fluent-crm'), 'api_key', 3],

            // translators: %s: settings section name
            'settings.updated'            => [$settings, __('Updated %s settings', 'fluent-crm'), 'setting', 2],
            'system.database_reset'       => [$settings, __('Reset the FluentCRM database', 'fluent-crm'), 'setting', 3],

            'audit_log.settings_updated'  => [$audit, __('Changed audit log settings', 'fluent-crm'), 'audit_log', 3],
            'audit_log.exported'          => [$audit, __('Exported the audit log', 'fluent-crm'), 'audit_log', 3],
            'audit_log.purged'            => [$audit, __('Deleted audit log entries', 'fluent-crm'), 'audit_log', 3],
        ];

        foreach ($core as $key => $event) {
            $events[$key] = [
                'group'       => $event[0],
                'label'       => $event[1],
                'object_type' => $event[2],
                'severity'    => $event[3],
                'groupable'   => !empty($event[4]),
            ];
        }

        return $events;
    }

    private function registerCampaignListeners()
    {
        $campaignArgs = function ($campaign, $data = []) {
            $data = array_filter(array_merge(['type' => $campaign->type !== 'campaign' ? $campaign->type : null], $data), function ($value) {
                return $value !== null && $value !== '';
            });

            return ['object_id' => $campaign->id, 'object_title' => $campaign->title, 'data' => $data];
        };

        add_action('fluent_crm/campaign_created', function ($campaign) use ($campaignArgs) {
            Audit::log('campaign.created', $campaignArgs($campaign));
        });

        add_action('fluent_crm/campaign_duplicated', function ($campaign, $oldCampaign) use ($campaignArgs) {
            Audit::log('campaign.duplicated', $campaignArgs($campaign, ['from_id' => (int)$oldCampaign->id, 'from_title' => $oldCampaign->title]));
        }, 10, 2);

        add_action('fluent_crm/campaign_recipients_query_updated', function ($campaign) use ($campaignArgs) {
            $settings = (array)$campaign->settings;
            Audit::log('campaign.recipients_changed', $campaignArgs($campaign, [
                'sending_filter' => Arr::get($settings, 'sending_filter'),
                'lists'          => Arr::pluck((array)Arr::get($settings, 'subscribers', []), 'list'),
                'tags'           => Arr::pluck((array)Arr::get($settings, 'subscribers', []), 'tag'),
                'recipients'     => (int)$campaign->recipients_count,
            ]));
        });

        add_action('fluent_crm/campaign_scheduled', function ($campaign, $scheduledAt, $recipients = null) use ($campaignArgs) {
            $range = Arr::get((array)$campaign->settings, 'schedule_range');
            Audit::log('campaign.scheduled', $campaignArgs($campaign, [
                'scheduled_at'   => $scheduledAt,
                'scheduled_till' => is_array($range) && isset($range[1]) ? gmdate('Y-m-d H:i:s', (int)$range[1]) : null,
                'recipients'     => $recipients,
            ]));
        }, 10, 3);

        add_action('fluent_crm/campaign_set_send_now', function ($campaign, $recipients = null) use ($campaignArgs) {
            Audit::log('campaign.sent_now', $campaignArgs($campaign, ['recipients' => $recipients]));
        }, 10, 2);

        add_action('fluent_crm/campaign_status_changed', function ($campaign, $from, $to) use ($campaignArgs) {
            $key = $to === 'paused' ? 'campaign.paused' : ($to === 'draft' ? 'campaign.unscheduled' : 'campaign.resumed');
            Audit::log($key, $campaignArgs($campaign, ['from' => $from, 'to' => $to]));
        }, 10, 3);

        add_action('fluent_crm/campaign_archived', function ($campaign) use ($campaignArgs) {
            Audit::log('campaign.archived', $campaignArgs($campaign));
        });

        add_action('fluent_crm/before_campaign_deleted', function ($campaign, $context = []) use ($campaignArgs) {
            Audit::log('campaign.deleted', $campaignArgs($campaign, [
                'status' => $campaign->status,
                'bulk'   => !empty($context['bulk']) ? true : null,
            ]));
        }, 10, 2);
    }

    private function registerFunnelListeners()
    {
        $funnelArgs = function ($funnel, $data = []) {
            return ['object_id' => $funnel->id, 'object_title' => $funnel->title, 'data' => array_filter($data, function ($value) {
                return $value !== null && $value !== '';
            })];
        };

        add_action('fluent_crm/funnel_created', function ($funnel, $context = []) use ($funnelArgs) {
            Audit::log('funnel.created', $funnelArgs($funnel, [
                'via'     => Arr::get($context, 'via'),
                'from_id' => Arr::get($context, 'from_id'),
                'trigger' => $funnel->trigger_name,
            ]));
        }, 10, 2);

        add_action('fluent_crm/funnel_status_changed', function ($funnel, $from, $to) use ($funnelArgs) {
            Audit::log($to === 'published' ? 'funnel.published' : 'funnel.paused', $funnelArgs($funnel, ['from' => $from, 'to' => $to]));
        }, 10, 3);

        add_action('fluent_crm/funnel_sequences_saved', function ($funnel) use ($funnelArgs) {
            // Draft edits are not risky; only edits to a running automation are audited.
            if ($funnel && $funnel->status === 'published') {
                Audit::log('funnel.steps_updated', $funnelArgs($funnel));
            }
        });

        add_action('fluent_crm/funnel_contacts_removed', function ($funnelId, $subscriberIds) use ($funnelArgs) {
            $funnel = \FluentCrm\App\Models\Funnel::find($funnelId);
            if ($funnel) {
                Audit::log('funnel.contacts_removed', $funnelArgs($funnel, ['count' => count((array)$subscriberIds)]));
            }
        }, 10, 2);

        add_action('fluent_crm/before_funnel_deleted', function ($funnel, $context = []) use ($funnelArgs) {
            Audit::log('funnel.deleted', $funnelArgs($funnel, [
                'status'  => $funnel->status,
                'trigger' => $funnel->trigger_name,
                'bulk'    => !empty($context['bulk']) ? true : null,
            ]));
        }, 10, 2);
    }

    private function registerContactListeners()
    {
        // Contact hooks also fire from automations, forms and integrations; only a person counts.
        add_action('fluentcrm_before_subscribers_deleted', function ($subscriberIds) {
            $subscriberIds = array_values(array_filter((array)$subscriberIds));
            if (!$subscriberIds || !get_current_user_id()) {
                return;
            }

            Audit::log('contacts.deleted', ['data' => [
                'count'  => count($subscriberIds),
                'sample' => Subscriber::whereIn('id', array_slice($subscriberIds, 0, 10))->pluck('email')->toArray(),
            ]]);
        });

        add_action('fluent_crm/contacts_imported', function ($inserted, $updated) {
            $created = is_countable($inserted) ? count($inserted) : 0;
            $updated = is_countable($updated) ? count($updated) : 0;

            if ((!$created && !$updated) || !get_current_user_id()) {
                return;
            }

            Audit::log('contacts.imported', ['data' => [
                'count'   => $created + $updated,
                'created' => $created,
                'updated' => $updated,
            ]]);
        }, 10, 2);

        add_action('fluent_crm/list_deleted', function ($listId, $list = null) {
            Audit::log('list.deleted', ['object_id' => $listId, 'object_title' => $list ? $list->title : null]);
        }, 10, 2);

        add_action('fluent_crm/tag_deleted', function ($tagId, $tag = null) {
            Audit::log('tag.deleted', ['object_id' => $tagId, 'object_title' => $tag ? $tag->title : null]);
        }, 10, 2);

        add_action('before_delete_post', function ($postId, $post = null) {
            $post = $post ?: get_post($postId);
            if ($post && in_array($post->post_type, [fluentcrmTemplateCPTSlug(), fluentcrmCampaignTemplateCPTSlug()], true)) {
                Audit::log('template.deleted', ['object_id' => $post->ID, 'object_title' => $post->post_title]);
            }
        }, 10, 2);
    }

    private function registerSettingsListeners()
    {
        add_action('fluent_crm/manager_permissions_updated', function ($user, $previous, $permissions) {
            // Pro removes a manager by saving an empty permission list.
            $key = $previous === null ? 'manager.added' : (!$permissions ? 'manager.removed' : 'manager.permissions_changed');
            $previous = (array)$previous;
            $permissions = (array)$permissions;

            if ($key === 'manager.permissions_changed' && !array_diff($previous, $permissions) && !array_diff($permissions, $previous)) {
                return;
            }

            Audit::log($key, [
                'object_id'    => $user->ID,
                'object_title' => $user->display_name,
                'data'         => [
                    'email'   => $user->user_email,
                    'added'   => array_values(array_diff($permissions, $previous)),
                    'removed' => array_values(array_diff($previous, $permissions)),
                ],
            ]);
        }, 10, 3);

        // FluentCRM REST API keys are WordPress application passwords of _fcrm_has_role users.
        add_action('wp_create_application_password', function ($userId, $item) {
            if (get_user_meta($userId, '_fcrm_has_role', true)) {
                Audit::log('api_key.created', ['object_id' => $userId, 'object_title' => Arr::get($item, 'name'), 'data' => ['user_id' => (int)$userId]]);
            }
        }, 10, 2);

        add_action('wp_delete_application_password', function ($userId, $item) {
            if (get_user_meta($userId, '_fcrm_has_role', true)) {
                Audit::log('api_key.deleted', ['object_id' => $userId, 'object_title' => Arr::get($item, 'name'), 'data' => ['user_id' => (int)$userId]]);
            }
        }, 10, 2);

        $wpOptions = [
            'fluentcrm-global-settings'      => __('General', 'fluent-crm'),
            '_fluentcrm_compliance_settings' => __('Compliance', 'fluent-crm'),
        ];

        foreach ($wpOptions as $option => $section) {
            add_action('update_option_' . $option, function ($old, $new) use ($section, $option) {
                $this->logSettingsChange($option, $section, $old, $new);
            }, 10, 2);
        }

        add_action('update_option__fluentcrm_experimental_settings', function ($old, $new) {
            // Audit log keys have their own critical event (logged before save in SettingsController).
            $skip = array_flip(['audit_log', 'audit_log_retention_days', 'audit_log_store_ip']);
            $this->logSettingsChange('_fluentcrm_experimental_settings', __('Advanced features', 'fluent-crm'), array_diff_key((array)$old, $skip), array_diff_key((array)$new, $skip));
        }, 10, 2);

        add_action('fluent_crm/option_updated', function ($option, $value, $previous) {
            $sections = [
                'double_optin_settings'                       => __('Double opt-in', 'fluent-crm'),
                'user_registration_subscribe_settings'        => __('User registration', 'fluent-crm'),
                'comment_form_subscribe_settings'             => __('Comment form', 'fluent-crm'),
                'user_syncing_settings'                       => __('User syncing', 'fluent-crm'),
                'role_based_tagging_settings'                 => __('Role-based tagging', 'fluent-crm'),
                'woo_checkout_form_subscribe_settings'        => __('WooCommerce checkout', 'fluent-crm'),
                'fluent_cart_checkout_form_subscribe_settings' => __('FluentCart checkout', 'fluent-crm'),
                'global_email_style_config'                   => __('Email styling', 'fluent-crm'),
                'mcp_enabled'                                 => __('MCP server', 'fluent-crm'),
                '_fc_bounce_key'                              => __('Bounce handler key', 'fluent-crm'),
            ];

            /**
             * Settings section name for a fluentcrm_update_option() key, or null to not audit it.
             * Pro maps its SMS and WhatsApp provider options here.
             *
             * @param string|null $section
             * @param string      $option
             */
            $section = apply_filters('fluent_crm/audit_log_settings_section', isset($sections[$option]) ? $sections[$option] : null, $option);

            if ($section) {
                $this->logSettingsChange($option, $section, $previous, $value);
            }
        }, 10, 3);
    }

    /**
     * Log what changed in a settings option: each changed setting with its before and after
     * value (`changes.<path> = {from, to}`, nested keys joined with "."). Secret-looking keys
     * are redacted by Audit::log(), and "missing" vs "empty" is not counted as a change.
     */
    private function logSettingsChange($option, $section, $old, $new)
    {
        if (!get_current_user_id()) {
            return;
        }

        $old = $this->flattenSettings(is_array($old) ? $old : ['value' => $old]);
        $new = $this->flattenSettings(is_array($new) ? $new : ['value' => $new]);

        // These options may carry credentials under generic keys such as "value".
        $hideValues = $option === '_fc_bounce_key'
            || strpos($option, '_fc_sms_') === 0
            || strpos($option, '_fc_whatsapp_') === 0;

        $changes = [];
        foreach (array_unique(array_merge(array_keys($old), array_keys($new))) as $key) {
            $from = Arr::get($old, $key);
            $to = Arr::get($new, $key);

            if ($this->isEmptySetting($from) && $this->isEmptySetting($to)) {
                continue;
            }

            if (wp_json_encode($from) !== wp_json_encode($to)) {
                $changes[$key] = $hideValues ? ['from' => '***', 'to' => '***'] : ['from' => $from, 'to' => $to];
            }
        }

        if (!$changes) {
            return;
        }

        $total = count($changes);
        Audit::log('settings.updated', ['object_title' => $section, 'data' => array_filter([
            'option'  => $option,
            'changes' => array_slice($changes, 0, 25, true),
            'more'    => $total > 25 ? $total - 25 : null,
        ])]);
    }

    /**
     * Flatten nested settings to "parent.child" keys; lists (e.g. ID lists) stay one value.
     */
    private function flattenSettings(array $settings, $prefix = '', $depth = 0)
    {
        $flat = [];
        foreach ($settings as $key => $value) {
            $path = $prefix === '' ? (string)$key : $prefix . '.' . $key;
            $isList = is_array($value) && array_keys($value) === range(0, count($value) - 1);

            if (is_array($value) && $value && !$isList && $depth < 3) {
                $flat = array_merge($flat, $this->flattenSettings($value, $path, $depth + 1));
            } else {
                $flat[$path] = $value;
            }
        }

        return $flat;
    }

    private function isEmptySetting($value)
    {
        return $value === null || $value === '' || $value === [];
    }
}
