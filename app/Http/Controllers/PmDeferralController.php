<?php

namespace App\Http\Controllers;

use App\Models\PmDeferral;
use App\Models\PmPlan;
use App\Models\User;
use App\Services\PmDeferralService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * F13: request, approve and reject PM deferrals.
 *
 * Until authentication is wired into the prototype, local development may pick
 * an "acting as" user, matching the F17/F19 pattern. Role checks are still
 * enforced by the service.
 */
class PmDeferralController extends Controller
{
    public function store(Request $request, PmPlan $pmPlan, PmDeferralService $deferrals): RedirectResponse
    {
        $rules = [
            'revised_due_at' => ['required', 'date'],
            'reason' => ['required', 'string', 'min:'.PmDeferralService::MIN_REASON_LENGTH, 'max:5000'],
        ];
        if (! $request->user()) {
            $rules['acting_user_id'] = ['required', 'integer', 'exists:users,id'];
        }
        $data = $request->validate($rules);

        return $this->attempt(function () use ($request, $pmPlan, $deferrals, $data) {
            $deferral = $deferrals->request(
                $pmPlan,
                $this->actor($request),
                Carbon::parse($data['revised_due_at']),
                $data['reason'],
            );

            return back()->with(
                'success',
                "Deferral request #{$deferral->id} submitted. A supervisor must approve it before it takes effect."
            );
        });
    }

    public function approve(Request $request, PmDeferral $pmDeferral, PmDeferralService $deferrals): RedirectResponse
    {
        $data = $this->validateDecision($request);

        return $this->attempt(function () use ($request, $pmDeferral, $deferrals, $data) {
            $deferral = $deferrals->approve($pmDeferral, $this->actor($request), $data['note'] ?? null);

            return back()->with(
                'success',
                "Deferral #{$deferral->id} approved until {$deferral->approved_revised_due_at->format('M d, Y H:i')}. The original due date is unchanged."
            );
        });
    }

    public function reject(Request $request, PmDeferral $pmDeferral, PmDeferralService $deferrals): RedirectResponse
    {
        $data = $this->validateDecision($request);

        return $this->attempt(function () use ($request, $pmDeferral, $deferrals, $data) {
            $deferral = $deferrals->reject($pmDeferral, $this->actor($request), $data['note'] ?? null);

            return back()->with('success', "Deferral #{$deferral->id} rejected. The stored due date was not changed.");
        });
    }

    /** @return array{note?: ?string, acting_user_id?: int} */
    private function validateDecision(Request $request): array
    {
        $rules = ['note' => ['nullable', 'string', 'max:2000']];
        if (! $request->user()) {
            $rules['acting_user_id'] = ['required', 'integer', 'exists:users,id'];
        }

        return $request->validate($rules);
    }

    private function actor(Request $request): User
    {
        if ($request->user()) {
            return $request->user();
        }
        abort_unless(app()->environment('local', 'testing'), 403, 'Authentication required.');

        return User::findOrFail($request->input('acting_user_id'));
    }

    private function attempt(callable $action): RedirectResponse
    {
        try {
            return $action();
        } catch (InvalidArgumentException|AuthorizationException $e) {
            return back()->with('error', $e->getMessage());
        }
    }
}
