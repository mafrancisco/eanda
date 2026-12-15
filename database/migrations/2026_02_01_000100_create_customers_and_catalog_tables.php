<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->string('customer_code', 30);
            $table->string('full_name');
            $table->string('phone', 50);
            $table->string('phone_normalized', 20);
            $table->string('email')->nullable();
            $table->string('address')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->cascadeOnUpdate()->restrictOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['organization_id', 'customer_code']);
            $table->index(['organization_id', 'phone_normalized']);
            $table->index(['organization_id', 'full_name']);
            $table->fullText('full_name');
        });

        Schema::create('device_brands', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->string('name');
            $table->timestamps();

            $table->unique(['organization_id', 'name']);
        });

        Schema::create('device_models', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('brand_id')->constrained('device_brands')->cascadeOnUpdate()->restrictOnDelete();
            $table->string('name');
            $table->timestamps();

            $table->unique(['brand_id', 'name']);
        });

        Schema::create('devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('customer_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('brand_id')->nullable()->constrained('device_brands')->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('model_id')->nullable()->constrained('device_models')->cascadeOnUpdate()->restrictOnDelete();
            $table->string('brand_text');
            $table->string('model_text');
            $table->string('imei', 30)->nullable();
            $table->string('serial_number', 60)->nullable();
            $table->string('color', 50)->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['organization_id', 'imei']);
            $table->index(['organization_id', 'serial_number']);
        });

        Schema::create('product_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('parent_id')->nullable()->constrained('product_categories')->cascadeOnUpdate()->restrictOnDelete();
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['organization_id', 'parent_id', 'name']);
        });

        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->string('sku', 60);
            $table->string('barcode', 60)->nullable();
            $table->string('name');
            $table->foreignId('category_id')->constrained('product_categories')->cascadeOnUpdate()->restrictOnDelete();
            $table->string('brand', 100)->nullable();
            $table->text('description')->nullable();
            $table->decimal('cost_price', 14, 2)->default(0);
            $table->decimal('selling_price', 14, 2)->default(0);
            $table->unsignedInteger('reorder_level')->default(0);
            $table->string('unit', 20)->default('pc');
            $table->string('image_path')->nullable();
            // Foreign key is added with the suppliers table in Phase 4a.
            $table->unsignedBigInteger('supplier_id')->nullable();
            $table->boolean('is_serialized')->default(false);
            $table->boolean('is_service_part')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['organization_id', 'sku']);
            $table->unique(['organization_id', 'barcode']);
            $table->index(['organization_id', 'name']);
            $table->fullText('name');
        });

        Schema::create('product_compatibilities', function (Blueprint $table) {
            $table->foreignId('product_id')->constrained()->cascadeOnUpdate()->cascadeOnDelete();
            $table->foreignId('device_model_id')->constrained('device_models')->cascadeOnUpdate()->cascadeOnDelete();

            $table->primary(['product_id', 'device_model_id']);
        });

        Schema::create('service_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['organization_id', 'name']);
        });

        Schema::create('services', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->string('code', 30);
            $table->string('name');
            $table->foreignId('category_id')->nullable()->constrained('service_categories')->cascadeOnUpdate()->restrictOnDelete();
            $table->text('description')->nullable();
            $table->decimal('standard_price', 14, 2)->default(0);
            $table->unsignedInteger('estimated_minutes')->nullable();
            $table->foreignId('default_technician_id')->nullable()->constrained('users')->cascadeOnUpdate()->nullOnDelete();
            $table->unsignedInteger('warranty_days')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['organization_id', 'code']);
        });

        Schema::create('service_packages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->string('code', 30);
            $table->string('name');
            $table->decimal('price', 14, 2)->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['organization_id', 'code']);
        });

        Schema::create('service_package_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('package_id')->constrained('service_packages')->cascadeOnUpdate()->cascadeOnDelete();
            $table->foreignId('service_id')->nullable()->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->cascadeOnUpdate()->restrictOnDelete();
            $table->unsignedInteger('quantity')->default(1);
        });
    }

    public function down(): void
    {
        foreach ([
            'service_package_items', 'service_packages', 'services', 'service_categories',
            'product_compatibilities', 'products', 'product_categories',
            'devices', 'device_models', 'device_brands', 'customers',
        ] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
