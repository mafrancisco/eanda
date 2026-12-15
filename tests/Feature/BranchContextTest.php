<?php

use App\Models\BranchSetting;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->s = scenario();
});

it('starts a user in their primary branch and lists only assigned branches', function () {
    $this->actingAs($this->s->cashierA)->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('branchContext.current_id', $this->s->a->id)
            ->where('branchContext.can_view_all', false)
            ->has('branchContext.available', 1));
});

it('refuses to switch into an unassigned branch', function () {
    $this->actingAs($this->s->cashierA)->post(route('branch.switch'), ['branch_id' => $this->s->b->id])->assertNotFound();
    $this->post(route('branch.switch'), ['branch_id' => null])->assertForbidden();
});

it('lets all-branch users switch to any branch or to all branches', function () {
    $this->actingAs($this->s->owner)->post(route('branch.switch'), ['branch_id' => $this->s->b->id])->assertRedirect();
    $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page->where('branchContext.current_id', $this->s->b->id));

    $this->post(route('branch.switch'), ['branch_id' => null]);
    $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page->where('branchContext.current_id', null));
});

it('falls back when the stored branch is no longer assigned', function () {
    $floater = $this->s->technicianA;
    $floater->branches()->attach($this->s->b->id);
    $this->actingAs($floater)->post(route('branch.switch'), ['branch_id' => $this->s->b->id]);

    $floater->branches()->detach($this->s->b->id);

    $this->actingAs($floater->fresh())->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page->where('branchContext.current_id', $this->s->a->id));
});

it('scopes branch-owned models to the user’s branches', function () {
    foreach ([$this->s->a, $this->s->b] as $branch) {
        BranchSetting::withoutGlobalScopes()->create([
            'organization_id' => $branch->organization_id, 'branch_id' => $branch->id, 'key' => 'receipt_footer', 'value' => $branch->code,
        ]);
    }

    $this->actingAs($this->s->managerA);
    expect(BranchSetting::pluck('value')->all())->toBe(['AAA']);

    $this->actingAs($this->s->owner);
    expect(BranchSetting::count())->toBe(2);
});
