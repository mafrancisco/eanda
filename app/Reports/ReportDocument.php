<?php

namespace App\Reports;

use App\Enums\RepairStatus;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * What a printed, PDF or Excel copy of a report shows: the business, the title, the filters in words,
 * the rows, the totals, the summary and the warnings.
 */
final class ReportDocument
{
    /** Print and PDF stop here. Longer reports go to Excel. */
    public const MAX_PRINT_ROWS = 5000;

    public function __construct(private readonly ReportRunner $runner) {}

    /** @return array<string, mixed> */
    public function build(Report $report, ReportFilters $f, User $user, bool $withRows = true): array
    {
        $rows = [];
        if ($withRows) {
            foreach ($this->runner->rows($report, $f, $user) as $i => $row) {
                if ($i >= self::MAX_PRINT_ROWS) {
                    break;
                }
                $rows[] = $row;
            }
        }

        return [
            'business' => (string) DB::table('organizations')->where('id', $f->organizationId)->value('name'),
            'title' => $report->title(),
            'description' => $report->description(),
            'filters' => $this->describe($report, $f),
            'columns' => array_map(fn (Column $c) => $c->toArray(), $report->columns($f, $user)),
            'rows' => $rows,
            'totals' => $this->runner->totals($report, $f, $user),
            'summary' => $report->summary($f, $user),
            'notes' => $report->notes($f, $user),
            'generated_at' => now($f->timezone)->format('M j, Y g:i A'),
            'generated_by' => $user->name,
        ];
    }

    /**
     * The filters in words, for the top of a printed copy.
     *
     * @return list<array{label: string, value: string}>
     */
    public function describe(Report $report, ReportFilters $f): array
    {
        $used = $report->filters();
        $out = [];

        if (in_array('dates', $used, true)) {
            $out[] = ['label' => 'Dates', 'value' => $f->from->format('M j, Y').' to '.$f->to->format('M j, Y')];
        } else {
            $out[] = ['label' => 'As of', 'value' => now($f->timezone)->format('M j, Y g:i A')];
        }

        $branches = DB::table('branches')->whereIn('id', $f->branchIds)->orderBy('name')->pluck('name')->all();
        $out[] = ['label' => count($branches) === 1 ? 'Branch' : 'Branches', 'value' => implode(', ', $branches)];

        if ($f->type !== null && in_array('type', $used, true)) {
            $out[] = ['label' => 'Type', 'value' => self::typeLabel($f->type)];
        }
        if ($f->paymentMethodId !== null && in_array('method', $used, true)) {
            $out[] = ['label' => 'Payment method', 'value' => (string) DB::table('payment_methods')->where('id', $f->paymentMethodId)->value('name')];
        }
        if ($f->staffId !== null && in_array('staff', $used, true)) {
            $out[] = ['label' => 'Staff', 'value' => (string) DB::table('users')->where('id', $f->staffId)->value('name')];
        }
        if ($f->repairStatus !== null && in_array('status', $used, true)) {
            $out[] = ['label' => 'Status', 'value' => RepairStatus::tryFrom($f->repairStatus)?->label() ?? $f->repairStatus];
        }
        if ($f->ownTechnicianId !== null && $report->group() === Report::REPAIRS) {
            $out[] = ['label' => 'Scope', 'value' => 'Your own jobs'];
        }

        return $out;
    }

    public static function typeLabel(string $type): string
    {
        return match ($type) {
            'repair' => 'Repair', 'parts_sale' => 'Parts sale', 'accessories_sale' => 'Accessories sale',
            'service' => 'Service', 'package' => 'Package', 'misc' => 'Miscellaneous', default => $type,
        };
    }
}
