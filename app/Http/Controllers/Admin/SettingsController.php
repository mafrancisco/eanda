<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SettingsRequest;
use App\Services\SettingsService;
use App\Support\BrandIcon;
use App\Support\ImageUpload;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;

class SettingsController extends Controller
{
    public function __construct(private readonly SettingsService $settings) {}

    public function edit(Request $request, string $group): Response
    {
        $this->authorize('organization.manage');
        abort_unless(in_array($group, SettingsRequest::GROUPS, true), 404);

        $organization = $request->user()->organization;

        $values = $group === 'business'
            ? [
                ...$organization->only(['name', 'legal_name', 'address', 'phone', 'email', 'website', 'currency', 'timezone']),
                'registration_info' => array_merge(['tin' => null, 'business_permit' => null, 'dti_sec' => null], (array) $organization->registration_info),
                'logo_url' => $organization->logoUrl(),
                'icon_url' => $organization->iconUrl(),
            ]
            : $this->settings->group($organization, $group);

        return Inertia::render('admin/settings/Edit', [
            'group' => $group,
            'values' => $values,
            'timezones' => $group === 'business' ? timezone_identifiers_list() : [],
        ]);
    }

    public function update(SettingsRequest $request, string $group): RedirectResponse
    {
        $organization = $request->user()->organization;
        $data = $request->validated();

        if ($group === 'business') {
            DB::transaction(function () use ($organization, $data, $request) {
                $organization->fill(collect($data)->except(['logo', 'remove_logo', 'icon', 'remove_icon'])->all());

                if ($request->hasFile('logo')) {
                    $old = $organization->logo_path;
                    $organization->logo_path = ImageUpload::store($request->file('logo'), 'public', 'logos', 600, 'logo');
                    DB::afterCommit(function () use ($old) {
                        if ($old) {
                            Storage::disk('public')->delete($old);
                            BrandIcon::forget($old);
                        }
                    });
                } elseif ($request->boolean('remove_logo') && $organization->logo_path) {
                    $old = $organization->logo_path;
                    $organization->logo_path = null;
                    DB::afterCommit(function () use ($old) {
                        Storage::disk('public')->delete($old);
                        BrandIcon::forget($old);
                    });
                }

                if ($request->hasFile('icon')) {
                    $old = $organization->icon_path;
                    $organization->icon_path = ImageUpload::store($request->file('icon'), 'public', 'icons', 1024, 'icon');
                    DB::afterCommit(function () use ($old) {
                        if ($old) {
                            Storage::disk('public')->delete($old);
                            BrandIcon::forget($old);
                        }
                    });
                } elseif ($request->boolean('remove_icon') && $organization->icon_path) {
                    $old = $organization->icon_path;
                    $organization->icon_path = null;
                    DB::afterCommit(function () use ($old) {
                        Storage::disk('public')->delete($old);
                        BrandIcon::forget($old);
                    });
                }

                $organization->save();
            });
        } else {
            $this->settings->update($organization, $group, $data);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Settings saved.')]);

        return to_route('admin.settings.edit', $group);
    }
}
