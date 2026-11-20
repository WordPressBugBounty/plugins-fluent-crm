<?php

namespace FluentCrm\App\Models;

/**
 * Audit Log Model - read side of fc_audit_logs.
 *
 * Rows are written by \FluentCrm\App\Services\Audit::log() with $wpdb directly, so this
 * model never boots on the write path. Rows are append-only: no updated_at.
 *
 * @package FluentCrm\App\Models
 */
class AuditLog extends Model
{
    protected $table = 'fc_audit_logs';

    protected $guarded = ['id'];

    public $timestamps = false;

    protected $casts = [
        'data'      => 'array',
        'severity'  => 'integer',
        'user_id'   => 'integer',
        'object_id' => 'integer',
    ];
}
