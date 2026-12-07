<?php

namespace App\Models;

use App\Models\Concerns\HasTenancy;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Attachment extends Model
{
    use HasUuids, HasTenancy, SoftDeletes;

    protected $fillable = [
        'tenant_id', 'exception_request_id', 'uploaded_by',
        'filename', 'disk_path', 'mime_type', 'size_bytes', 'purpose', 'is_private',
    ];

    protected $casts = [
        'is_private' => 'boolean',
    ];

    const PURPOSES = ['evidence', 'justification', 'closure', 'control_proof'];

    public function exceptionRequest()
    {
        return $this->belongsTo(ExceptionRequest::class);
    }

    public function uploader()
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
