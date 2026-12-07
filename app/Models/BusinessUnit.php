<?php

namespace App\Models;

use App\Models\Concerns\HasTenancy;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class BusinessUnit extends Model
{
    use HasUuids, HasTenancy;

    protected $fillable = ['tenant_id', 'name', 'code', 'head_user_id'];

    public function head()
    {
        return $this->belongsTo(User::class, 'head_user_id');
    }

    public function exceptionRequests()
    {
        return $this->hasMany(ExceptionRequest::class);
    }
}
