<?php

namespace App\Services;

use App\Models\AssetCategory;
use App\Models\OperatorAuthorization;
use App\Models\RosterShift;
use App\Models\User;
use App\Support\Role;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * F05: Manage operator category authorizations and non-overlapping roster shifts.
 */
class OperatorService
{
    public const MANAGE_ROLES = [
        Role::SUPERVISOR,
        Role::ADMINISTRATOR,
    ];

    public function __construct(private AuditChainService $audit)
    {
    }

    public function grantAuthorization(
        User $actor,
        User $operator,
        AssetCategory $category,
        CarbonInterface $validFrom,
        CarbonInterface $validTo,
    ): OperatorAuthorization {
        Role::require($actor, 'manage operator authorizations', ...self::MANAGE_ROLES);

        $from = Carbon::instance($validFrom);
        $to = Carbon::instance($validTo);

        if ($to->lt($from)) {
            throw ValidationException::withMessages([
                'valid_to' => 'Authorization end must be on or after the start time.',
            ]);
        }

        return DB::transaction(function () use ($actor, $operator, $category, $from, $to) {
            User::query()->whereKey($operator->getKey())->lockForUpdate()->firstOrFail();

            $duplicate = OperatorAuthorization::query()
                ->where('user_id', $operator->getKey())
                ->where('asset_category_id', $category->getKey())
                ->where('valid_from', '<=', $to)
                ->where('valid_to', '>=', $from)
                ->exists();

            if ($duplicate) {
                throw ValidationException::withMessages([
                    'asset_category_id' => "{$operator->name} already has an overlapping authorization for {$category->name}.",
                ]);
            }

            $authorization = OperatorAuthorization::create([
                'user_id' => $operator->getKey(),
                'asset_category_id' => $category->getKey(),
                'valid_from' => $from,
                'valid_to' => $to,
            ]);

            $this->audit->append('operator.authorization_granted', [
                'authorization_id' => (int) $authorization->getKey(),
                'operator_id' => (int) $operator->getKey(),
                'asset_category_id' => (int) $category->getKey(),
                'valid_from' => $from->toIso8601String(),
                'valid_to' => $to->toIso8601String(),
            ], $actor, $authorization);

            return $authorization;
        });
    }

    public function revokeAuthorization(User $actor, OperatorAuthorization $authorization): void
    {
        Role::require($actor, 'manage operator authorizations', ...self::MANAGE_ROLES);

        DB::transaction(function () use ($actor, $authorization) {
            $locked = OperatorAuthorization::query()->whereKey($authorization->getKey())->lockForUpdate()->firstOrFail();
            $payload = [
                'authorization_id' => (int) $locked->getKey(),
                'operator_id' => (int) $locked->user_id,
                'asset_category_id' => (int) $locked->asset_category_id,
            ];
            $locked->delete();

            $this->audit->append('operator.authorization_revoked', $payload, $actor, $locked);
        });
    }

    /**
     * Roster shifts are half-open [start_time, end_time), so adjacent shifts do not overlap.
     */
    public function addShift(
        User $actor,
        User $operator,
        CarbonInterface $startTime,
        CarbonInterface $endTime,
    ): RosterShift {
        Role::require($actor, 'manage roster shifts', ...self::MANAGE_ROLES);

        $start = Carbon::instance($startTime);
        $end = Carbon::instance($endTime);

        if ($end->lte($start)) {
            throw ValidationException::withMessages([
                'end_time' => 'Shift end time must be after the start time.',
            ]);
        }

        return DB::transaction(function () use ($actor, $operator, $start, $end) {
            // Lock the user row to prevent concurrent overlapping shift inserts.
            User::query()->whereKey($operator->getKey())->lockForUpdate()->firstOrFail();

            $overlapping = RosterShift::query()
                ->where('user_id', $operator->getKey())
                ->where('start_time', '<', $end)
                ->where('end_time', '>', $start)
                ->first();

            if ($overlapping !== null) {
                throw ValidationException::withMessages([
                    'start_time' => sprintf(
                        'Shift overlaps with existing shift #%d (%s – %s) for %s.',
                        $overlapping->getKey(),
                        $overlapping->start_time->format('M d, Y H:i'),
                        $overlapping->end_time->format('M d, Y H:i'),
                        $operator->name,
                    ),
                ]);
            }

            $shift = RosterShift::create([
                'user_id' => $operator->getKey(),
                'start_time' => $start,
                'end_time' => $end,
            ]);

            $this->audit->append('operator.shift_added', [
                'shift_id' => (int) $shift->getKey(),
                'operator_id' => (int) $operator->getKey(),
                'start_time' => $start->toIso8601String(),
                'end_time' => $end->toIso8601String(),
            ], $actor, $shift);

            return $shift;
        });
    }

    public function removeShift(User $actor, RosterShift $shift): void
    {
        Role::require($actor, 'manage roster shifts', ...self::MANAGE_ROLES);

        DB::transaction(function () use ($actor, $shift) {
            $locked = RosterShift::query()->whereKey($shift->getKey())->lockForUpdate()->firstOrFail();
            $payload = [
                'shift_id' => (int) $locked->getKey(),
                'operator_id' => (int) $locked->user_id,
                'start_time' => $locked->start_time->toIso8601String(),
                'end_time' => $locked->end_time->toIso8601String(),
            ];
            $locked->delete();

            $this->audit->append('operator.shift_removed', $payload, $actor, $locked);
        });
    }
}
