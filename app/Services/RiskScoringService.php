<?php

namespace App\Services;

use App\Models\ExceptionRequest;
use App\Models\RiskAssessment;

/**
 * Risk Scoring Service
 *
 * Calculates the risk score (0-100) for an exception request
 * based on five dimensions defined in the spec.
 *
 * Scoring matrix:
 * - Privilege Type (0-25): based on account type and access scope
 * - Environment    (0-25): prod=25, pre=15, qa=5, dev=0
 * - Data Sensitivity(0-25): PHI/financial=25, PII=20, internal=10, public=0
 * - Duration       (0-15): >90d=15, 30-90d=10, 7-30d=5, <7d=0
 * - Vendor         (0-10): external vendor adds 10 points
 */
class RiskScoringService
{
    public function calculate(ExceptionRequest $exception): RiskAssessment
    {
        $privScore  = $this->scorePrivilegeType($exception->type);
        $envScore   = $this->scoreEnvironment((string) $exception->environment);
        $dataScore  = $this->scoreDataSensitivity($exception->asset);
        $durScore   = $this->scoreDuration((int) $exception->duration_days);
        $vendorScore= $exception->vendor_id ? 10 : 0;

        $total      = $privScore + $envScore + $dataScore + $durScore + $vendorScore;
        $riskLevel  = RiskAssessment::deriveLevelFromScore($total);

        /** @var RiskAssessment $assessment */
        $assessment = RiskAssessment::updateOrCreate(
            ['exception_request_id' => $exception->id],
            [
                'privilege_type_score'   => $privScore,
                'environment_score'      => $envScore,
                'data_sensitivity_score' => $dataScore,
                'duration_score'         => $durScore,
                'vendor_score'           => $vendorScore,
                'total_score'            => $total,
                'risk_level'             => $riskLevel,
            ]
        );

        // Update the denormalized risk_score on the exception itself
        $exception->update([
            'risk_score'  => $total,
            'criticality' => $riskLevel,
        ]);

        return $assessment;
    }

    protected function scorePrivilegeType(string $type): int
    {
        return match ($type) {
            ExceptionRequest::TYPE_BREAK_GLASS      => 25,
            ExceptionRequest::TYPE_ACCESS_ELEVATION => 20,
            ExceptionRequest::TYPE_SOD_EXCEPTION    => 20,
            ExceptionRequest::TYPE_VENDOR_ACCESS    => 15,
            ExceptionRequest::TYPE_MFA_EXCEPTION    => 15,
            ExceptionRequest::TYPE_SHADOW_IT        => 10,
            ExceptionRequest::TYPE_LEGACY_SYSTEM    => 5,
            default                                 => 5,
        };
    }

    protected function scoreEnvironment(string $env): int
    {
        return match ($env) {
            'prod' => 25,
            'pre'  => 15,
            'qa'   => 5,
            'dev'  => 0,
            default=> 10,
        };
    }

    protected function scoreDataSensitivity(?object $asset): int
    {
        if (!$asset) {
            return 10; // default: unknown = moderate
        }

        $attrs = $asset->attributes ?? [];
        $dataClass = $attrs['data_classification'] ?? 'internal';

        return match ($dataClass) {
            'phi', 'financial' => 25,
            'pii'              => 20,
            'confidential'     => 15,
            'internal'         => 10,
            'public'           => 0,
            default            => 10,
        };
    }

    protected function scoreDuration(int $durationDays): int
    {
        return match (true) {
            $durationDays > 90 => 15,
            $durationDays > 30 => 10,
            $durationDays > 7  => 5,
            default            => 0,
        };
    }
}
