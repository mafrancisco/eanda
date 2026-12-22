<?php

use Inertia\Testing\AssertableInertia as Assert;

beforeEach(fn () => $this->s = scenario());

it('shows the hardware check to people who sell', function () {
    foreach ([$this->s->cashierA, $this->s->managerA] as $user) {
        $this->actingAs($user)->get(route('pos.hardware'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('pos/Hardware')->where('sizes', ['58mm', '80mm', 'a4'])->where('code', 'HW-TEST-0001'));
    }
    foreach ([$this->s->technicianA, $this->s->inventoryA] as $user) {
        $this->actingAs($user)->get(route('pos.hardware'))->assertForbidden();
        $this->get(route('pos.hardware.print', '80mm'))->assertForbidden();
    }
});

it('prints a test page at each paper size with a barcode that matches its text', function (string $size, string $css) {
    $html = $this->actingAs($this->s->cashierA)->get(route('pos.hardware.print', $size))->assertOk()->getContent();

    expect($html)->toContain('PRINT TEST')->toContain('size: '.$css)->toContain('<svg')->toContain('HW-TEST-0001')->toContain('edge to edge');
})->with([
    '58 mm' => ['58mm', '58mm auto'],
    '80 mm' => ['80mm', '80mm auto'],
    'A4' => ['a4', 'A4'],
]);

it('refuses an unknown paper size', function () {
    $this->actingAs($this->s->cashierA)->get(route('pos.hardware.print', '100mm'))->assertNotFound();
});

it('links every size from the test page toolbar', function () {
    $html = $this->actingAs($this->s->cashierA)->get(route('pos.hardware.print', '58mm'))->getContent();

    expect($html)->toContain(route('pos.hardware.print', '80mm'))->toContain(route('pos.hardware.print', 'a4'))->toContain(route('pos.hardware'));
});
