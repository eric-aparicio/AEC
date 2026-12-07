<?php

namespace App\Models;

use App\Models\Concerns\HasTenancy;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class NotificationLog extends Model
{
    use HasUuids, HasTenancy;

    protected $fillable = [
        'tenant_id', 'exception_request_id', 'recipient_id', 'channel',
        'event_type', 'subject', 'status', 'sent_at', 'error_message',
    ];

    protected $casts = [
        'sent_at' => 'datetime',
    ];
}
