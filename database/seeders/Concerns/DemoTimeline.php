<?php

namespace Database\Seeders\Concerns;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;

/**
 * One clock for every demo seeder. Seeders plan their steps here, then the steps run in time order
 * with the application clock moved to each step, so sales, repairs and stock interleave the way they
 * would in a real shop. Steps planned after the real present are dropped.
 */
final class DemoTimeline
{
    use ControlsClock;

    /** @var list<array{at: CarbonImmutable, seq: int, run: Closure}> */
    private array $events = [];

    private int $seq = 0;

    public function __construct(public readonly CarbonImmutable $now) {}

    public function at(CarbonInterface $time, Closure $run): void
    {
        $at = CarbonImmutable::instance($time);
        if ($at->greaterThan($this->now)) {
            return;
        }

        $this->events[] = ['at' => $at, 'seq' => $this->seq++, 'run' => $run];
    }

    public function run(): void
    {
        usort($this->events, fn (array $a, array $b) => [$a['at']->getTimestamp(), $a['seq']] <=> [$b['at']->getTimestamp(), $b['seq']]);

        foreach ($this->events as $event) {
            $this->setClock($event['at']);
            ($event['run'])();
        }

        $this->events = [];
    }
}
