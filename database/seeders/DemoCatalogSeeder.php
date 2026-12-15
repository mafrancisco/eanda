<?php

namespace Database\Seeders;

use App\Models\DeviceBrand;
use App\Models\DeviceModel;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\ServicePackage;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Demo device models, parts and accessories, services and packages.
 * Needs DemoFoundationSeeder first. Stock quantities arrive with Phase 4a.
 */
class DemoCatalogSeeder extends Seeder
{
    public function run(): void
    {
        Auth::guard()->setUser(User::query()->where('username', 'owner')->firstOrFail());

        DB::transaction(function () {
            $models = $this->deviceModels();
            $this->products($models);
            $this->services();
        });

        Auth::guard()->forgetUser();
    }

    /** @return array<string, DeviceModel> keyed by "Brand Model" */
    private function deviceModels(): array
    {
        $catalog = [
            'Samsung' => ['Galaxy A15', 'Galaxy A54', 'Galaxy A12', 'Galaxy S23'],
            'Apple' => ['iPhone 11', 'iPhone 12', 'iPhone 13', 'iPhone 14'],
            'Oppo' => ['A57', 'Reno8'],
            'Xiaomi' => ['Redmi Note 12', 'Redmi 12'],
            'Vivo' => ['Y20', 'V25'],
            'Realme' => ['C55', '10'],
            'Infinix' => ['Hot 30'],
            'Huawei' => ['Nova 9'],
        ];

        $models = [];
        foreach ($catalog as $brandName => $names) {
            $brand = DeviceBrand::create(['name' => $brandName]);
            foreach ($names as $name) {
                $models["{$brandName} {$name}"] = DeviceModel::create(['brand_id' => $brand->id, 'name' => $name]);
            }
        }

        return $models;
    }

    /** @param  array<string, DeviceModel>  $models */
    private function products(array $models): void
    {
        $categories = collect(['Screens', 'Batteries', 'Charging Ports', 'Cases & Protectors', 'Chargers & Cables', 'Audio'])
            ->mapWithKeys(fn (string $name) => [$name => ProductCategory::create(['name' => $name])]);

        // [sku, name, category, brand, cost, price, reorder, repair part, compatible models]
        $rows = [
            ['SCR-SA15', 'LCD Screen Assembly, Galaxy A15', 'Screens', 'OEM', 1150, 1650, 3, true, ['Samsung Galaxy A15']],
            ['SCR-SA54', 'AMOLED Screen Assembly, Galaxy A54', 'Screens', 'OEM', 2600, 3500, 2, true, ['Samsung Galaxy A54']],
            ['SCR-IP11', 'LCD Screen Assembly, iPhone 11', 'Screens', 'OEM', 1700, 2400, 3, true, ['Apple iPhone 11']],
            ['SCR-IP12', 'OLED Screen Assembly, iPhone 12', 'Screens', 'OEM', 3900, 5200, 2, true, ['Apple iPhone 12']],
            ['SCR-RN12', 'LCD Screen Assembly, Redmi Note 12', 'Screens', 'OEM', 1300, 1850, 3, true, ['Xiaomi Redmi Note 12']],
            ['SCR-OA57', 'LCD Screen Assembly, Oppo A57', 'Screens', 'OEM', 1100, 1600, 3, true, ['Oppo A57']],
            ['SCR-VY20', 'LCD Screen Assembly, Vivo Y20', 'Screens', 'OEM', 950, 1400, 3, true, ['Vivo Y20']],
            ['BAT-SA15', 'Battery, Galaxy A15', 'Batteries', 'OEM', 380, 750, 5, true, ['Samsung Galaxy A15', 'Samsung Galaxy A12']],
            ['BAT-IP11', 'Battery, iPhone 11', 'Batteries', 'OEM', 650, 1100, 4, true, ['Apple iPhone 11']],
            ['BAT-IP12', 'Battery, iPhone 12', 'Batteries', 'OEM', 720, 1250, 4, true, ['Apple iPhone 12', 'Apple iPhone 13']],
            ['BAT-RN12', 'Battery, Redmi Note 12', 'Batteries', 'OEM', 420, 800, 4, true, ['Xiaomi Redmi Note 12', 'Xiaomi Redmi 12']],
            ['CPT-TYC', 'Charging Port Flex, USB-C (universal)', 'Charging Ports', 'Generic', 180, 380, 6, true, []],
            ['CPT-LTN', 'Charging Port Flex, Lightning', 'Charging Ports', 'OEM', 320, 650, 4, true, ['Apple iPhone 11', 'Apple iPhone 12']],
            ['CPT-MCR', 'Charging Port Flex, Micro-USB', 'Charging Ports', 'Generic', 120, 280, 4, true, []],
            ['CSE-CLR', 'Clear Phone Case, universal', 'Cases & Protectors', 'Generic', 45, 150, 10, false, []],
            ['CSE-SIL', 'Silicone Case, iPhone 13', 'Cases & Protectors', 'Generic', 80, 250, 6, false, ['Apple iPhone 13']],
            ['TMP-65', 'Tempered Glass 6.5 inch', 'Cases & Protectors', 'Generic', 25, 120, 20, false, []],
            ['TMP-PRV', 'Privacy Tempered Glass, iPhone', 'Cases & Protectors', 'Generic', 60, 220, 8, false, ['Apple iPhone 11', 'Apple iPhone 12', 'Apple iPhone 13']],
            ['CHG-20W', '20W USB-C Fast Charger', 'Chargers & Cables', 'Anker', 380, 690, 6, false, []],
            ['CBL-TYC', 'USB-C Cable 1m', 'Chargers & Cables', 'Anker', 110, 250, 12, false, []],
            ['CBL-LTN', 'Lightning Cable 1m', 'Chargers & Cables', 'Generic', 130, 290, 8, false, []],
            ['PWR-10K', 'Power Bank 10000 mAh', 'Chargers & Cables', 'Xiaomi', 650, 1050, 4, false, []],
            ['AUD-EAR', 'Wired Earphones with Mic', 'Audio', 'Generic', 50, 180, 10, false, []],
            ['AUD-BTE', 'Bluetooth Earbuds', 'Audio', 'Generic', 320, 650, 5, false, []],
        ];

        foreach ($rows as [$sku, $name, $category, $brand, $cost, $price, $reorder, $part, $compatible]) {
            $product = Product::create([
                'sku' => $sku, 'name' => $name, 'category_id' => $categories[$category]->id, 'brand' => $brand,
                'cost_price' => $cost, 'selling_price' => $price, 'reorder_level' => $reorder, 'unit' => 'pc',
                'is_service_part' => $part, 'is_active' => true,
            ]);
            $product->compatibleModels()->sync(array_map(fn (string $m) => $models[$m]->id, $compatible));
        }
    }

    private function services(): void
    {
        $categories = collect(['Display', 'Power', 'Software', 'Diagnostics', 'Audio & Camera', 'Water & Cleaning'])
            ->mapWithKeys(fn (string $name) => [$name => ServiceCategory::create(['name' => $name])]);

        // [code, name, category, price, minutes, warranty days (null = business default)]
        $rows = [
            ['SCR-REPL', 'Screen replacement', 'Display', 1800, 60, 90],
            ['SCR-PROT', 'Screen protector installation', 'Display', 150, 10, 0],
            ['BAT-REPL', 'Battery replacement', 'Power', 900, 45, 180],
            ['CHG-PORT', 'Charging port repair', 'Power', 650, 60, 90],
            ['SW-FLASH', 'Software reinstall or flash', 'Software', 450, 45, 14],
            ['SW-UNLK', 'Password or pattern removal', 'Software', 500, 30, 7],
            ['DATA-BKP', 'Data backup and transfer', 'Software', 350, 40, 0],
            ['DIAG-STD', 'Diagnostics', 'Diagnostics', 200, 20, 0],
            ['SPK-REPL', 'Speaker or microphone repair', 'Audio & Camera', 550, 45, 60],
            ['CAM-REPL', 'Camera replacement', 'Audio & Camera', 1100, 60, 90],
            ['BTN-REPL', 'Button or flex cable repair', 'Display', 600, 45, null],
            ['WTR-DMG', 'Water damage cleaning', 'Water & Cleaning', 1200, 120, 30],
        ];

        /** @var array<string, Service> $services */
        $services = [];
        foreach ($rows as [$code, $name, $category, $price, $minutes, $warranty]) {
            $services[$code] = Service::create([
                'code' => $code, 'name' => $name, 'category_id' => $categories[$category]->id,
                'standard_price' => $price, 'estimated_minutes' => $minutes, 'warranty_days' => $warranty, 'is_active' => true,
            ]);
        }

        $glass = Product::query()->where('sku', 'TMP-65')->firstOrFail();
        $packages = [
            ['PKG-SCRN', 'Screen replacement with tempered glass', 1850, [[$services['SCR-REPL'], null, 1], [null, $glass, 1]]],
            ['PKG-TUNE', 'Phone tune-up', 700, [[$services['DIAG-STD'], null, 1], [$services['SW-FLASH'], null, 1], [$services['SCR-PROT'], null, 1]]],
        ];

        foreach ($packages as [$code, $name, $price, $items]) {
            $package = ServicePackage::create(['code' => $code, 'name' => $name, 'price' => $price, 'is_active' => true]);
            foreach ($items as [$service, $product, $quantity]) {
                $package->items()->create(['service_id' => $service?->id, 'product_id' => $product?->id, 'quantity' => $quantity]);
            }
        }
    }
}
