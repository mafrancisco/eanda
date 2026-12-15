<?php

namespace Database\Seeders\Concerns;

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/** Moves the application clock so demo records get believable, ordered timestamps. */
trait ControlsClock
{
    protected function setClock(?CarbonInterface $time): void
    {
        Carbon::setTestNow($time);
        CarbonImmutable::setTestNow($time);
    }
}
