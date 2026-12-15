<?php

namespace App\Http\Controllers\Settings;

use App\Enums\NotificationType;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Services\BranchContext;
use App\Services\NotificationPreferences;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class NotificationPreferenceController extends Controller
{
    public function __construct(
        private readonly NotificationPreferences $preferences,
        private readonly BranchContext $context,
    ) {}

    public function edit(Request $request): Response
    {
        $user = $request->user();
        $branches = $this->context->available($user);

        return Inertia::render('settings/Notifications', [
            'types' => array_map(fn (NotificationType $t) => ['value' => $t->value, 'label' => $t->label()], NotificationType::cases()),
            'branches' => $branches->map(fn (Branch $b) => ['value' => (string) $b->id, 'label' => $b->name])->values(),
            'matrix' => $this->preferences->matrix($user, $branches->pluck('id')->map(fn ($id) => (int) $id)->all()),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $user = $request->user();
        $allowed = $this->context->available($user)->pluck('id')->map(fn ($id) => (int) $id)->all();

        $data = $request->validate([
            'preferences' => ['required', 'array', 'max:100'],
            'preferences.*.type' => ['required', Rule::enum(NotificationType::class)],
            'preferences.*.branch_id' => ['nullable', 'integer', Rule::in($allowed)],
            'preferences.*.enabled' => ['required', 'boolean'],
        ]);

        DB::transaction(function () use ($data, $user) {
            foreach ($data['preferences'] as $row) {
                $this->preferences->set($user, NotificationType::from($row['type']), $row['branch_id'] ?? null, (bool) $row['enabled']);
            }
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Notification settings saved.')]);

        return back();
    }
}
