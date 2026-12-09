<?php

namespace FluentCrm\App\Hooks\Handlers;

use FluentCrm\App\Services\BlockParserHelper;

use FluentCrm\App\Models\CampaignEmail;
use FluentCrm\App\Models\CampaignUrlMetric;
use FluentCrm\App\Models\Company;
use FluentCrm\App\Models\CompanyNote;
use FluentCrm\App\Models\EventTracker;
use FluentCrm\App\Models\FunnelMetric;
use FluentCrm\App\Models\FunnelSubscriber;
use FluentCrm\App\Models\Subscriber;
use FluentCrm\App\Models\SubscriberMeta;
use FluentCrm\App\Models\SubscriberNote;
use FluentCrm\App\Models\SubscriberPivot;
use FluentCrm\App\Services\BlockParser;
use FluentCrm\App\Services\Helper;
use FluentCrm\App\Models\Meta;


/**
 *  Cleanup Class
 *
 * Used to handle cleanup related assets for subscribers, campaigns and automations.
 *
 * @package FluentCrm\App\Hooks
 *
 * @version 1.0.0
 */
class Cleanup
{
    /**
     * Register the cleanup hooks.
     *
     * Called once from app/Hooks/actions.php. Hooks that share a name and a
     * priority run in the order they are added here.
     */
    public function register()
    {
        add_action('fluentcrm_after_subscribers_deleted', [$this, 'deleteSubscribersAssets'], 10, 1);
        add_action('fluent_crm/campaign_deleted', [$this, 'deleteCampaignAssets'], 10, 1);
        add_action('fluent_crm/list_deleted', [$this, 'deleteListAssets'], 10, 1);
        add_action('fluent_crm/tag_deleted', [$this, 'deleteTagAssets'], 10, 1);
        add_action('fluent_crm/campaign_archived', [$this, 'archiveCampaignAssets'], 10, 1);
        add_action('fluent_crm/sync_subscriber_delete_setting', [$this, 'SyncSubscriberDeleteSettings'], 10, 2);

        add_action('fluentcrm_subscriber_status_to_unsubscribed', [$this, 'handleUnsubscribe']);
        add_action('fluentcrm_subscriber_status_to_bounced', [$this, 'handleUnsubscribe']);
        add_action('fluentcrm_subscriber_status_to_complained', [$this, 'handleUnsubscribe']);
        add_action('fluentcrm_subscriber_status_to_spammed', [$this, 'handleUnsubscribe']);

        add_action('fluent_crm/contact_email_changed', [$this, 'handleContactEmailChanged']);
        add_action('fluent_crm/subscriber_confirmed_via_double_optin', [$this, 'resetSoftBounceCount']);
        add_action('fluentcrm_subscriber_status_to_subscribed', [$this, 'resetSoftBounceCount'], 10, 1);
        add_action('delete_user', [$this, 'handleUserDelete'], 10, 3);
        add_action('fluent_crm/company_deleted', [$this, 'handleCompanyDelete'], 10, 1);
        add_action('after_password_reset', [$this, 'handleUserPasswordChanged'], 10, 1);
        add_action('after_password_reset', [$this, 'clearUnverifiedEmail'], 5, 1);
        add_action('profile_update', [$this, 'flagUnverifiedEmailChange'], 20, 2);
        add_action('user_register', [$this, 'flagUnprovenRegistration'], 1, 1);
        add_action('woocommerce_customer_reset_password', [$this, 'clearUnverifiedEmail'], 5, 1);
        add_action('fluent_auth/email_verified', [$this, 'clearUnverifiedEmail'], 10, 1);
        add_action('fluent/user_email_verified', [$this, 'handleUserEmailVerified'], 10, 1);

        add_filter('wp_privacy_personal_data_exporters', [$this, 'attachCrmExporter']);
    }

    /**
     * Cleanup related data of a subscriber.
     *
     * @param array $subscriberIds
     */
    public function deleteSubscribersAssets($subscriberIds)
    {
        CampaignEmail::whereIn('subscriber_id', $subscriberIds)->delete();
        CampaignUrlMetric::whereIn('subscriber_id', $subscriberIds)->delete();
        SubscriberMeta::whereIn('subscriber_id', $subscriberIds)->delete();
        SubscriberNote::whereIn('subscriber_id', $subscriberIds)->delete();
        SubscriberPivot::whereIn('subscriber_id', $subscriberIds)->delete();
        FunnelMetric::whereIn('subscriber_id', $subscriberIds)->delete();
        FunnelSubscriber::whereIn('subscriber_id', $subscriberIds)->delete();

        if (defined('FLUENTCAMPAIGN_DIR_FILE')) {
            \FluentCampaign\App\Models\SequenceTracker::whereIn('subscriber_id', $subscriberIds)->delete();
        }

        // The tracked events table exists only once the experimental feature is enabled.
        if (Helper::isExperimentalEnabled('event_tracking')) {
            EventTracker::whereIn('subscriber_id', $subscriberIds)->delete();
        }

        if (Helper::isExperimentalEnabled('company_module')) {
            Company::whereIn('owner_id', $subscriberIds)
                ->update([
                    'owner_id' => NULL
                ]);
        }

    }

    /**
     * Cleanup related data of a campaign.
     *
     * @param int $campaignId
     */
    public function deleteCampaignAssets($campaignId)
    {
        // Idempotent backstop for callers that skip Campaign::deleteCampaignData().
        CampaignEmail::where('campaign_id', $campaignId)->delete();
        CampaignUrlMetric::where('campaign_id', $campaignId)->delete();
    }

    /**
     * Cleanup related data of a list.
     *
     * @param int $listId
     */
    public function deleteListAssets($listId)
    {
        SubscriberPivot::where('object_type', 'FluentCrm\App\Models\Lists')->where('object_id', $listId)->delete();
    }

    /**
     * Cleanup related data of a tag.
     *
     * @param int $listId
     */
    public function deleteTagAssets($listId)
    {
        SubscriberPivot::where('object_type', 'FluentCrm\App\Models\Tag')->where('object_id', $listId)->delete();
    }

    /**
     * Cancel Future Emails.
     *
     * @param \FluentCrm\App\Models\Subscriber $subscriber
     */
    public function handleUnsubscribe($subscriber)
    {
        // Per-statement try/catch so a deadlock on one table does not block the others.
        try {
            CampaignEmail::where('subscriber_id', $subscriber->id)
                ->whereIn('status', ['pending', 'scheduled', 'draft', 'processing', 'scheduling'])
                ->update([
                    'status' => 'cancelled'
                ]);
        } catch (\Exception $e) {
            Helper::debugLog('handleUnsubscribe', 'CampaignEmail cancel deferred: ' . $e->getMessage(), 'extended');
        }

        try {
            FunnelSubscriber::where('subscriber_id', $subscriber->id)
                ->where('status', 'active')
                ->whereDoesntHave('funnel', function ($query) {
                    $query->where('trigger_name', 'fluent_crm/subscriber_status_changed');
                })
                ->update([
                    'status' => 'cancelled'
                ]);
        } catch (\Exception $e) {
            Helper::debugLog('handleUnsubscribe', 'FunnelSubscriber cancel deferred: ' . $e->getMessage(), 'extended');
        }

        if (defined('FLUENTCAMPAIGN')) {
            try {
                \FluentCampaign\App\Models\SequenceTracker::where('subscriber_id', $subscriber->id)
                    ->where('status', 'active')
                    ->update([
                        'status' => 'cancelled'
                    ]);
            } catch (\Exception $e) {
                Helper::debugLog('handleUnsubscribe', 'SequenceTracker cancel deferred: ' . $e->getMessage(), 'extended');
            }
        }
    }

    /**
     * Change the future emails email_address of a provided contact.
     *
     * @param \FluentCrm\App\Models\Subscriber $subscriber
     */
    public function handleContactEmailChanged($subscriber)
    {
        CampaignEmail::where('subscriber_id', $subscriber->id)
            ->whereIn('status', ['draft', 'scheduled'])
            ->update([
                'email_address' => $subscriber->email
            ]);

        // The secure hash is what an fc_hash_secure cookie and a double opt-in link carry. Both were
        // issued for the old address, so they must not stand for the new one. A new hash is made on demand.
        SubscriberMeta::where('subscriber_id', $subscriber->id)
            ->where('key', '_secure_hash')
            ->delete();

        // Soft-bounce strikes belong to the old address.
        $this->resetSoftBounceCount($subscriber);
    }

    /**
     * Clear the accumulated soft-bounce strike counter.
     * Runs on email changes, double opt-in confirmations, any change to subscribed, and tracked
     * clicks, so old transient bounces do not suppress a contact who is reachable again.
     *
     * @param \FluentCrm\App\Models\Subscriber $subscriber
     */
    public function resetSoftBounceCount($subscriber)
    {
        fluentcrm_delete_subscriber_meta($subscriber->id, '_soft_bounce_count');
    }


    /**
     * @param $userId int
     * @param $resign int|null
     * @param $deletedUser \WP_User
     * @return bool
     */
    public function handleUserDelete($userId, $resign, $deletedUser)
    {
        $settings = Helper::getComplianceSettings();
        if ($settings['delete_contact_on_user'] !== 'yes') {
            return false;
        }

        $subscriber = $this->contactForDeletedUser($userId, $deletedUser);

        if (!$subscriber) {
            return false;
        }

        // delete the subscriber now;
        Helper::deleteContacts([$subscriber->id]);

        return true;
    }

    /**
     * The contact that goes with a WordPress user who is being deleted, or null.
     *
     * Someone else who may delete the user (an admin removing a spam account) acts on the email
     * they see: the contact with that email, whoever it is linked to. An account that deletes
     * itself, or code with no such person, gets its linked contact or a proven email match; a
     * contact it holds only through an unproven email is kept and unlinked.
     *
     * @param int $userId
     * @param \WP_User $user
     * @return \FluentCrm\App\Models\Subscriber|null
     */
    public function contactForDeletedUser($userId, $user)
    {
        $actorId = get_current_user_id();
        if ($actorId && $actorId !== (int)$userId && current_user_can('delete_user', $userId)) {
            return $user && !empty($user->user_email) ? Subscriber::where('email', $user->user_email)->first() : null;
        }

        $subscriber = Subscriber::where('user_id', $userId)->first();

        if ($subscriber && Helper::isUnverifiedEmailLink($userId, $subscriber->email)) {
            Subscriber::where('id', $subscriber->id)->update(['user_id' => null]);
            return null;
        }

        if (!$subscriber && Helper::isUserEmailVerified($user)) {
            $subscriber = Subscriber::where('email', $user->user_email)->first();
        }

        return $subscriber ?: null;
    }

    public function attachCrmExporter($exporters)
    {
        $settings = Helper::getComplianceSettings();
        if ($settings['personal_data_export'] !== 'yes') {
            return $exporters;
        }

        $exporters['fluent-crm'] = [
            'exporter_friendly_name' => __('FluentCRM Data', 'fluent-crm'),
            'callback'               => [$this, 'exportPersonalDataWP'],
        ];

        return $exporters;

    }

    public function exportPersonalDataWP($user_email, $page = 1)
    {
        $subscriber = Subscriber::where('email', $user_email)->first();

        if (!$subscriber) {
            return [
                'data' => [],
                'done' => true
            ];
        }

        $customerFields = $subscriber->custom_fields();
        $mainFields = $subscriber->toArray();

        $data = [
            'group_id'    => 'fluent-crm-contact',
            'group_label' => __('FluentCRM Data', 'fluent-crm'),
            'item_id'     => 'crm-contact',
            'data'        => []
        ];

        foreach ($mainFields as $fieldKey => $fieldValue) {
            if ($fieldValue) {
                $data['data'][] = [
                    'name'  => $fieldKey,
                    'value' => $fieldValue
                ];
            }
        }

        foreach ($customerFields as $fieldKey => $customerField) {
            $data['data'][] = [
                'name'  => $fieldKey,
                'value' => $customerField
            ];
        }

        return [
            'data' => [$data],
            'done' => true,
        ];
    }

    public function handleCompanyDelete($id)
    {
        /*
         * Remove Company ID from all connected subscribers
         */
        Subscriber::where('company_id', $id)->update([
            'company_id' => NULL
        ]);

        fluentCrmDb()->table('fc_subscriber_pivot')
            ->where('object_id', $id)
            ->where('object_type', 'FluentCrm\App\Models\Company')
            ->delete();

        // Delete company notes
        CompanyNote::where('subscriber_id', $id)->delete();
    }

    /**
     * Flag an email that a user gave themselves without WordPress confirming it.
     *
     * While flagged, the address does not match the user to a contact (Helper::isUserEmailVerified()).
     * A trusted change clears the flag. Runs after AutoSubscribeHandler::syncUserUpdate(), which reads
     * the flag of the old email.
     *
     * @param int $userId
     * @param \WP_User $oldData
     */
    public function flagUnverifiedEmailChange($userId, $oldData)
    {
        $user = get_user_by('ID', $userId);
        if (!$user || !$oldData || strtolower($user->user_email) === strtolower($oldData->user_email)) {
            return;
        }

        if (Helper::isUnconfirmedSelfEmailChange($userId, $user->user_email)) {
            update_user_meta($userId, '_fcrm_unverified_email', $user->user_email);
        } else {
            delete_user_meta($userId, '_fcrm_unverified_email');
        }
    }

    /**
     * IDs of the users whose unproven registration this request flagged, as keys.
     *
     * @var array
     */
    protected static $registeringInRequest = [];

    /**
     * Whether this request is the one that registered the user without proof of their email.
     *
     * A contact this request saves for them holds only what the registrant sent, so it may be linked;
     * the flag still hides it from them (Contacts::getCurrentContact()).
     *
     * @param int $userId
     * @return bool
     */
    public static function isRegisteringInThisRequest($userId)
    {
        return isset(static::$registeringInRequest[(int)$userId]);
    }

    /**
     * Flag the email of every self-registration that nothing has proved (Helper::isRegistrationEmailProven()).
     *
     * Whether the registrant owns the email does not depend on a contact holding it yet: a contact
     * made for that email in a later request, such as at checkout, must not be linked to them either.
     * While flagged, the user cannot read a contact through that email (Contacts::getCurrentContact()),
     * a later request's new contact is created unlinked (Subscriber::updateOrCreate()), the contact's
     * name is not copied to their profile, and an email change drops the link. A contact that already
     * holds the email, and one this request saves, such as by sign-up automations, is still linked
     * (self::isRegisteringInThisRequest()), so automations and integrations reach the new user.
     * Runs first on user_register, before automations save the contact with this user's ID.
     *
     * @param int $userId
     */
    public function flagUnprovenRegistration($userId)
    {
        $user = get_user_by('ID', $userId);
        if (!$user || !$user->user_email || Helper::isRegistrationEmailProven($user)) {
            return;
        }

        update_user_meta($userId, '_fcrm_unverified_email', $user->user_email);
        static::$registeringInRequest[(int)$userId] = true;

        // Compare ownership at write time so a concurrent link to an existing user survives.
        Subscriber::where('email', $user->user_email)
            ->availableToWpUser($userId)
            ->toBase()->update(['user_id' => $userId]);
    }

    /**
     * A password reset link reached the user's address, which proves they own it.
     *
     * When the current address was flagged, also links the contact left unlinked while it was flagged
     * and, for a flagged self-change, runs the contact sync that AutoSubscribeHandler::syncUserUpdate()
     * skipped. The flag is the only record that this sync is pending, so a failed sync puts it back for
     * the next reset to retry. The sync runs in one
     * transaction: a retry only repeats the whole sync, including the email-changed hook that moves
     * queued emails, when no part of a failed attempt was kept.
     *
     * @param \WP_User $user
     */
    public function clearUnverifiedEmail($user)
    {
        if (!$user || empty($user->ID)) {
            return;
        }

        $flagged = get_user_meta($user->ID, '_fcrm_unverified_email', true);
        delete_user_meta($user->ID, '_fcrm_unverified_email');

        // Only a flag on the current email has a contact to link or a skipped sync to replay; a plain reset changes no contact.
        if (!$flagged || strtolower($flagged) !== strtolower($user->user_email)) {
            return;
        }

        try {
            fluentCrmDb()->beginTransaction();

            // A contact made for the email while it was flagged was left unlinked: the proven owner takes it,
            // unless another user holds it or this user already has a contact. This runs with user syncing off too.
            if (!Subscriber::where('user_id', $user->ID)->exists()) {
                Subscriber::where('email', $user->user_email)
                    ->availableToWpUser($user->ID)->update(['user_id' => $user->ID]);
            }

            (new AutoSubscribeHandler())->syncProvenEmailChange($user);
            fluentCrmDb()->commit();
        } catch (\Throwable $e) {
            fluentCrmDb()->rollBack();
            // The password is already changed, so do not break the reset page over the contact sync.
            update_user_meta($user->ID, '_fcrm_unverified_email', $flagged);
            Helper::debugLog('Contact sync after a password reset failed', $e->getMessage(), 'error');
        }
    }

    /**
     * A logged-in user who clicks a tracked link from an email sent to their flagged address owns that inbox.
     *
     * Called by RedirectionHandler::trackUrlClick() only after the per-email token is verified. Clears the flag,
     * links the clicked contact unless it belongs to another user or this user already has a contact, and
     * tells the other Fluent plugins. A user with no flag here stops at the first check.
     *
     * @param \FluentCrm\App\Models\CampaignEmail $campaignEmail
     */
    public function clearUnverifiedEmailOnClick($campaignEmail)
    {
        $userId = get_current_user_id();
        if (!$userId || !$campaignEmail || !$campaignEmail->email_address) {
            return;
        }

        // User meta is already cached for the logged-in user; the compliance option may cost a query, so it goes second.
        $unverified = get_user_meta($userId, '_fcrm_unverified_email', true);
        if (!$unverified || Helper::getComplianceSettings()['verified_email_match'] === 'no') {
            return;
        }

        $user = get_userdata($userId);
        $contact = $campaignEmail->subscriber;

        // The contact must still hold the address the email went to, or an old link could claim a changed contact.
        if ($user && $contact && strtolower($unverified) === strtolower($user->user_email)
            && strtolower($unverified) === strtolower($campaignEmail->email_address)
            && strtolower($unverified) === strtolower($contact->email)) {
            delete_user_meta($userId, '_fcrm_unverified_email');

            if (!Subscriber::where('user_id', $userId)->exists()) {
                Subscriber::where('id', $contact->id)->where('email', $user->user_email)
                    ->availableToWpUser($userId)->update(['user_id' => $userId]);
            }

            self::announceUserEmailVerified($userId, $user->user_email, 'email_click');
        }
    }

    /**
     * Tell the other Fluent plugins that this user proved they own their account email.
     *
     * Each plugin keeps its own "unverified" flag and clears it in its own listener. Fire this only
     * where the person showed something sent to that exact address, and never from a listener of it.
     * The payload is one array, so a plugin can add a key later without breaking a listener.
     *
     * @param int $userId
     * @param string $email The proven address, the user's account email.
     * @param string $method How it was proven, such as 'email_click'.
     */
    public static function announceUserEmailVerified($userId, $email, $method)
    {
        /**
         * A Fluent plugin proved that a WordPress user owns their account email.
         *
         * @param array $data {
         *     @type int    $user_id
         *     @type string $email  The proven address.
         *     @type string $source Slug of the plugin that proved it.
         *     @type string $method How it was proven.
         * }
         * @since 3.3.6
         */
        try {
            do_action('fluent/user_email_verified', [
                'user_id' => (int)$userId,
                'email'   => $email,
                'source'  => 'fluent-crm',
                'method'  => $method
            ]);
        } catch (\Throwable $e) {
            // The proof is already recorded here; another plugin's listener must not break the click or the page.
        }
    }

    /**
     * Another Fluent plugin proved a user's email (fluent/user_email_verified): clear our flag for it.
     *
     * A proof of one address does not clear a flag on another, so the email must be the user's current one.
     *
     * @param array $data ['user_id' => int, 'email' => string, 'source' => string, 'method' => string]
     */
    public function handleUserEmailVerified($data)
    {
        // Our own announcement: the proof point that fired it has already cleared the flag.
        if (is_array($data) && isset($data['source']) && $data['source'] === 'fluent-crm') {
            return;
        }

        $userId = is_array($data) && isset($data['user_id']) ? (int)$data['user_id'] : 0;
        $email = is_array($data) && isset($data['email']) ? $data['email'] : '';
        $user = $userId ? get_userdata($userId) : false;
        if (!$user || !is_string($email) || strtolower($user->user_email) !== strtolower($email)) {
            return;
        }

        $this->clearUnverifiedEmail($user);
    }

    public function handleUserPasswordChanged($user)
    {
        $contact = Helper::isUserEmailVerified($user)
            ? Subscriber::where('email', $user->user_email)->availableToWpUser($user->ID)->first()
            : Subscriber::where('user_id', $user->ID)->first();

        if (!$contact) {
            return false;
        }

        $exist = SubscriberMeta::where('subscriber_id', $contact->id)
            ->where('key', '_secure_managed_hash')
            ->first();

        if (!$exist) {
            return false;
        }

        $hash = md5(wp_generate_uuid4() . '_' . $contact->id . '_' . '_' . time() . '__' . $contact->id);
        $exist->value = $hash;
        $exist->updated_at = current_time('mysql');
        $exist->save();

        return true;
    }

    public function archiveCampaignAssets($campaign)
    {
        if ($campaign->type != 'campaign' || fluentcrm_get_campaign_meta($campaign->id, '_cached_email_body', true)) {
            return;
        }

        // We will create email body and then cache it for future use
        $rawTemplates = [
            'raw_html',
            'visual_builder',
            'raw_classic'
        ];

        if (in_array($campaign->design_template, $rawTemplates)) {
            $emailBody = $campaign->email_body;
        } else {
            // The cached body is what the public share link and the archive show to anyone.
            $emailBody = BlockParserHelper::renderForAnonymousViewer(function () use ($campaign) {
                return (new BlockParser())->parse($campaign->email_body);
            });
        }

        fluentcrm_update_campaign_meta($campaign->id, '_cached_email_body', $emailBody);
        return true;
    }

    public static function maybeRemoveOldScheuledActionLogs()
    {
        $group_slug = 'fluent-crm';
        $days_old = 7;

        global $wpdb;

        // Get the timestamp for $days_old days ago
        $cutoff_date = gmdate('Y-m-d H:i:s', strtotime("-{$days_old} days"));

        // Get the group ID
        $group_id = $wpdb->get_var($wpdb->prepare(
            "SELECT group_id FROM {$wpdb->prefix}actionscheduler_groups WHERE slug = %s",
            $group_slug
        ));

        if (!$group_id) {
            return false; // Group not found
        }

        // Delete old actions and their logs in bounded batches within a time budget.
        $batchSize = 500;
        $totalDeleted = 0;

        do {
            $actionIds = $wpdb->get_col($wpdb->prepare(
                "SELECT action_id
                 FROM {$wpdb->prefix}actionscheduler_actions
                 WHERE group_id = %d
                 AND status IN ('complete', 'failed')
                 AND scheduled_date_gmt < %s
                 LIMIT %d",
                $group_id, $cutoff_date, $batchSize
            ));

            if (!$actionIds) {
                break;
            }

            // Every id is cast to an integer.
            $ids = implode(',', array_map('intval', $actionIds));

            // Remove the associated logs first, then the actions themselves.
            $wpdb->query("DELETE FROM {$wpdb->prefix}actionscheduler_logs WHERE action_id IN ({$ids})");
            $totalDeleted += (int) $wpdb->query("DELETE FROM {$wpdb->prefix}actionscheduler_actions WHERE action_id IN ({$ids})");

            $isFullBatch = count($actionIds) === $batchSize;
        } while ($isFullBatch && !fluentCrmIsTimeOut(30));

        // Clean up orphaned claims (claims whose actions no longer exist)
        $wpdb->query("
        DELETE c
        FROM {$wpdb->prefix}actionscheduler_claims c
        LEFT JOIN {$wpdb->prefix}actionscheduler_actions a ON c.claim_id = a.claim_id
        WHERE a.action_id IS NULL");

        return $totalDeleted;
    }

    public function SyncSubscriberDeleteSettings($fromKey, $value)
    {
        if ($fromKey == 'compliance_settings') {
            $option = Meta::where('key', 'user_syncing_settings')
                ->where('object_type', 'option')
                ->first();

            if ($option) {
                $settings = $option->value;

                if ($settings['delete_contact_on_user_delete'] != $value) {
                    $settings['delete_contact_on_user_delete'] = $value;
                    $option->value = $settings;
                    $option->save();
                }
            }
        } else {
            $complianceSettings = get_option('_fluentcrm_compliance_settings');
            if ($complianceSettings) {
                $complianceSettings['delete_contact_on_user'] = $value;
                update_option('_fluentcrm_compliance_settings', $complianceSettings, 'no');
            }
        }
    }
}
