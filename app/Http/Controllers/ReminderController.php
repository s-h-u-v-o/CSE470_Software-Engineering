<?php

namespace App\Http\Controllers;

use App\Models\InAppReminder;
use App\Models\User;
use App\Services\ReminderService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ReminderController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403, 'Authentication required.');

        $status = $request->query('status') === 'unread' ? 'unread' : 'all';
        $query = $user->reminders()->orderByDesc('created_at')->orderByDesc('id');
        if ($status === 'unread') {
            $query->unread();
        }

        return view('notifications.index', [
            'reminders' => $query->paginate(30)->withQueryString(),
            'status' => $status,
            'unreadCount' => $user->reminders()->unread()->count(),
        ]);
    }

    public function generate(Request $request, ReminderService $reminders): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403, 'Authentication required.');

        $created = $reminders->sweepAll();

        return redirect()
            ->route('notifications.index')
            ->with('success', $created > 0
                ? "{$created} new reminder(s) generated."
                : 'Notifications are up to date.');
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

    public function markAllRead(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403, 'Authentication required.');

        $updated = $user->reminders()->unread()->update(['read_at' => now()]);

        return back()->with('success', $updated > 0
            ? "{$updated} reminder(s) marked as read."
            : 'No unread reminders to mark.');
    }
}
