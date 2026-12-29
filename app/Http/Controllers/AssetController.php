<?php

namespace App\Http\Controllers;

use App\Models\Asset;
use App\Models\CommissioningChecklist;
use App\Models\AssetHold;
use App\Models\StatusEvent;
use App\Models\User;
use App\Services\AuditChainService;
use App\Services\LifecycleService;
use App\Services\ReadinessService;
use App\Services\DowntimeLedger;
use App\Support\Role;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AssetController extends Controller
{
    public function index(ReadinessService $readinessService)
    {
        $assets = Asset::with(['commissioningChecklists', 'tickets', 'holds'])->get();
        foreach ($assets as $asset) {
            $asset->readiness = $readinessService->for($asset);
        }
        return view('assets.index', compact('assets'));
    }

    public function transition(Request $request, Asset $asset, LifecycleService $service)
    {
        $actor = $this->actor($request);
        $data = $request->validate([
            'state' => ['required', 'in:installed,commissioned,retired'],
            'reason' => ['required_if:state,retired', 'nullable', 'string', 'max:2000'],
        ]);

        try {
            $service->transition($asset, $data['state'], (int) $actor->getKey(), $data['reason'] ?? null);
            return back()->with('success', "Asset successfully moved to {$data['state']}!");
        } catch (AuthorizationException $e) {
            throw $e;
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    // NEW: Show a specific asset's checklist
    public function show(Asset $asset, ReadinessService $readinessService, DowntimeLedger $downtimeLedger)
    {
        $asset->load(['commissioningChecklists', 'tickets', 'holds.actor', 'statusEvents']);
        $calibrationRecords = $asset->calibrationRecords()
            ->with('creator')
            ->orderByDesc('checked_at')
            ->orderByDesc('id')
            ->get();
        $calibrationStatuses = $calibrationRecords->mapWithKeys(
            fn ($record) => [$record->id => $record->certificateVerification()]
        );
        $readiness = $readinessService->for($asset);
        $downtime = $downtimeLedger->forAsset($asset);
        $activeDowntimes = $asset->statusEvents
            ->where('downtime_action', 'start')
            ->filter(fn ($event) => !$asset->statusEvents->contains(fn ($end) => $end->downtime_action === 'end' && $end->cause_key === $event->cause_key));
        return view('assets.show', compact('asset', 'readiness', 'downtime', 'activeDowntimes', 'calibrationRecords', 'calibrationStatuses'));
    }

    public function startDowntime(Request $request, Asset $asset, AuditChainService $audit)
    {
        $actor = $this->actor($request);
        Role::require($actor, 'record asset downtime', Role::ENGINEER, Role::SUPERVISOR);
        $data = $request->validate([
            'cause_type' => 'required|in:planned,unplanned',
            'reason' => 'required|string|max:2000',
            'ticket_id' => 'nullable|integer|exists:tickets,id',
        ]);
        if (!empty($data['ticket_id']) && $asset->tickets()->whereKey($data['ticket_id'])->doesntExist()) {
            return back()->withErrors(['ticket_id' => 'Select a ticket for this asset.']);
        }

        $causeKey = (string) \Illuminate\Support\Str::uuid();
        DB::transaction(function () use ($asset, $actor, $audit, $data, $causeKey) {
            $event = $asset->statusEvents()->create([
                'previous_state' => null,
                'next_state' => 'downtime_started',
                'occurred_at' => now(),
                'recorded_at' => now(),
                'cause_type' => $data['cause_type'],
                'downtime_action' => 'start',
                'cause_key' => $causeKey,
                'ticket_id' => $data['ticket_id'] ?? null,
                'actor_id' => (int) $actor->getKey(),
                'reason' => $data['reason'],
            ]);

            $audit->append('asset.downtime_started', [
                'asset_id' => (int) $asset->getKey(),
                'status_event_id' => (int) $event->getKey(),
                'cause_type' => $data['cause_type'],
                'ticket_id' => isset($data['ticket_id']) ? (int) $data['ticket_id'] : null,
                'reason' => $data['reason'],
            ], $actor, $event);
        });

        return back()->with('success', 'Downtime interval started.');
    }

    public function endDowntime(Request $request, Asset $asset, StatusEvent $event, AuditChainService $audit)
    {
        $actor = $this->actor($request);
        Role::require($actor, 'end asset downtime', Role::ENGINEER, Role::SUPERVISOR);
        abort_unless($event->asset_id === $asset->id && $event->downtime_action === 'start', 404);
        if ($asset->statusEvents()->where('cause_key', $event->cause_key)->where('downtime_action', 'end')->exists()) {
            return back()->with('error', 'This downtime interval has already ended.');
        }

        DB::transaction(function () use ($asset, $event, $actor, $audit) {
            $endEvent = $asset->statusEvents()->create([
                'previous_state' => 'downtime_started',
                'next_state' => 'downtime_ended',
                'occurred_at' => now(),
                'recorded_at' => now(),
                'cause_type' => $event->cause_type,
                'downtime_action' => 'end',
                'cause_key' => $event->cause_key,
                'ticket_id' => $event->ticket_id,
                'actor_id' => (int) $actor->getKey(),
                'reason' => 'Downtime resolved: ' . ($event->reason ?? ''),
            ]);

            $audit->append('asset.downtime_ended', [
                'asset_id' => (int) $asset->getKey(),
                'start_event_id' => (int) $event->getKey(),
                'status_event_id' => (int) $endEvent->getKey(),
                'cause_key' => $event->cause_key,
                'reason' => $endEvent->reason,
            ], $actor, $endEvent);
        });

        return back()->with('success', 'Downtime interval ended.');
    }

    public function createHold(Request $request, Asset $asset, AuditChainService $audit)
    {
        $actor = $this->actor($request);
        Role::require($actor, 'activate readiness holds', Role::SUPERVISOR);
        $data = $request->validate([
            'type' => 'required|in:quarantine,out_of_service',
            'reason' => 'required|string|max:2000',
        ]);

        DB::transaction(function () use ($asset, $actor, $audit, $data) {
            $hold = $asset->holds()->create($data + [
                'started_at' => now(),
                'actor_id' => (int) $actor->getKey(),
            ]);

            $audit->append('asset.hold_activated', [
                'asset_id' => (int) $asset->getKey(),
                'hold_id' => (int) $hold->getKey(),
                'type' => $hold->type,
                'reason' => $hold->reason,
            ], $actor, $hold);
        });

        return back()->with('success', 'Readiness hold activated.');
    }

    public function releaseHold(Request $request, Asset $asset, AssetHold $hold, AuditChainService $audit)
    {
        $actor = $this->actor($request);
        Role::require($actor, 'release readiness holds', Role::SUPERVISOR);
        abort_unless($hold->asset_id === $asset->id, 404);
        if ($hold->ended_at === null) {
            DB::transaction(function () use ($asset, $hold, $actor, $audit) {
                $hold->update(['ended_at' => now()]);

                $audit->append('asset.hold_released', [
                    'asset_id' => (int) $asset->getKey(),
                    'hold_id' => (int) $hold->getKey(),
                    'type' => $hold->type,
                    'reason' => $hold->reason,
                ], $actor, $hold);
            });
        }

        return back()->with('success', 'Readiness hold released.');
    }

    // NEW: Add a new checklist item
    public function addChecklistItem(Request $request, Asset $asset, AuditChainService $audit)
    {
        $actor = $this->actor($request);
        Role::require($actor, 'manage commissioning checklists', Role::ENGINEER, Role::SUPERVISOR);
        $data = $request->validate([
            'item_name' => 'required|string|max:255',
            'is_mandatory' => 'boolean'
        ]);

        DB::transaction(function () use ($asset, $actor, $audit, $data) {
            $item = $asset->commissioningChecklists()->create([
                'item_name' => $data['item_name'],
                'is_mandatory' => !empty($data['is_mandatory']),
                'is_passed' => false,
            ]);

            $audit->append('asset.checklist_item_added', [
                'asset_id' => (int) $asset->getKey(),
                'checklist_id' => (int) $item->getKey(),
                'item_name' => $item->item_name,
                'is_mandatory' => (bool) $item->is_mandatory,
            ], $actor, $item);
        });

        return back()->with('success', 'Checklist item added.');
    }

    // NEW: Toggle the pass/fail status of a checklist item
    public function toggleChecklistItem(Request $request, Asset $asset, CommissioningChecklist $checklist, AuditChainService $audit)
    {
        $actor = $this->actor($request);
        Role::require($actor, 'manage commissioning checklists', Role::ENGINEER, Role::SUPERVISOR);
        abort_unless($checklist->asset_id === $asset->id, 404);

        DB::transaction(function () use ($asset, $checklist, $actor, $audit) {
            $previous = (bool) $checklist->is_passed;
            $checklist->update([
                'is_passed' => !$previous,
                'checked_by' => (int) $actor->getKey(),
            ]);

            $audit->append('asset.checklist_item_toggled', [
                'asset_id' => (int) $asset->getKey(),
                'checklist_id' => (int) $checklist->getKey(),
                'item_name' => $checklist->item_name,
                'previous_is_passed' => $previous,
                'is_passed' => (bool) $checklist->is_passed,
            ], $actor, $checklist);
        });

        return back()->with('success', 'Checklist item updated.');
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        return $actor;
    }
}
