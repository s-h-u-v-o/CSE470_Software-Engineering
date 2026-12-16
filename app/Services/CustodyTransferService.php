<?php

namespace App\Services;

use App\Models\Asset;
use App\Models\CustodyTransfer;
use App\Models\User;
use App\Support\RetriesLockConflicts;
use App\Support\Role;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CustodyTransferService
{
    use RetriesLockConflicts;

    public function __construct(private AuditChainService $audit)
    {
    }

    public function initiate(Asset $asset, User $from, User $to, User $actor, ?string $notes = null): CustodyTransfer
    {
        Role::require($actor, 'initiate custody transfers', Role::STORE_KEEPER, Role::ADMINISTRATOR);

        if ((int) $from->id === (int) $to->id) {
            throw ValidationException::withMessages([
                'to_user_id' => 'The receiver must be a different person from the sender.',
            ]);
        }

        return $this->retryOnLockConflict(fn () => DB::transaction(function () use ($asset, $from, $to, $actor, $notes) {
            $lockedAsset = Asset::query()->whereKey($asset->id)->lockForUpdate()->firstOrFail();

            if ($lockedAsset->lifecycle_state === 'retired') {
                throw ValidationException::withMessages([
                    'asset_id' => 'A retired asset cannot be transferred.',
                ]);
            }

            if ($lockedAsset->custodian_id !== null && (int) $lockedAsset->custodian_id !== (int) $from->id) {
                throw ValidationException::withMessages([
                    'from_user_id' => 'The sender must be the asset\'s current custodian.',
                ]);
            }

            if (CustodyTransfer::query()
                ->where('asset_id', $lockedAsset->id)
                ->where('status', CustodyTransfer::STATUS_PENDING)
                ->exists()) {
                throw ValidationException::withMessages([
                    'asset_id' => 'This asset already has a pending custody transfer.',
                ]);
            }

            $transfer = CustodyTransfer::create([
                'asset_id' => $lockedAsset->id,
                'from_user_id' => $from->id,
                'to_user_id' => $to->id,
                'created_by' => $actor->id,
                'status' => CustodyTransfer::STATUS_PENDING,
                'notes' => filled($notes) ? trim($notes) : null,
            ]);

            $this->audit->append('custody_transfer.initiated', [
                'asset_id' => (int) $lockedAsset->id,
                'from_user_id' => (int) $from->id,
                'to_user_id' => (int) $to->id,
                'status' => CustodyTransfer::STATUS_PENDING,
            ], $actor, $transfer);

            return $transfer;
        }));
    }

    public function confirmSender(CustodyTransfer $transfer, User $actor): CustodyTransfer
    {
        return $this->retryOnLockConflict(fn () => DB::transaction(function () use ($transfer, $actor) {
            $lockedAsset = Asset::query()->whereKey($transfer->asset_id)->lockForUpdate()->firstOrFail();
            $locked = CustodyTransfer::query()->whereKey($transfer->id)->lockForUpdate()->firstOrFail();

            $this->assertPending($locked);
            $this->assertDifferentParties($locked);

            if ((int) $locked->from_user_id !== (int) $actor->id) {
                throw new AuthorizationException('Only the designated sender can confirm this custody transfer.');
            }

            if ($locked->sender_confirmed_at !== null) {
                throw ValidationException::withMessages([
                    'sender' => 'The sender has already confirmed this transfer.',
                ]);
            }

            $now = now();
            $locked->sender_confirmed_at = $now;
            $completed = $locked->receiver_confirmed_at !== null;

            if ($completed) {
                $locked->status = CustodyTransfer::STATUS_COMPLETED;
                $locked->completed_at = $now;
            }

            $locked->save();

            if ($completed) {
                $lockedAsset->custodian_id = $locked->to_user_id;
                $lockedAsset->save();
            }

            $this->audit->append('custody_transfer.sender_confirmed', [
                'asset_id' => (int) $locked->asset_id,
                'from_user_id' => (int) $locked->from_user_id,
                'to_user_id' => (int) $locked->to_user_id,
                'completed' => $completed,
                'status' => $locked->status,
            ], $actor, $locked);

            if ($completed) {
                $this->audit->append('custody_transfer.completed', [
                    'asset_id' => (int) $locked->asset_id,
                    'from_user_id' => (int) $locked->from_user_id,
                    'to_user_id' => (int) $locked->to_user_id,
                    'sender_confirmed_at' => $locked->sender_confirmed_at?->toIso8601String(),
                    'receiver_confirmed_at' => $locked->receiver_confirmed_at?->toIso8601String(),
                    'completed_at' => $locked->completed_at?->toIso8601String(),
                ], $actor, $locked);
            }

            return $locked->refresh();
        }));
    }

    public function confirmReceiver(CustodyTransfer $transfer, User $actor): CustodyTransfer
    {
        return $this->retryOnLockConflict(fn () => DB::transaction(function () use ($transfer, $actor) {
            $lockedAsset = Asset::query()->whereKey($transfer->asset_id)->lockForUpdate()->firstOrFail();
            $locked = CustodyTransfer::query()->whereKey($transfer->id)->lockForUpdate()->firstOrFail();

            $this->assertPending($locked);
            $this->assertDifferentParties($locked);

            if ((int) $locked->to_user_id !== (int) $actor->id) {
                throw new AuthorizationException('Only the designated receiver can confirm this custody transfer.');
            }

            if ($locked->receiver_confirmed_at !== null) {
                throw ValidationException::withMessages([
                    'receiver' => 'The receiver has already confirmed this transfer.',
                ]);
            }

            $now = now();
            $locked->receiver_confirmed_at = $now;
            $completed = $locked->sender_confirmed_at !== null;

            if ($completed) {
                $locked->status = CustodyTransfer::STATUS_COMPLETED;
                $locked->completed_at = $now;
            }

            $locked->save();

            if ($completed) {
                $lockedAsset->custodian_id = $locked->to_user_id;
                $lockedAsset->save();
            }

            $this->audit->append('custody_transfer.receiver_confirmed', [
                'asset_id' => (int) $locked->asset_id,
                'from_user_id' => (int) $locked->from_user_id,
                'to_user_id' => (int) $locked->to_user_id,
                'completed' => $completed,
                'status' => $locked->status,
            ], $actor, $locked);

            if ($completed) {
                $this->audit->append('custody_transfer.completed', [
                    'asset_id' => (int) $locked->asset_id,
                    'from_user_id' => (int) $locked->from_user_id,
                    'to_user_id' => (int) $locked->to_user_id,
                    'sender_confirmed_at' => $locked->sender_confirmed_at?->toIso8601String(),
                    'receiver_confirmed_at' => $locked->receiver_confirmed_at?->toIso8601String(),
                    'completed_at' => $locked->completed_at?->toIso8601String(),
                ], $actor, $locked);
            }

            return $locked->refresh();
        }));
    }

    private function assertPending(CustodyTransfer $transfer): void
    {
        if ($transfer->status !== CustodyTransfer::STATUS_PENDING) {
            throw ValidationException::withMessages([
                'status' => 'This custody transfer is no longer pending.',
            ]);
        }
    }

    private function assertDifferentParties(CustodyTransfer $transfer): void
    {
        if ((int) $transfer->from_user_id === (int) $transfer->to_user_id) {
            throw ValidationException::withMessages([
                'to_user_id' => 'The same person cannot be both sender and receiver.',
            ]);
        }
    }
}