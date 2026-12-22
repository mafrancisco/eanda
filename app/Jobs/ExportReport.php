<?php

namespace App\Jobs;

use App\Models\User;
use App\Notifications\ReportReadyNotification;
use App\Reports\ReportExporter;
use App\Reports\ReportFilters;
use App\Reports\ReportRegistry;
use App\Services\AuditLogger;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * A large export, built on the queue. The user's access is checked again when it runs, because it
 * may have changed while the job waited.
 */
class ExportReport implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const DISK = 'local';

    public int $tries = 1;

    public int $timeout = 600;

    /** @param  array<string, mixed>  $filters  from ReportFilters::toArray() */
    public function __construct(
        public readonly int $userId,
        public readonly string $reportKey,
        public readonly array $filters,
        public readonly string $format,
    ) {}

    public function handle(ReportExporter $exporter, AuditLogger $audit): void
    {
        $user = User::query()->whereKey($this->userId)->where('is_active', true)->first();
        $report = ReportRegistry::find($this->reportKey);
        if ($user === null || $report === null || ! $report->visibleTo($user) || ! $user->can('reports.export')) {
            return;
        }

        Auth::guard()->setUser($user);
        $f = ReportFilters::fromArray($this->filters, $user);
        $name = Str::slug($report->title()).'-'.$f->from->format('Ymd').'-'.$f->to->format('Ymd').'.'.$this->format;
        $path = "exports/{$user->id}/".Str::uuid()->toString().'.'.$this->format;
        Storage::disk(self::DISK)->makeDirectory("exports/{$user->id}");

        if ($this->format === 'xlsx') {
            $exporter->xlsx($report, $f, $user, Storage::disk(self::DISK)->path($path));
        } else {
            Storage::disk(self::DISK)->put($path, $exporter->pdf($report, $f, $user));
        }

        $audit->record('report.exported', $user, [], ['report' => $report->key(), 'format' => $this->format, 'queued' => true, 'filters' => $f->query()], actor: $user);
        $user->notify(new ReportReadyNotification($report->title(), $path, $name));
    }
}
