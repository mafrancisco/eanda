<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\DeviceBrand;
use App\Models\DeviceModel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Device brands and models. Routes are protected by the products.* permission middleware. */
class DeviceCatalogController extends Controller
{
    public function index(Request $request): Response
    {
        $brands = DeviceBrand::query()->with(['models' => fn ($q) => $q->orderBy('name')])->orderBy('name')->get()
            ->map(fn (DeviceBrand $b) => [
                'id' => $b->id,
                'name' => $b->name,
                'models' => $b->models->map(fn (DeviceModel $m) => ['id' => $m->id, 'name' => $m->name])->values(),
            ]);

        return Inertia::render('catalog/Devices', [
            'brands' => $brands,
            'can' => ['manage' => $request->user()->can('products.manage')],
        ]);
    }

    public function storeBrand(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('device_brands', 'name')->where('organization_id', $request->user()->organization_id)],
        ]);

        DeviceBrand::create($data);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Brand added.')]);

        return back();
    }

    public function storeModel(Request $request): RedirectResponse
    {
        $organizationId = $request->user()->organization_id;
        $data = $request->validate([
            'brand_id' => ['required', 'integer', Rule::exists('device_brands', 'id')->where('organization_id', $organizationId)],
            'name' => [
                'required', 'string', 'max:255',
                Rule::unique('device_models', 'name')->where('brand_id', $request->input('brand_id')),
            ],
        ]);

        DeviceModel::create($data);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Model added.')]);

        return back();
    }

    public function destroyModel(DeviceModel $model): RedirectResponse
    {
        if (Device::where('model_id', $model->id)->exists() || DB::table('product_compatibilities')->where('device_model_id', $model->id)->exists()) {
            return back()->withErrors(['delete' => __('This model is used by devices or products and cannot be deleted.')]);
        }

        $model->delete();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Model deleted.')]);

        return back();
    }

    public function destroyBrand(DeviceBrand $brand): RedirectResponse
    {
        if ($brand->models()->exists() || Device::where('brand_id', $brand->id)->exists()) {
            return back()->withErrors(['delete' => __('Remove the brand\'s models first. Brands used by devices cannot be deleted.')]);
        }

        $brand->delete();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Brand deleted.')]);

        return back();
    }
}
