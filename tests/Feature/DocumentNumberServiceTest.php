<?php

use App\Enums\DocumentType;
use App\Services\DocumentNumberService;
use Illuminate\Support\Carbon;

beforeEach(function () {
    $this->s = scenario();
    $this->service = app(DocumentNumberService::class);
    $this->date = Carbon::parse('2026-01-15 10:00:00', 'UTC');
});

it('formats repair numbers per branch and day', function () {
    $this->s->organization->update(['timezone' => 'UTC']);
    $a = $this->s->a->fresh();

    expect($this->service->next(DocumentType::RepairJob, $a, $this->date))->toBe('AAA-RJ-260115-0001')
        ->and($this->service->next(DocumentType::RepairJob, $a, $this->date))->toBe('AAA-RJ-260115-0002')
        ->and($this->service->next(DocumentType::Transaction, $a, $this->date))->toBe('AAA-TX-260115-00001');
});

it('keeps separate counters per branch and per day', function () {
    $this->s->organization->update(['timezone' => 'UTC']);

    $this->service->next(DocumentType::RepairJob, $this->s->a->fresh(), $this->date);

    expect($this->service->next(DocumentType::RepairJob, $this->s->b->fresh(), $this->date))->toBe('BBB-RJ-260115-0001')
        ->and($this->service->next(DocumentType::RepairJob, $this->s->a->fresh(), $this->date->copy()->addDay()))->toBe('AAA-RJ-260116-0001');
});

it('numbers customers across the organization', function () {
    $this->actingAs($this->s->managerA);

    expect($this->service->next(DocumentType::Customer, null))->toBe('C-000001')
        ->and($this->service->next(DocumentType::Customer, $this->s->b))->toBe('C-000002');
});

it('requires a branch for branch documents', function () {
    $this->service->next(DocumentType::RepairJob, null);
})->throws(InvalidArgumentException::class);
