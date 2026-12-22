<?php

use App\Models\AuditLog;
use App\Services\SettingsService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->s = scenario();
});

function businessPayload(array $overrides = []): array
{
    return array_merge([
        'name' => 'Phone Doctor PH',
        'legal_name' => 'Phone Doctor Services',
        'address' => 'Manila',
        'phone' => '02 8000 0000',
        'email' => 'hi@phonedoctor.test',
        'website' => 'https://phonedoctor.test',
        'currency' => 'PHP',
        'timezone' => 'Asia/Manila',
        'registration_info' => ['tin' => '000-111-222-000'],
    ], $overrides);
}

it('is restricted to users who manage the organization', function (string $who) {
    $this->actingAs($this->s->{$who})->get(route('admin.settings.edit', 'business'))->assertForbidden();
    $this->post(route('admin.settings.update', 'business'), businessPayload())->assertForbidden();
})->with(['managerA', 'cashierA']);

it('updates the business profile and the shared layout uses it', function () {
    $this->actingAs($this->s->owner)->post(route('admin.settings.update', 'business'), businessPayload())->assertRedirect();

    $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page->where('organization.name', 'Phone Doctor PH'));
    expect($this->s->organization->fresh()->registration_info['tin'])->toBe('000-111-222-000');
});

it('re-encodes an uploaded logo and replaces the old one', function () {
    Storage::fake('public');
    $this->actingAs($this->s->owner);

    $this->post(route('admin.settings.update', 'business'), businessPayload(['logo' => UploadedFile::fake()->image('logo.jpg', 800, 400)]))
        ->assertRedirect()->assertSessionHasNoErrors();
    $first = $this->s->organization->fresh()->logo_path;
    expect($first)->toEndWith('.png');
    Storage::disk('public')->assertExists($first);

    $this->post(route('admin.settings.update', 'business'), businessPayload(['logo' => UploadedFile::fake()->image('new.png', 200, 200)]));
    Storage::disk('public')->assertMissing($first);
});

it('rejects files that are not images', function () {
    Storage::fake('public');

    $this->actingAs($this->s->owner)
        ->post(route('admin.settings.update', 'business'), businessPayload(['logo' => UploadedFile::fake()->create('logo.php', 10, 'application/x-php')]))
        ->assertSessionHasErrors('logo');
});

it('saves receipt, tax and warranty settings and audits changes', function () {
    $this->actingAs($this->s->owner);

    $this->post(route('admin.settings.update', 'receipt'), [
        'header' => 'Header', 'footer' => 'Footer', 'terms' => null,
        'paper_size' => '58mm', 'show_logo' => false, 'show_registration' => true,
    ])->assertSessionHasNoErrors();
    $this->post(route('admin.settings.update', 'sales'), [
        'tax_label' => 'VAT', 'tax_rate' => '12.00', 'prices_tax_inclusive' => true,
        'cashier_max_discount_percent' => '5', 'allow_walk_in_partial_payment' => false, 'drawer_variance_tolerance' => '20.00', 'cashier_expense_limit' => '500.00', 'drawer_unreconciled_hours' => 24, 'active_customer_days' => 90,
    ])->assertSessionHasNoErrors();

    $settings = app(SettingsService::class);
    expect($settings->get($this->s->organization, 'receipt.paper_size'))->toBe('58mm')
        ->and($settings->get($this->s->organization, 'sales.tax_rate'))->toBe('12.00')
        ->and(AuditLog::where('event', 'settings.sales.updated')->value('new_values'))->toHaveKey('tax_rate');

    $this->post(route('admin.settings.update', 'sales'), [
        'tax_label' => 'VAT', 'tax_rate' => '150', 'prices_tax_inclusive' => true,
        'cashier_max_discount_percent' => '5', 'allow_walk_in_partial_payment' => false, 'drawer_variance_tolerance' => '20.00', 'cashier_expense_limit' => '500.00', 'drawer_unreconciled_hours' => 24, 'active_customer_days' => 90,
    ])->assertSessionHasErrors('tax_rate');
});

it('uses the branch receipt footer before the organization footer', function () {
    $settings = app(SettingsService::class);
    $this->actingAs($this->s->owner);

    expect($settings->receiptFooter($this->s->a))->toBe(SettingsService::defaults()['receipt']['footer']);
    $settings->updateBranch($this->s->a, ['receipt_footer' => 'Alpha only']);
    expect($settings->receiptFooter($this->s->a))->toBe('Alpha only')
        ->and($settings->receiptFooter($this->s->b))->toBe(SettingsService::defaults()['receipt']['footer']);
});
