<?php

namespace App\Console\Commands;

use App\Jobs\ExportReport;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/** Deletes queued exports older than a week, so finished reports do not pile up on the server. */
class PruneReportExports extends Command
{
    public const KEEP_DAYS = 7;

    protected $signature = 'reports:prune-exports';

    protected $description = 'Delete exported report files older than a week';

    public function handle(): int
    {
        $disk = Storage::disk(ExportReport::DISK);
        $cutoff = now()->subDays(self::KEEP_DAYS)->getTimestamp();
        $deleted = 0;

        foreach ($disk->allFiles('exports') as $file) {
            if ($disk->lastModified($file) < $cutoff) {
                $disk->delete($file);
                $deleted++;
            }
        }

        $this->info("{$deleted} old export(s) deleted.");

        return self::SUCCESS;
    }
}
