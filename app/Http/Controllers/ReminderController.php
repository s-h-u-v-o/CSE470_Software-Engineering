<?php

namespace App\Http\Controllers;

use App\Models\InAppReminder;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ReminderController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403, 'Authentication required.');

        return view('notifications.index', [
            'reminders' => $user->reminders()->orderByDesc('created_at')->orderByDesc('id')->paginate(30),
        ]);
    }

    public function markRead(Request $request, InAppReminder $reminder): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403, 'Authentication required.');

        $ownedReminder = $user->reminders()->whereKey($reminder->getKey())->firstOrFail();
        if ($ownedReminder->read_at === null) {
            $ownedReminder->update(['read_at' => now()]);
        }

        return back()->with('success', 'Reminder marked as read.');
    }
}
