<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class RiskAssessment extends Model
{
    use HasUuids;

    protected $fillable = [
        'exception_request_id',
        'privilege_type_score', 'environment_score', 'data_sensitivity_score',
        'duration_score', 'vendor_score', 'total_score', 'risk_level',
        'manual_override', 'override_justification', 'overridden_by',
    ];

    protected $casts = [
        'manual_override' => 'boolean',
    ];

    public function exceptionRequest()
    {
        return $this->belongsTo(ExceptionRequest::class);
    }

    public function calculateTotal(): int
    {
        return $this->privilege_type_score
             + $this->environment_score
             + $this->data_sensitivity_score
             + $this->duration_score
             + $this->vendor_score;
    }

    public static function deriveLevelFromScore(int $score): string
    {
        return match (true) {
            $score <= 25 => 'low',
            $score <= 50 => 'medium',
            $score <= 75 => 'high',
            default      => 'critical',
        };
    }
}
