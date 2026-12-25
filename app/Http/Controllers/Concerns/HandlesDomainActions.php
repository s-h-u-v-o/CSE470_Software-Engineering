<?php

namespace App\Http\Controllers\Concerns;

use App\Exceptions\PmBookingRejected;
use App\Exceptions\TicketWorkflowException;
use App\Exceptions\VendorLogRejected;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Shared by the F15/F20/F21 controllers: who is acting, and turning rule rejections into flash messages. */
trait HandlesDomainActions
{
    /** Resolve the actor from the authenticated session, never from request data. */
    protected function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403, 'Authentication required.');

        return $actor;
    }

    protected function attempt(callable $action, ?string $success = null)
    {
        try {
            $result = $action();

            return $result instanceof Response ? $result : back()->with('success', $success);
        } catch (TicketWorkflowException|PmBookingRejected|VendorLogRejected|AuthorizationException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }
    }
}
