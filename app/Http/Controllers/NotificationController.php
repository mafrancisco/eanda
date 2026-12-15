<?php

namespace App\Http\Controllers;

use App\Models\RepairJob;
use App\Support\NotificationItem;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Inertia\Inertia;
use Inertia\Response;

/** A user only ever reaches their own notifications. */
class NotificationController extends Controller
{
    public function index(Request $request): Response
    {
        $filter = $request->validate(['unread' => ['nullable', 'boolean']]);
        $user = $request->user();

        $items = $user->notifications()
            ->when($request->boolean('unread'), fn ($q) => $q->whereNull('read_at'))
            ->paginate(20)
            ->withQueryString()
            ->through(fn (DatabaseNotification $n) => NotificationItem::make($n));

        return Inertia::render('notifications/Index', [
            'items' => $items,
            'filters' => ['unread' => $request->boolean('unread') ? '1' : null] + $filter,
            'unread_count' => $user->unreadNotifications()->count(),
        ]);
    }

    /** Marks one notification read and opens the job it is about, if the user can still see it. */
    public function read(Request $request, string $id): RedirectResponse
    {
        /** @var DatabaseNotification $notification */
        $notification = $request->user()->notifications()->findOrFail($id);
        $notification->markAsRead();

        $jobId = $notification->data['repair_job_id'] ?? null;
        $job = $jobId ? RepairJob::query()->find($jobId) : null;

        if ($job !== null && $request->user()->can('view', $job)) {
            return to_route('repairs.show', $job);
        }

        Inertia::flash('toast', ['type' => 'info', 'message' => __('That repair is no longer available to you.')]);

        return back();
    }

    public function readAll(Request $request): RedirectResponse
    {
        $request->user()->unreadNotifications()->update(['read_at' => now()]);

        return back();
    }
}
