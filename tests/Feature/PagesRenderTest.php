<?php

use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->s = scenario();
});

it('renders every administration screen with an existing Vue page', function (string $route, array $params, string $component) {
    $params = array_map(fn ($p) => is_callable($p) ? $p($this->s) : $p, $params);

    $this->actingAs($this->s->superAdmin)->get(route($route, $params))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component($component));
})->with([
    ['dashboard', [], 'Dashboard'],
    ['repairs.index', [], 'repairs/Index'],
    ['repairs.mine', [], 'repairs/Mine'],
    ['repairs.create', [], 'repairs/Create'],
    ['customers.index', [], 'customers/Index'],
    ['customers.create', [], 'customers/Form'],
    ['inventory.stocks.index', [], 'inventory/Stocks'],
    ['inventory.movements.index', [], 'inventory/Movements'],
    ['inventory.valuation.index', [], 'inventory/Valuation'],
    ['inventory.receiving.index', [], 'inventory/receiving/Index'],
    ['inventory.receiving.create', [], 'inventory/receiving/Create'],
    ['inventory.adjustments.index', [], 'inventory/adjustments/Index'],
    ['inventory.adjustments.create', [], 'inventory/adjustments/Create'],
    ['suppliers.index', [], 'purchasing/suppliers/Index'],
    ['suppliers.create', [], 'purchasing/suppliers/Form'],
    ['inventory.counts.index', [], 'inventory/counts/Index'],
    ['inventory.counts.create', [], 'inventory/counts/Create'],
    ['inventory.transfers.index', [], 'inventory/transfers/Index'],
    ['inventory.transfers.create', [], 'inventory/transfers/Create'],
    ['catalog.products.index', [], 'catalog/products/Index'],
    ['catalog.products.create', [], 'catalog/products/Form'],
    ['catalog.product-categories.index', [], 'catalog/Categories'],
    ['catalog.devices.index', [], 'catalog/Devices'],
    ['catalog.services.index', [], 'catalog/services/Index'],
    ['catalog.services.create', [], 'catalog/services/Form'],
    ['catalog.service-categories.index', [], 'catalog/Categories'],
    ['catalog.packages.index', [], 'catalog/packages/Index'],
    ['catalog.packages.create', [], 'catalog/packages/Form'],
    ['admin.branches.index', [], 'admin/branches/Index'],
    ['admin.branches.create', [], 'admin/branches/Form'],
    ['admin.branches.edit', [fn ($s) => $s->a->id], 'admin/branches/Form'],
    ['admin.users.index', [], 'admin/users/Index'],
    ['admin.users.create', [], 'admin/users/Form'],
    ['admin.users.edit', [fn ($s) => $s->cashierA->id], 'admin/users/Form'],
    ['admin.roles.index', [], 'admin/roles/Index'],
    ['admin.roles.create', [], 'admin/roles/Form'],
    ['admin.audit.index', [], 'admin/audit/Index'],
    ['admin.login-history.index', [], 'admin/login-history/Index'],
    ['admin.settings.edit', ['business'], 'admin/settings/Edit'],
    ['admin.settings.edit', ['receipt'], 'admin/settings/Edit'],
    ['admin.settings.edit', ['sales'], 'admin/settings/Edit'],
    ['admin.settings.edit', ['operations'], 'admin/settings/Edit'],
    ['admin.settings.edit', ['purchasing'], 'admin/settings/Edit'],
    ['profile.edit', [], 'settings/Profile'],
    ['appearance.edit', [], 'settings/Appearance'],
]);

it('never shares secrets in page props', function () {
    $this->actingAs($this->s->superAdmin)->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page
            ->missing('auth.user.password')
            ->missing('auth.user.remember_token')
            ->missing('auth.user.two_factor_secret')
            ->missing('auth.user.two_factor_recovery_codes'));
});
