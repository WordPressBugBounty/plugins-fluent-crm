<?php

namespace FluentCrm\App\Api\Classes;

defined('ABSPATH') || exit;

use FluentCrm\App\Models\CustomContactField;
use FluentCrm\App\Models\Subscriber;
use FluentCrm\App\Models\SubscriberMeta;
use FluentCrm\App\Services\ContactsQuery;
use FluentCrm\App\Services\Helper;
use FluentCrm\Framework\Support\Arr;

/**
 * Contacts Class - PHP APi Wrapper
 *
 * Contacts API Wrapper Class that can be used as <code>FluentCrmApi('contacts')</code> to get the class instance
 *
 * @package FluentCrm\App\Api\Classes
 * @namespace FluentCrm\App\Api\Classes
 *
 * @version 1.0.0
 */
class Contacts
{
    private $instance = null;

    private $allowedInstanceMethods = [
        'all',
        'get',
        'find',
        'first',
        'paginate'
    ];

    public function __construct(Subscriber $instance)
    {
        $this->instance = $instance;
    }

    /**
     * Get Contact by contact id or email
     *
     * Use:
     * <code>FluentCrmApi('contacts')->getContact($idOrEmail);</code>
     *
     * @param int|string $idOrEmail Contact ID or Email
     * @return false|Subscriber Model of the subscriber
     */
    public function getContact($idOrEmail)
    {
        if (is_numeric($idOrEmail)) {
            return Subscriber::where('id', $idOrEmail)->first();
        } else if (is_string($idOrEmail)) {
            return Subscriber::where('email', $idOrEmail)->first();
        }
        return false;
    }

    /**
     * Get Contact by user id or Email
     *
     * Use:
     * <code>FluentCrmApi('contacts')->getContactByUserRef($userIdOrEmail);</code>
     *
     * @param int|string $userIdOrEmail User ID or Email
     * @return false|Subscriber Model of the subscriber
     */
    public function getContactByUserRef($userIdOrEmail)
    {
        $userIdFallback = false;
        if (is_numeric($userIdOrEmail)) {
            $subscriber = Subscriber::where('user_id', $userIdOrEmail)->first();
            if ($subscriber) {
                return $subscriber;
            }

            $user = get_user_by('ID', $userIdOrEmail);
            if (!Helper::isUserEmailVerified($user)) {
                return false;
            }
            $userIdFallback = $user->ID;
            $userIdOrEmail = $user->user_email;
        }

        $contact = false;

        if (is_string($userIdOrEmail)) {
            $query = Subscriber::where('email', $userIdOrEmail);
            if ($userIdFallback) {
                $query->availableToWpUser($userIdFallback);
            }
            $contact = $query->first();
            if ($contact && $userIdFallback && (int)$contact->user_id !== (int)$userIdFallback) {
                Subscriber::where('id', $contact->id)->where('email', $userIdOrEmail)
                    ->availableToWpUser($userIdFallback)->update(['user_id' => $userIdFallback]);
                $contact = Subscriber::where('id', $contact->id)->where('email', $userIdOrEmail)
                    ->where('user_id', $userIdFallback)->first();
            }
        }

        return $contact;
    }

    /**
     * Get Contact by contact id
     *
     * @param int $userId User ID
     * @return false|Subscriber Model of the subscriber
     */
    public function getContactByUserId($userId)
    {
        return Subscriber::where('user_id', $userId)->first();
    }


    /**
     * Create or Update Contact
     *
     * Usage:
     *
     * <code>FluentCrmApi('contacts')->createOrUpdateContact($data, $forceUpdate, $deleteOtherValues, $sync)</code>;
     *
     * @param array $data contact data to add or update
     * @param bool $forceUpdate if true, will update the contact status forcefully
     * @param bool $deleteOtherValues if true, will delete all custom fields data and add the new one
     * @param bool $sync no use case yet
     * @return false|Subscriber
     */
    public function createOrUpdate($data, $forceUpdate = false, $deleteOtherValues = false, $sync = false)
    {
        if (empty($data['email']) || !is_email($data['email'])) {
            return false;
        }

        // $forceUpdate comes from the caller only; never enable it implicitly, or suppressed contacts get resurrected.

        if (!isset($data['custom_values'])) {
            $customFieldKeys = [];
            $customFields = (new CustomContactField)->getGlobalFields()['fields'];
            foreach ($customFields as $field) {
                $customFieldKeys[] = $field['slug'];
            }
            if ($customFieldKeys) {
                $customFieldsData = Arr::only($data, $customFieldKeys);
                $customFieldsData = array_filter($customFieldsData);
                if ($customFields) {
                    $data['custom_values'] = (new CustomContactField)->formatCustomFieldValues($customFieldsData);
                }
            }
        }

        return $this->instance->updateOrCreate($data, $forceUpdate, $deleteOtherValues, $sync);
    }


    /**
     * Get The current logged in contact
     *
     * Use
     * <pre>FluentCrmApi('contacts')->getCurrentContact()</pre>
     *
     * @return false|Subscriber
     */
    public function getCurrentContact($cached = true, $useSecureCookie = false)
    {
        static $currentContact;

        if ($cached && $currentContact) {
            return $currentContact;
        }

        $userId = get_current_user_id();
        if ($userId) {
            $user = get_user_by('ID', $userId);
            // User meta is already cached for the logged-in user, so a user with no flag pays nothing more here.
            $isFlagged = (bool)get_user_meta($user->ID, '_fcrm_unverified_email', true);

            // The email-click cookie of the contact with the user's own email proves a flagged address.
            if ($isFlagged && !empty($_COOKIE['fc_hash_secure']) && !Helper::isUserEmailVerified($user) && Helper::hasSecureCookieForEmail($user->user_email)) {
                (new \FluentCrm\App\Hooks\Handlers\Cleanup())->clearUnverifiedEmail($user);
                // A failed contact sync puts the flag back.
                $isFlagged = (bool)get_user_meta($user->ID, '_fcrm_unverified_email', true);
                if (!$isFlagged) {
                    \FluentCrm\App\Hooks\Handlers\Cleanup::announceUserEmailVerified($user->ID, $user->user_email, 'email_cookie');
                }
            }

            $currentContact = $this->instance->where('user_id', $user->ID)->first();
            // A link that rests on an unproven email serves automations only; the user cannot read through it.
            if ($isFlagged && $currentContact && Helper::isUnverifiedEmailLink($user->ID, $currentContact->email)) {
                $currentContact = null;
            }
            if (!$currentContact && Helper::isUserEmailVerified($user)) {
                $currentContact = $this->instance->where('email', $user->user_email)
                    ->availableToWpUser($user->ID)->first();
            }
        }

        if (!$currentContact && $useSecureCookie) {
            $currentContact = $this->getContactBySecureHash(\FluentCrm\Framework\Support\Arr::get($_COOKIE, 'fc_hash_secure'));
        }

        return $currentContact;
    }

    public function getContactBySecureHash($hash)
    {
        if (!$hash) {
            return null;
        }

        $secureMeta = SubscriberMeta::where('value', $hash)->where('key', '_secure_hash')
            ->first();

        if ($secureMeta) {
            return $this->instance->where('id', $secureMeta->subscriber_id)->first();
        }

        return null;
    }

    public function getContactByManagedSecureHash($hash)
    {
        if (!$hash) {
            return null;
        }

        $secureMeta = SubscriberMeta::where('value', $hash)->where('key', '_secure_managed_hash')
            ->first();

        if ($secureMeta) {
            return $this->instance->where('id', $secureMeta->subscriber_id)->first();
        }

        return null;
    }

    /**
     * To Contact's Advanced Query Class
     * Use
     * <pre>FluentCrmApi('contacts')->query($args)</pre>
     * @param $args array
     * @return \FluentCrm\App\Services\ContactsQuery
     */
    public function query($args)
    {
        return new ContactsQuery($args);
    }

    /**
     * @return \FluentCrm\App\Models\Subscriber
     */
    public function getInstance()
    {
        return $this->instance;
    }

    public function getCustomFields($types = [], $byOptions = false)
    {
        $customFields = fluentcrm_get_custom_contact_fields();

        if ($types) {
            $customFields = array_filter($customFields, function ($field) use ($types) {
                return in_array($field['type'], $types);
            });
        }

        if ($byOptions) {
            $formatted = [];
            foreach ($customFields as $field) {
                $formatted[] = [
                    'id'    => $field['slug'],
                    'title' => $field['label']
                ];
            }
            return $formatted;
        }

        return $customFields;
    }

    public function __call($method, $params)
    {
        if (in_array($method, $this->allowedInstanceMethods)) {
            return call_user_func_array([$this->instance, $method], $params);
        }

        throw new \Exception(sprintf('Method %s does not exist.', esc_html($method)));
    }
}
