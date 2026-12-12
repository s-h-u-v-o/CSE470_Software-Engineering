<?php

namespace App\Services;

use App\Models\Asset;
use App\Models\OperatorAuthorization;
use App\Models\RosterShift;
use App\Models\User;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Derives staffing readiness and service availability for F09.
 *
 * Staffing is never stored on the asset. It is calculated from two
 * time-bounded records: a valid category authorization and a covering
 * roster shift. Service availability is the conjunction of technical
 * readiness and staffing readiness, so a staffing gap can never mask or
 * override a technical block.
 */
class StaffingService
{
    public const STATE_STAFFED = 'staffed';

    public const STATE_NO_AUTHORIZATION = 'no_authorization';

    public const STATE_AUTHORIZATION_INACTIVE = 'authorization_inactive';

    public const STATE_NO_ROSTER_SHIFT = 'no_roster_shift';

    public const AVAILABILITY_AVAILABLE = 'available';

    public const AVAILABILITY_TECHNICALLY_BLOCKED = 'technically_blocked';

    public const AVAILABILITY_UNSTAFFED = 'unstaffed';

    public const UNSTAFFED_LABEL = 'No qualified operator rostered';

    private ReadinessService $readiness;

    /**
     * The optional dependency keeps the service easy to instantiate in
     * isolation, while normal application usage resolves it from the container.
     */
    public function __construct(?ReadinessService $readiness = null)
    {
        $this->readiness = $readiness ?? app(ReadinessService::class);
    }

    /**
     * Backwards-compatible boolean helper.
     */
    public function isStaffed(Asset $asset, ?DateTimeInterface $time = null): bool
    {
        return $this->statusFor($asset, $time)['staffed'];
    }

    /**
     * Report staffing readiness and the reason it did or did not pass.
     *
     * Authorizations are inclusive of both validity boundaries. Roster shifts
     * are half-open [start_time, end_time), so adjacent shifts do not overlap
     * at the exact handover instant.
     */
    public function statusFor(Asset $asset, ?DateTimeInterface $at = null): array
    {
        $at = $this->evaluationTime($at);

        $authorizations = OperatorAuthorization::query()
            ->with('user')
            ->where('asset_category_id', $asset->asset_category_id)
            ->get();

        $validAuthorizations = $authorizations->filter(
            fn (OperatorAuthorization $authorization) => $this->authorizationIsValidAt($authorization, $at)
        );

        $authorizedOperators = $validAuthorizations
            ->pluck('user')
            ->filter()
            ->unique('id')
            ->values();

        if ($validAuthorizations->isEmpty()) {
            return $this->staffingResult(
                $asset,
                $at,
                $authorizations->isEmpty()
                    ? self::STATE_NO_AUTHORIZATION
                    : self::STATE_AUTHORIZATION_INACTIVE,
                $authorizedOperators,
                collect()
            );
        }

        $authorizedUserIds = $validAuthorizations->pluck('user_id')->unique()->values();

        $rosteredUserIds = RosterShift::query()
            ->whereIn('user_id', $authorizedUserIds)
            ->where('start_time', '<=', $at)
            ->where('end_time', '>', $at)
            ->pluck('user_id')
            ->unique();

        $rosteredOperators = $authorizedOperators
            ->whereIn('id', $rosteredUserIds)
            ->values();

        return $this->staffingResult(
            $asset,
            $at,
            $rosteredOperators->isNotEmpty() ? self::STATE_STAFFED : self::STATE_NO_ROSTER_SHIFT,
            $authorizedOperators,
            $rosteredOperators
        );
    }

    /**
     * Combine technical readiness and staffing readiness.
     *
     * The technical result is evaluated first. When it fails, its blocker is
     * the primary service blocker regardless of operator coverage.
     */
    public function availabilityFor(Asset $asset, ?DateTimeInterface $at = null): array
    {
        $at = $this->evaluationTime($at);
        $technical = $this->readiness->for($asset, $at);
        $staffing = $this->statusFor($asset, $at);

        if (! $technical['technically_ready']) {
            $state = self::AVAILABILITY_TECHNICALLY_BLOCKED;
            $label = $this->technicalLabel($technical['state']);
            $blocker = $technical['blocker'];
        } elseif (! $staffing['staffed']) {
            $state = self::AVAILABILITY_UNSTAFFED;
            $label = self::UNSTAFFED_LABEL;
            $blocker = self::UNSTAFFED_LABEL;
        } else {
            $state = self::AVAILABILITY_AVAILABLE;
            $label = 'Service available';
            $blocker = null;
        }

        return [
            'service_available' => $technical['technically_ready'] && $staffing['staffed'],
            'state' => $state,
            'label' => $label,
            'blocker' => $blocker,
            'blocked_by_staffing' => $state === self::AVAILABILITY_UNSTAFFED,
            'technical_label' => $this->technicalLabel($technical['state']),
            'technical' => $technical,
            'staffing' => $staffing,
            'as_of' => $at->copy(),
        ];
    }

    private function authorizationIsValidAt(OperatorAuthorization $authorization, Carbon $at): bool
    {
        return $authorization->valid_from->lte($at)
            && $authorization->valid_to->gte($at);
    }

    private function evaluationTime(?DateTimeInterface $at): Carbon
    {
        return $at === null ? now() : Carbon::instance($at);
    }

    /**
     * @param  Collection<int, User>  $authorizedOperators
     * @param  Collection<int, User>  $rosteredOperators
     */
    private function staffingResult(
        Asset $asset,
        Carbon $at,
        string $state,
        Collection $authorizedOperators,
        Collection $rosteredOperators
    ): array {
        $staffed = $state === self::STATE_STAFFED;

        return [
            'asset_id' => $asset->id,
            'staffed' => $staffed,
            'state' => $state,
            'label' => $staffed ? 'Qualified operator on duty' : self::UNSTAFFED_LABEL,
            'blocker' => $staffed ? null : self::UNSTAFFED_LABEL,
            'detail' => $staffed ? null : $this->staffingDetail($state, $at),
            'authorized_operators' => $authorizedOperators,
            'rostered_operators' => $rosteredOperators,
            'as_of' => $at->copy(),
        ];
    }

    private function staffingDetail(string $state, Carbon $at): string
    {
        return match ($state) {
            self::STATE_NO_AUTHORIZATION => 'No operator holds an authorization for this asset category.',
            self::STATE_AUTHORIZATION_INACTIVE => 'Authorization records exist, but none is valid at '
                .$at->toDateTimeString().'.',
            self::STATE_NO_ROSTER_SHIFT => 'A valid authorization exists, but no roster shift covers '
                .$at->toDateTimeString().'.',
            default => self::UNSTAFFED_LABEL.'.',
        };
    }

    private function technicalLabel(string $state): string
    {
        return match ($state) {
            'quarantined' => 'Quarantined',
            'blocked_by_ticket' => 'Blocked by ticket',
            'out_of_service' => 'Out of service',
            'not_ready' => 'Not ready',
            'technically_ready' => 'Technically ready',
            default => ucfirst(str_replace('_', ' ', $state)),
        };
    }
}
