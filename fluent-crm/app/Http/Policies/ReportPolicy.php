<?php

namespace FluentCrm\App\Http\Policies;

use FluentCrm\App\Services\AjaxOptionPermissions;
use FluentCrm\Framework\Http\Request\Request;

/**
 *  ReportPolicy - REST API Permission Policy
 *
 * @package FluentCrm\App\Http
 *
 * @version 1.0.0
 */

class ReportPolicy extends BasePolicy
{
    /**
     * Check user permission for any method
     * @param  \FluentCrm\Framework\Http\Request\Request $request
     * @return Boolean
     */
    public function verifyRequest(Request $request)
    {
        return $this->currentUserCan('fcrm_view_dashboard');
    }

    public function getEmails(Request $request)
    {
        return $this->currentUserCan('fcrm_read_emails');
    }

    public function deleteEmails(Request $request)
    {
        return $this->currentUserCan('fcrm_manage_email_delete');
    }

    /**
     * The requested option key decides the data source, so it decides the permission.
     * Dashboard access alone opens no key; see AjaxOptionPermissions for the map.
     *
     * @param \FluentCrm\Framework\Http\Request\Request $request
     * @return bool
     */
    public function getAjaxOptions(Request $request)
    {
        // Read the key exactly as OptionsController::getAjaxOptions does.
        return AjaxOptionPermissions::currentUserCanUse(
            AjaxOptionPermissions::forOptionKey($request->getSafe('option_key'))
        );
    }

    /**
     * The requested provider decides the data source, so it decides the permission.
     *
     * @param \FluentCrm\Framework\Http\Request\Request $request
     * @return bool
     */
    public function getCascadeSelections(Request $request)
    {
        // Read the provider exactly as OptionsController::getCascadeSelections does.
        return AjaxOptionPermissions::currentUserCanUse(
            AjaxOptionPermissions::forCascadeProvider($request->get('provider'))
        );
    }
}
