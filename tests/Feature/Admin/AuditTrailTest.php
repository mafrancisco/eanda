<?php

use App\Models\AuditLog;
use App\Models\LoginHistory;
use App\Services\AuditLogger;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->s = scenario();
});

it('chains every entry to the previous one and verifies cleanly', function () {
    $this->actingAs($this->s->owner);
    app(AuditLogger::class)->record('test.one', $this->s->a, ['x' => 1.5], ['x' => 2]);
    app(AuditLogger::class)->record('test.two', $this->s->a, [], ['nested' => ['b' => 1, 'a' => true]]);

    $rows = AuditLog::orderBy('id')->get();
    foreach ($rows->skip(1)->values() as $i => $row) {
        expect($row->prev_hash)->toBe($rows[$i]->row_hash);
    }

    $this->artisan('audit:verify')->assertSuccessful();
});

it('rejects UPDATE and DELETE at the database level', function (string $table) {
    $this->actingAs($this->s->owner);
    app(AuditLogger::class)->record('test.event', $this->s->a);
    LoginHistory::withoutGlobalScopes()->create(['status' => 'failed', 'username_attempted' => 'x']);

    expect(fn () => DB::table($table)->limit(1)->update(['created_at' => now()]))->toThrow(QueryException::class);
    expect(fn () => DB::table($table)->limit(1)->delete())->toThrow(QueryException::class);
})->with(['audit_logs', 'login_histories']);

it('detects tampering', function () {
    $this->actingAs($this->s->owner);
    app(AuditLogger::class)->record('test.event', $this->s->a, [], ['amount' => '100.00']);

    // Simulate a direct edit by someone who bypassed the trigger.
    DB::unprepared('DROP TRIGGER audit_logs_no_update');
    DB::table('audit_logs')->orderByDesc('id')->limit(1)->update(['new_values' => json_encode(['amount' => '1.00'])]);

    $this->artisan('audit:verify')->assertFailed();
});

it('shows a manager only events of their branches', function () {
    $this->actingAs($this->s->owner);
    app(AuditLogger::class)->record('test.in-a', $this->s->a);
    app(AuditLogger::class)->record('test.in-b', $this->s->b);
    app(AuditLogger::class)->record('test.org-level', $this->s->organization);

    $this->actingAs($this->s->managerA)->get(route('admin.audit.index', ['event' => 'test.']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('logs.data', fn ($rows) => collect($rows)->pluck('event')->values()->all() === ['test.in-a']));

    $this->actingAs($this->s->owner)->get(route('admin.audit.index', ['event' => 'test.']))
        ->assertInertia(fn (Assert $page) => $page->has('logs.data', 3));
});

it('forbids audit and login history to staff roles', function (string $who) {
    $this->actingAs($this->s->{$who})->get(route('admin.audit.index'))->assertForbidden();
    $this->get(route('admin.login-history.index'))->assertForbidden();
})->with(['cashierA', 'technicianA', 'inventoryA']);

it('shows a manager login history only for staff of their branches', function () {
    foreach ([$this->s->cashierA, $this->s->cashierB] as $user) {
        LoginHistory::withoutGlobalScopes()->create([
            'organization_id' => $user->organization_id, 'user_id' => $user->id,
            'username_attempted' => $user->username, 'status' => 'success',
        ]);
    }

    $this->actingAs($this->s->managerA)->get(route('admin.login-history.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('rows.data', 1)
            ->where('rows.data.0.username', $this->s->cashierA->username));
});
