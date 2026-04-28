<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class CompensatingControl extends Model
{
    use HasUuids;

    protected $fillable = [
        'exception_request_id', 'description', 'type', 'owner_id',
        'status', 'verified_at', 'verified_by', 'evidence_attachment_id',
    ];

    protected $casts = [
        'verified_at' => 'datetime',
    ];

    public function exceptionRequest()
    {
        return $this->belongsTo(ExceptionRequest::class);
    }
}
