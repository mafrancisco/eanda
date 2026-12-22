<?php

namespace App\Http\Controllers;

use App\Enums\RepairStatus;
use App\Jobs\ExportReport;
use App\Models\PaymentMethod;
use App\Models\User;
use App\Notifications\ReportReadyNotification;
use App\Reports\Report;
use App\Reports\ReportDocument;
use App\Reports\ReportExporter;
use App\Reports\ReportFilters;
use App\Reports\ReportRegistry;
use App\Reports\ReportRunner;
use App\Services\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The reports hub and every report: on screen, printed, and exported to Excel or PDF. One runner feeds
 * them all. Large exports go to the queue and the user is told when the file is ready.
 */
class ReportController extends Controller
{
    /** Excel files with more rows than this are built on the queue. */
    public const XLSX_SYNC_ROWS = 5000;

    /** PDFs with more rows than this are built on the queue. */
    public const PDF_SYNC_ROWS = 500;

    public function __construct(private readonly ReportRunner $runner) {}

    public function index(Request $request): Response
    {
        $visible = ReportRegistry::visibleTo($request->user());
        abort_if($visible === [], 403);

        $groups = [];
        foreach ($visible as $report) {
            $groups[$report->group()][] = ['key' => $report->key(), 'title' => $report->title(), 'description' => $report->description()];
        }

        return Inertia::render('reports/Index', ['groups' => $groups]);
    }

    public function show(Request $request, string $key): Response
    {
        [$report, $user, $f] = $this->resolve($request, $key);
        $page = $this->runner->page($report, $f, $user, (int) $request->query('page', '1'));

        return Inertia::render('reports/Show', [
            'report' => ['key' => $report->key(), 'title' => $report->title(), 'description' => $report->description(), 'group' => $report->group(), 'filters' => $report->filters()],
            'columns' => array_map(fn ($c) => $c->toArray(), $report->columns($f, $user)),
            'rows' => $page,
            'totals' => $this->runner->totals($report, $f, $user),
            'summary' => $report->summary($f, $user),
            'notes' => $report->notes($f, $user),
            'applied' => [...$f->query(), 'from' => $f->from->format('Y-m-d'), 'to' => $f->to->format('Y-m-d')],
            'options' => $this->options($report, $user),
            'can' => ['export' => $user->can('reports.export')],
        ]);
    }

    public function print(Request $request, string $key, ReportDocument $document): View
    {
        [$report, $user, $f] = $this->resolve($request, $key);

        return view('reports.document', [
            'doc' => $document->build($report, $f, $user),
            'pdf' => false,
            'backUrl' => route('reports.show', [$report->key(), ...$f->query()]),
        ]);
    }

    public function export(Request $request, string $key, string $format, ReportExporter $exporter, AuditLogger $audit): RedirectResponse|StreamedResponse|BinaryFileResponse
    {
        abort_unless(in_array($format, ['xlsx', 'pdf'], true), 404);
        [$report, $user, $f] = $this->resolve($request, $key);
        abort_unless($user->can('reports.export'), 403);

        $rows = $this->runner->total($report, $f, $user);
        $name = Str::slug($report->title()).'-'.$f->from->format('Ymd').'-'.$f->to->format('Ymd').'.'.$format;

        if ($format === 'pdf' && $rows > ReportDocument::MAX_PRINT_ROWS) {
            Inertia::flash('toast', ['type' => 'error', 'message' => __('This report has :n rows, too many for a PDF. Export it to Excel instead.', ['n' => number_format($rows)])]);

            return back();
        }

        if ($rows > ($format === 'xlsx' ? self::XLSX_SYNC_ROWS : self::PDF_SYNC_ROWS)) {
            ExportReport::dispatch($user->id, $report->key(), $f->toArray(), $format);
            Inertia::flash('toast', ['type' => 'success', 'message' => __('This is a large report. It is being prepared, and you will get a notification when the file is ready.')]);

            return back();
        }

        $audit->record('report.exported', $user, [], ['report' => $report->key(), 'format' => $format, 'queued' => false, 'filters' => $f->query()], actor: $user);

        if ($format === 'pdf') {
            $binary = $exporter->pdf($report, $f, $user);

            return response()->streamDownload(fn () => print ($binary), $name, ['Content-Type' => 'application/pdf']);
        }

        $tmp = tempnam(sys_get_temp_dir(), 'report').'.xlsx';
        $exporter->xlsx($report, $f, $user, $tmp);

        return response()->download($tmp, $name, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])->deleteFileAfterSend();
    }

    /** A file made on the queue, downloaded through the notification that announced it. */
    public function download(Request $request, string $notification): BinaryFileResponse
    {
        $note = $request->user()->notifications()->whereKey($notification)->firstOrFail();
        $data = $note->data;
        abort_unless(($data['kind'] ?? null) === ReportReadyNotification::KIND, 404);

        $path = (string) ($data['export_path'] ?? '');
        // The path was written by the export job. Refuse anything outside this user's folder.
        abort_unless(str_starts_with($path, 'exports/'.$request->user()->id.'/') && ! str_contains($path, '..'), 404);
        abort_unless(Storage::disk(ExportReport::DISK)->exists($path), 410, __('This file has expired. Export the report again.'));

        $note->markAsRead();

        // Streamed from disk with a known type, so a large file is never read into memory to guess it.
        $type = str_ends_with($path, '.pdf') ? 'application/pdf' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

        return response()->download(Storage::disk(ExportReport::DISK)->path($path), (string) ($data['file_name'] ?? basename($path)), ['Content-Type' => $type]);
    }

    /** @return array{0: Report, 1: User, 2: ReportFilters} */
    private function resolve(Request $request, string $key): array
    {
        $user = $request->user();
        $report = ReportRegistry::find($key);
        abort_if($report === null, 404);
        abort_unless($report->visibleTo($user), 403);

        $today = CarbonImmutable::now($user->organization->timezone ?: 'UTC')->startOfDay();

        return [$report, $user, ReportFilters::fromRequest($request, $user, $report->defaultFrom($today))];
    }

    /**
     * The choices each filter offers, limited to what this user may see.
     *
     * @return array<string, mixed>
     */
    private function options(Report $report, User $user): array
    {
        $used = $report->filters();
        $branches = $user->organization->branches()->whereIn('id', $user->accessibleBranchIds())->orderBy('name')->get(['id', 'name']);

        return [
            'branches' => $branches->map(fn ($b) => ['value' => $b->id, 'label' => $b->name])->values(),
            'types' => in_array('type', $used, true) ? array_map(fn (string $t) => ['value' => $t, 'label' => ReportDocument::typeLabel($t)], ReportFilters::TYPES) : [],
            'methods' => in_array('method', $used, true) ? PaymentMethod::query()->orderBy('sort_order')->get(['id', 'name'])->map(fn ($m) => ['value' => $m->id, 'label' => $m->name])->values() : [],
            'staff' => in_array('staff', $used, true)
                ? User::query()->whereHas('branches', fn ($q) => $q->whereIn('branches.id', $user->accessibleBranchIds()))->orderBy('name')->get(['id', 'name'])->map(fn ($u) => ['value' => $u->id, 'label' => $u->name])->values()
                : [],
            'statuses' => in_array('status', $used, true) ? array_map(fn (RepairStatus $s) => ['value' => $s->value, 'label' => $s->label()], RepairStatus::cases()) : [],
        ];
    }
}
