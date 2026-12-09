<?php

namespace FluentCrm\App\Hooks\Handlers;

use FluentCrm\App\Models\Subscriber;
use FluentCrm\App\Services\AutoSubscribe;
use FluentCrm\App\Services\Funnel\FunnelHelper;
use FluentCrm\App\Services\Helper;
use FluentCrm\Framework\Support\Arr;

/**
 *  AutoSubscribeHandler Class
 *
 * Used to handle the auto-subscribe functionality for different WordPress Events.
 *
 * @package FluentCrm\App\Hooks
 *
 * @version 1.0.0
 */
class AutoSubscribeHandler
{

    public function register()
    {
        add_action('user_register', array($this, 'userRegistrationHandler'), 99, 1);
        add_action('comment_post', array($this, 'handleCommentPost'), 99, 3);
        add_action('profile_update', array($this, 'syncUserUpdate'), 10, 3);
        add_action('delete_user', array($this, 'maybeDeleteContact'), 10, 3);
        add_action('woocommerce_customer_save_address', array($this, 'syncWooAddressUpdate'), 10, 2);

        add_action('wp_login', array($this, 'maybeAddCountryToProfile'), 99, 2);

        add_filter('comment_form_submit_field', array($this, 'addSubscribeCheckbox'), 10, 1);
    }

    public function userRegistrationHandler($userId)
    {
        if (is_multisite()) {
            if (is_network_admin()) {
                return false;
            }
            if (function_exists('WP_Ultimo')) {
                return false;
            }
        }

        $settings = (new AutoSubscribe())->getRegistrationSettings();

        if (Arr::get($settings, 'status') != 'yes') {

            $user = get_user_by('ID', $userId);
            $contact = Subscriber::where('email', $user->user_email)->first();
            // An unproven registration is linked, or left unlinked, by Cleanup::flagUnprovenRegistration().
            if ($contact && $contact->user_id != $user->ID && !Helper::isUnverifiedEmailLink($user->ID, $contact->email)) {
                fluentCrmDb()->table('fc_subscribers')
                    ->where('id', $contact->id)
                    ->update([
                        'user_id' => $user->ID
                    ]);
            }

            return false;
        }

        $subscriberData = FunnelHelper::prepareUserData($userId);
        if ($listId = Arr::get($settings, 'target_list')) {
            $subscriberData['lists'] = [$listId];
        }

        if ($tags = Arr::get($settings, 'target_tags')) {
            $subscriberData['tags'] = $tags;
        }

        $isDoubleOptin = Arr::get($settings, 'double_optin') == 'yes';

        if ($isDoubleOptin) {
            $subscriberData['status'] = 'pending';
        } else {
            $subscriberData['status'] = 'subscribed';
        }

        $contact = FunnelHelper::createOrUpdateContact($subscriberData);

        if (!$contact) {
            return false;
        }

        if ($subscriberData['status'] == 'pending' && $contact->status != 'subscribed') {
            $contact->sendDoubleOptinEmail();
        }

        add_action('updated_user_meta', function ($meta_id, $userId, $meta_key, $_meta_value) use ($contact) {
            if ($userId == $contact->user_id && ($meta_key == 'first_name' || $meta_key == 'last_name') && $_meta_value) {
                if ($contact->{$meta_key} != $_meta_value) {
                    fluentCrmDb()->table('fc_subscribers')
                        ->where('id', $contact->id)
                        ->update([
                            $meta_key => $_meta_value
                        ]);
                }
            }
        }, 10, 4);

    }

    public function addSubscribeCheckbox($buttonHtml)
    {

        $settings = (new AutoSubscribe())->getCommentSettings();

        /**
         * Determine the settings for the comment form subscribe feature in FluentCRM.
         *
         * This filter allows modification of the settings used for the comment form subscribe feature in FluentCRM.
         *
         * @param array $settings The current settings for the comment form subscribe feature.
         * @return array The modified settings for the comment form subscribe feature.
         * @since 2.7.0
         *
         */
        $settings = apply_filters('fluent_crm/comment_form_subscribe_settings', $settings);

        if (Arr::get($settings, 'status') != 'yes') {
            return $buttonHtml;
        }

        if (Arr::get($settings, 'show_only_new') == 'yes') {
            if ($userId = get_current_user_id()) {
                $user = get_user_by('ID', $userId);
                $contact = Subscriber::where('user_id', $userId)->orWhere('email', $user->user_email)->first();
                if ($contact && $contact->status == 'subscribed') {
                    return $buttonHtml;
                }
            }
        }

        $label = Arr::get($settings, 'checkbox_label');
        if (!$label) {
            $label = __('Subscribe to newsletter', 'fluent-crm');
        }

        $checkedTag = '';

        if (Arr::get($settings, 'auto_checked') == 'yes') {
            $checkedTag = 'checked="true"';
        }

        $html = '<p class="comment-form-fc-consent comment-form-cookies-consent"><input ' . $checkedTag . ' id="wp-comment-fc-consent" name="wp-comment-fc-consent" type="checkbox" value="yes"><label for="wp-comment-fc-consent">' . wp_kses_post($label) . '</label></p>';

        return $html . $buttonHtml;
    }

    public function handleCommentPost($commentId, $isApproved, $commentData)
    {
        // is this a spam comment?
        if ($isApproved === 'spam') {
            return false;
        }

        if (defined('WC_PLUGIN_FILE') && Arr::get($commentData, 'comment_type') == 'review') {
            do_action('fluentcrm_woo_review_comment_post', $commentId, $isApproved, $commentData);
        }

        $settings = (new AutoSubscribe())->getCommentSettings();
        if (Arr::get($settings, 'status') != 'yes') {
            return false;
        }

        $isChecked = Arr::get($_REQUEST, 'wp-comment-fc-consent') == 'yes';
        if (!$isChecked) {
            return false;
        }

        // A guest commenter cannot claim a registered user's email: the contact would link to that account.
        if (!Arr::get($commentData, 'user_id') && get_user_by('email', (string)Arr::get($commentData, 'comment_author_email'))) {
            return false;
        }

        $subscriberData = [
            'full_name'  => Arr::get($commentData, 'comment_author'),
            'email'      => Arr::get($commentData, 'comment_author_email'),
            'ip_address' => Arr::get($commentData, 'comment_author_IP')
        ];

        if ($userId = Arr::get($commentData, 'user_id')) {
            $subscriberData['user_id'] = $userId;
        }

        $subscriberData = array_filter($subscriberData);

        if ($listId = Arr::get($settings, 'target_list')) {
            $subscriberData['lists'] = [$listId];
        }

        if ($tags = Arr::get($settings, 'target_tags')) {
            $subscriberData['tags'] = $tags;
        }

        $isDoubleOptin = Arr::get($settings, 'double_optin') == 'yes';

        if ($isDoubleOptin) {
            $subscriberData['status'] = 'pending';
        }

        $contact = FunnelHelper::createOrUpdateContact($subscriberData);

        if (!$contact) {
            return false;
        }

        if (!$contact->country) {
            // CF-IPCountry, trusted only when the request transited Cloudflare
            $countryCode = Helper::getCfIpCountry();
            if ($countryCode) {
                $contact->country = $countryCode;
                $contact->save();
            }
        }


        if ($isDoubleOptin && $contact->status != 'subscribed') {
            $contact->sendDoubleOptinEmail();
        }

        return true;
    }

    public function syncUserUpdate($userId, $oldData, $newData = [])
    {
        $this->dropUnprovenLinkOnEmailChange($userId, $oldData);

        if (is_multisite() && is_network_admin()) {
            return false;
        }

        if (!empty($newData['user_pass'])) {
            $user = get_user_by('ID', $userId);
            (new Cleanup())->handleUserPasswordChanged($user);
        }

        if (!Helper::isUserSyncEnabled()) {
            return false;
        }

        // check if user email has been changed
        $user = get_user_by('ID', $userId);

        if ($user->user_email != $oldData->user_email) {
            // email has been changed
            // An unverified address must not pick a contact (Helper::isUserEmailVerified()).
            $oldSubscriber = Subscriber::where('user_id', $userId)->first();
            if (!$oldSubscriber && Helper::isUserEmailVerified($oldData)) {
                $oldSubscriber = Subscriber::where('email', $oldData->user_email)
                    ->availableToWpUser($userId)->first();
            }

            // An unconfirmed address must neither adopt a contact nor be written onto one,
            // or the real owner's later sign-ups would merge into this user's contact.
            if (Helper::isUnconfirmedSelfEmailChange($userId, $user->user_email)) {
                return false;
            }

            $updated = $this->applyVerifiedEmailChange($user, $oldSubscriber);
            if ($updated !== null) {
                return $updated;
            }
        }

        // we just have to change the first name and lastname
        $updateData = Helper::getWPMapUserInfo($user);

        unset($updateData['email']);

        if (!$updateData) {
            return false;
        }

        $updateData['updated_at'] = current_time('mysql');

        if (!Helper::isUserEmailVerified($user)) {
            unset($updateData['user_id']);
            return fluentCrmDb()->table('fc_subscribers')
                ->where('user_id', $user->ID)
                ->update($updateData);
        }

        return Subscriber::where('email', $user->user_email)
            ->availableToWpUser($user->ID)
            ->update($updateData);
    }

    /**
     * Unlink the contact a user holds only through an email they never proved, when they leave that email.
     *
     * An unproven registration links to the contact with its email (Cleanup::flagUnprovenRegistration()).
     * Without this, moving to another address would keep the link, open the contact to the user, and a
     * confirmed change would rewrite the contact to the new address. Runs with user syncing on or off,
     * and before the network-admin return in syncUserUpdate(): a change made there clears the flag as trusted.
     *
     * @param int $userId
     * @param \WP_User $oldData the user before the update
     */
    private function dropUnprovenLinkOnEmailChange($userId, $oldData)
    {
        $user = get_user_by('ID', $userId);
        if (!$user || !$oldData || strtolower($user->user_email) === strtolower($oldData->user_email)) {
            return;
        }

        if (Helper::isUserEmailVerified($oldData)) {
            return;
        }

        fluentCrmDb()->table('fc_subscribers')
            ->where('user_id', $userId)
            ->where('email', $oldData->user_email)
            ->update(['user_id' => null]);
    }

    /**
     * Point the user's contact at their current, verified email.
     *
     * A contact that already holds the address takes over the WP-user link; otherwise the user's
     * contact gets the new email and the email-changed hook fires. Shared by profile updates and
     * password resets, so callers must check the email is verified first.
     *
     * @param \WP_User $user
     * @param \FluentCrm\App\Models\Subscriber|null|false $oldSubscriber the user's contact before the change
     * @return int|null the update result after a rewrite; null when it only moved the link or had no
     *                  contact to rewrite, so the caller can still run the name-only update
     */
    public function applyVerifiedEmailChange($user, $oldSubscriber)
    {
        $newSubscriber = Subscriber::where('email', $user->user_email)->first();

        if ($newSubscriber) {
            // Claim the destination before releasing the old link. A competing holder stops the move.
            $destination = Subscriber::where('id', $newSubscriber->id)
                ->where('email', $user->user_email);
            $claimed = (clone $destination)->availableToWpUser($user->ID)->update([
                'user_id'    => $user->ID,
                'updated_at' => current_time('mysql')
            ]);
            if (!$claimed && !$destination->where('user_id', $user->ID)->exists()) {
                return 0;
            }

            if ($oldSubscriber && $oldSubscriber->id != $newSubscriber->id) {
                fluentCrmDb()->table('fc_subscribers')
                    ->where('id', $oldSubscriber->id)
                    ->where('user_id', $user->ID)
                    ->update(['user_id' => null]);
            }

            return null;
        }

        if (!$oldSubscriber) {
            return null;
        }

        $oldEmail = $oldSubscriber->email;

        $updateData = [
            'email'      => $user->user_email,
            'hash'       => md5($user->user_email),
            'updated_at' => current_time('mysql'),
            'user_id'    => $user->ID
        ];

        if ($user->first_name) {
            $updateData['first_name'] = $user->first_name;
        }

        if ($user->last_name) {
            $updateData['last_name'] = $user->last_name;
        }

        $updated = Subscriber::where('id', $oldSubscriber->id)
            ->where('email', $oldEmail)
            ->availableToWpUser($user->ID)
            ->update($updateData);

        // The guarded update bypasses model events.
        if ($updated) {
            do_action('fluent_crm/contact_email_changed', Subscriber::find($oldSubscriber->id), $oldEmail);
        }

        return $updated;
    }

    /**
     * Replay the contact sync that syncUserUpdate() skipped while a self-changed email was unconfirmed.
     *
     * Called only after a password reset has proved the address. The old address is not stored, so the
     * contact is found by its user link alone.
     *
     * @param \WP_User $user
     * @return int|null|false false when user syncing is off
     */
    public function syncProvenEmailChange($user)
    {
        if (!Helper::isUserSyncEnabled()) {
            return false;
        }

        $oldSubscriber = Subscriber::where('user_id', $user->ID)->first();

        return $this->applyVerifiedEmailChange($user, $oldSubscriber);
    }

    public function maybeDeleteContact($userId, $reassignId, $user)
    {
        if (is_multisite() && is_network_admin()) {
            return false;
        }

        if (!Helper::isContactDeleteOnUserDeleteEnabled()) {
            return false;
        }

        $subscriber = (new Cleanup())->contactForDeletedUser($userId, $user);

        if (!$subscriber) {
            return false;
        }

        return Helper::deleteContacts([$subscriber->id]);
    }

    public function syncWooAddressUpdate($userId, $addressType)
    {
        if ($addressType != 'billing') {
            return;
        }

        $customer = new \WC_Customer($userId);

        if (!$customer || !$customer->get_id()) {
            return;
        }

        $user = get_user_by('ID', $userId);
        if (Helper::isUserEmailVerified($user)) {
            $contact = Subscriber::where('email', $user->user_email)->first();
        } else {
            $contact = Subscriber::where('user_id', $userId)->first();
            if (!$contact) {
                return;
            }
        }

        $addressData = $customer->get_billing();

        $updateData = [
            'user_id'        => $userId,
            'address_line_1' => $addressData['address_1'],
            'address_line_2' => $addressData['address_2'],
            'city'           => $addressData['city'],
            'state'          => $addressData['state'],
            'country'        => $addressData['country'],
            'postal_code'    => $addressData['postcode']
        ];

        if ($contact) {
            $contact->fill($updateData);
            $dirty = $contact->getDirty();
            if ($dirty) {
                fluentCrmDb()->table('fc_subscribers')
                    ->where('id', $contact->id)
                    ->update($dirty);
                $contact = Subscriber::find($contact->id);
                do_action('fluent_crm/contact_updated', $contact, $dirty);
            }
        } else {
            FluentCrmApi('contacts')->createOrUpdate($updateData);
        }
    }

    public function maybeAddCountryToProfile($userLogin, $wpUser)
    {
        // CF-IPCountry, trusted only when the request transited Cloudflare
        $countryCode = Helper::getCfIpCountry();

        if (!$countryCode) {
            return;
        }

        if (!Helper::isUserEmailVerified($wpUser)) {
            return;
        }

        $contact = Subscriber::where('email', $wpUser->user_email)->first();
        if (!$contact || $contact->country) {
            return;
        }

        $updateData = [
            'country' => $countryCode
        ];

        if (empty($contact->user_id) || (int) $contact->user_id === (int) $wpUser->ID) {
            $updateData['user_id'] = $wpUser->ID;
        }

        fluentCrmDb()->table('fc_subscribers')
            ->where('id', $contact->id)
            ->update($updateData);
    }

}
