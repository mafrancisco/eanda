<?php

use App\Models\CashDrawer;
use App\Models\CashMovement;
use App\Services\CashDrawerService;
use App\Services\SettingsService;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function () {
    $this->s = scenario();
    $this->drawers = app(CashDrawerService::class);
    $this->open = fn (string $opening = '1000.00', $user = null, $branch = null) => $this->drawers->open($user ?? $this->s->cashierA, $branch ?? $this->s->a, $opening);
    $this->movements = fn (CashDrawer $d) => CashMovement::withoutGlobalScopes()->where('cash_drawer_id', $d->id)->orderBy('id')->get(['type', 'direction', 'amount'])->map(fn ($m) => "{$m->type} {$m->direction} {$m->amount}")->all();
});

it('opens a drawer with an opening movement and one drawer per cashier and branch', function () {
    $drawer = ($this->open)('1000.00');

    expect($drawer->status)->toBe('open')->and($drawer->opening_balance)->toBe('1000.00')->and($drawer->cashier_id)->toBe($this->s->cashierA->id)
        ->and($drawer->business_date->toDateString())->toBe(now($this->s->organization->timezone)->toDateString())
        ->and(($this->movements)($drawer))->toBe(['opening in 1000.00'])
        ->and($this->drawers->openFor($this->s->cashierA, $this->s->a->id)?->id)->toBe($drawer->id)
        ->and($this->drawers->openFor($this->s->cashierA, $this->s->b->id))->toBeNull();
    $this->assertDatabaseHas('audit_logs', ['event' => 'cash_drawer.opened', 'auditable_id' => $drawer->id]);

    expect(fn () => ($this->open)('50.00'))->toThrow(ValidationException::class, 'already have an open drawer');
    expect(CashDrawer::withoutGlobalScopes()->count())->toBe(1);
});

it('opens with nothing in the till and rejects a negative opening', function () {
    $drawer = ($this->open)('0.00');

    expect(($this->movements)($drawer))->toBe([])->and((string) $this->drawers->expected($drawer))->toBe('0.00');
    expect(fn () => ($this->open)('-5.00', $this->s->managerA))->toThrow(ValidationException::class, 'cannot be negative');
});

it('limits who may open a drawer and where', function () {
    expect(fn () => $this->drawers->open($this->s->technicianA, $this->s->a, '0.00'))->toThrow(HttpException::class)
        ->and(fn () => $this->drawers->open($this->s->inventoryA, $this->s->a, '0.00'))->toThrow(HttpException::class)
        ->and(fn () => $this->drawers->open($this->s->cashierA, $this->s->b, '0.00'))->toThrow(HttpException::class);
});

it('records cash in and cash out with a reason, never below what is in the till', function () {
    $drawer = ($this->open)('100.00');

    $this->drawers->manualMovement($this->s->cashierA, $drawer, 'in', '50.00', 'Change money from the safe');
    $this->drawers->manualMovement($this->s->cashierA, $drawer, 'out', '30.00', 'Bank drop');

    expect(($this->movements)($drawer))->toBe(['opening in 100.00', 'cash_in in 50.00', 'cash_out out 30.00'])
        ->and((string) $this->drawers->expected($drawer))->toBe('120.00');
    expect(fn () => $this->drawers->manualMovement($this->s->cashierA, $drawer, 'out', '120.01', 'Too much'))->toThrow(ValidationException::class, 'only 120.00')
        ->and(fn () => $this->drawers->manualMovement($this->s->cashierA, $drawer, 'in', '0.00', 'Nothing'))->toThrow(ValidationException::class, 'above zero');
    // Only the owner of the drawer may touch it.
    expect(fn () => $this->drawers->manualMovement($this->s->managerA, $drawer, 'in', '5.00', 'Not mine'))->toThrow(HttpException::class);
    $this->assertDatabaseHas('audit_logs', ['event' => 'cash_drawer.cash_out', 'auditable_id' => $drawer->id]);
});

it('closes with the counted cash, the expected cash and the variance', function () {
    $drawer = ($this->open)('100.00');
    $this->drawers->manualMovement($this->s->cashierA, $drawer, 'in', '50.00', 'Float top-up');

    $closed = $this->drawers->close($this->s->cashierA, $drawer, '145.00', null);

    expect($closed->status)->toBe('closed')->and($closed->expected_cash)->toBe('150.00')->and($closed->counted_cash)->toBe('145.00')->and($closed->variance)->toBe('-5.00')
        ->and($closed->closed_at)->not->toBeNull()
        ->and($this->drawers->openFor($this->s->cashierA, $this->s->a->id))->toBeNull();
    $this->assertDatabaseHas('audit_logs', ['event' => 'cash_drawer.closed', 'auditable_id' => $drawer->id]);

    // A closed drawer takes nothing more, and the cashier can open a fresh one.
    expect(fn () => $this->drawers->manualMovement($this->s->cashierA, $drawer, 'in', '1.00', 'Late'))->toThrow(ValidationException::class, 'closed')
        ->and(fn () => $this->drawers->close($this->s->cashierA, $drawer, '1.00', null))->toThrow(ValidationException::class, 'closed');
    expect(($this->open)('0.00')->id)->not->toBe($drawer->id);
});

it('wants a note when the count is off by more than the tolerance, in either direction', function () {
    app(SettingsService::class)->update($this->s->organization, 'sales', ['drawer_variance_tolerance' => '10.00']);
    $drawer = ($this->open)('100.00');

    expect(fn () => $this->drawers->close($this->s->cashierA, $drawer, '89.99', null))->toThrow(ValidationException::class, 'Say why')
        ->and(fn () => $this->drawers->close($this->s->cashierA, $drawer, '110.01', ''))->toThrow(ValidationException::class, 'Say why');

    // Exactly at the tolerance is fine without a note.
    expect($this->drawers->close($this->s->cashierA, $drawer, '90.00', null)->variance)->toBe('-10.00');

    $second = ($this->open)('100.00');
    expect($this->drawers->close($this->s->cashierA, $second, '60.00', 'Paid a courier from the till')->close_note)->toBe('Paid a courier from the till');
});

it('lets a manager close another cashier drawer, but nobody else', function () {
    $drawer = ($this->open)('100.00');

    expect(fn () => $this->drawers->close($this->s->technicianA, $drawer, '100.00', null))->toThrow(HttpException::class);
    $other = ($this->open)('100.00', $this->s->managerA);
    expect(fn () => $this->drawers->close($this->s->cashierA, $other, '100.00', null))->toThrow(HttpException::class);

    expect($this->drawers->close($this->s->managerA, $drawer, '100.00', null)->status)->toBe('closed');
});

it('reconciles a closed drawer, with a note when it is off, and not by the person who closed it', function () {
    $drawer = ($this->open)('100.00', $this->s->managerA);
    $this->drawers->close($this->s->managerA, $drawer, '90.00', 'Short by 10');

    expect(fn () => $this->drawers->reconcile($this->s->cashierA, $drawer, 'ok'))->toThrow(HttpException::class)
        ->and(fn () => $this->drawers->reconcile($this->s->managerA, $drawer, 'mine'))->toThrow(ValidationException::class, 'Another manager')
        ->and(fn () => $this->drawers->reconcile($this->s->owner, $drawer, null))->toThrow(ValidationException::class, 'Add a note');

    $done = $this->drawers->reconcile($this->s->owner, $drawer, 'Checked the safe log');
    expect($done->status)->toBe('reconciled')->and($done->reconciled_by)->toBe($this->s->owner->id)->and($done->reconcile_note)->toBe('Checked the safe log');
    expect(fn () => $this->drawers->reconcile($this->s->owner, $drawer, 'again'))->toThrow(ValidationException::class, 'Only a closed drawer');
    $this->assertDatabaseHas('audit_logs', ['event' => 'cash_drawer.reconciled', 'auditable_id' => $drawer->id]);
});

it('does not need a note to reconcile a drawer that balanced', function () {
    $drawer = ($this->open)('100.00');
    $this->drawers->close($this->s->cashierA, $drawer, '100.00', null);

    expect($this->drawers->reconcile($this->s->managerA, $drawer, null)->status)->toBe('reconciled');
});

it('keeps drawers of other branches out of reach', function () {
    $drawer = ($this->open)('100.00');

    expect(fn () => $this->drawers->close($this->s->managerB, $drawer, '100.00', null))->toThrow(HttpException::class)
        ->and(fn () => $this->drawers->reconcile($this->s->managerB, $drawer, null))->toThrow(HttpException::class);
});
