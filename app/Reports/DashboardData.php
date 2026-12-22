<?php

namespace App\Reports;

use App\Enums\RepairStatus;
use App\Models\CashDrawer;
use App\Models\InventoryAdjustment;
use App\Models\InventoryTransfer;
use App\Models\PurchaseOrder;
use App\Models\StockCount;
use App\Models\Transaction;
use App\Models\User;
use App\Reports\Financial\PeriodSalesReport;
use App\Reports\Financial\SalesByGroupReport;
use App\Services\CashDrawerService;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The numbers behind every dashboard. Each one comes from Metrics or from a report, the same code the
 * reports use, so a card and the report it links to always agree.
 */
final class DashboardData
{
    public function __construct(private readonly ReportRunner $runner) {}

    /**
     * The ten cards. Sales today, this month and this year are counted to today. The rest follow the
     * chosen date range. Every card follows the branch, type and staff filters.
     *
     * @return list<array{key: string, label: string, value: string|int, type: string, basis: string, report: string|null}>
     */
    public function kpis(ReportFilters $f, User $user): array
    {
        $today = CarbonImmutable::now($f->timezone)->startOfDay();
        $salesBetween = fn (CarbonImmutable $from) => Metrics::sales($f->between($from, $today))['sales'];
        $repairBills = Metrics::salesQuery($f)->where('t.type', 'repair')->selectRaw('COUNT(*) AS c')->value('c');

        $cards = [
            ['key' => 'sales_today', 'label' => 'Sales today', 'value' => $salesBetween($today), 'type' => 'money', 'basis' => 'Today', 'report' => 'daily-sales'],
            ['key' => 'sales_month', 'label' => 'Sales this month', 'value' => $salesBetween($today->startOfMonth()), 'type' => 'money', 'basis' => 'Month to date', 'report' => 'monthly-sales'],
            ['key' => 'sales_year', 'label' => 'Sales this year', 'value' => $salesBetween($today->startOfYear()), 'type' => 'money', 'basis' => 'Year to date', 'report' => 'annual-sales'],
            ['key' => 'repair_transactions', 'label' => 'Repair bills completed', 'value' => (int) $repairBills, 'type' => 'int', 'basis' => 'In the range', 'report' => 'repairs-completed'],
            ['key' => 'pending_repairs', 'label' => 'Pending repairs', 'value' => Metrics::pendingRepairs($f), 'type' => 'int', 'basis' => 'Now', 'report' => 'repairs-pending'],
            ['key' => 'completed_repairs', 'label' => 'Repairs released', 'value' => Metrics::completedRepairsQuery($f)->count(), 'type' => 'int', 'basis' => 'In the range', 'report' => 'repairs-completed'],
            ['key' => 'active_customers', 'label' => 'Active customers', 'value' => Metrics::activeCustomers($f), 'type' => 'int', 'basis' => 'Recent transactions', 'report' => null],
            ['key' => 'inventory_value', 'label' => 'Inventory value', 'value' => Metrics::inventoryValue($f), 'type' => 'money', 'basis' => 'Now, at average cost', 'report' => 'valuation'],
            ['key' => 'low_stock', 'label' => 'Low-stock items', 'value' => Metrics::lowStockQuery($f)->count(), 'type' => 'int', 'basis' => 'Now', 'report' => 'low-stock'],
            ['key' => 'outstanding', 'label' => 'Outstanding balances', 'value' => Metrics::outstanding($f), 'type' => 'money', 'basis' => 'Owed today', 'report' => 'outstanding-balances'],
        ];

        // Cost-based figures stay hidden from people who may not see costs.
        if (! $user->can('products.view-cost')) {
            $cards = array_values(array_filter($cards, fn (array $c) => $c['key'] !== 'inventory_value'));
        }

        return $cards;
    }

    /** @return array<string, mixed> */
    public function charts(ReportFilters $f, User $user): array
    {
        $daily = $this->runner->rows(new PeriodSalesReport(PeriodSalesReport::DAY), $f, $user);
        $trend = [];
        foreach ($daily as $row) {
            $trend[] = ['label' => $row['period'], 'sales' => $row['sales'], 'collections' => $row['collections']];
        }

        $year = $f->to->year;
        $monthly = fn (int $y) => array_map(
            fn (array $r) => $r['sales'],
            iterator_to_array($this->runner->rows(new PeriodSalesReport(PeriodSalesReport::MONTH), $f->between(
                CarbonImmutable::create($y, 1, 1, 0, 0, 0, $f->timezone),
                CarbonImmutable::create($y, 12, 31, 0, 0, 0, $f->timezone),
            ), $user), false),
        );

        $byBranch = iterator_to_array($this->runner->rows(new SalesByGroupReport(SalesByGroupReport::BRANCH), $f, $user), false);
        $branchNames = DB::table('branches')->whereIn('id', $f->branchIds)->orderBy('name')->pluck('name', 'id');

        $types = Metrics::salesQuery($f)->selectRaw('t.type AS k, SUM(t.grand_total) AS s, COUNT(*) AS c')->groupBy('k')->orderByDesc('s')->get();
        $statuses = Metrics::receivedRepairsQuery($f)->selectRaw('j.status_code AS k, COUNT(*) AS c')->groupBy('k')->get()->keyBy('k');

        $soldLines = fn () => DB::table('transaction_items as ti')->joinSub(Metrics::salesQuery($f)->select('t.id'), 's', 's.id', '=', 'ti.transaction_id');
        $parts = $soldLines()->whereNotNull('ti.product_id')->join('products as p', 'p.id', '=', 'ti.product_id')
            ->groupBy('p.id', 'p.name')->selectRaw('p.name AS label, SUM(ti.quantity) AS units, SUM(ti.line_total - ti.tax_amount) AS revenue')
            ->orderByDesc('units')->limit(8)->get();
        $services = $soldLines()->whereNotNull('ti.service_id')->join('services as sv', 'sv.id', '=', 'ti.service_id')
            ->groupBy('sv.id', 'sv.name')->selectRaw('sv.name AS label, COUNT(*) AS times, SUM(ti.line_total - ti.tax_amount) AS revenue')
            ->orderByDesc('revenue')->limit(8)->get();

        $stock = DB::table('inventory_stocks as s')->where('s.organization_id', $f->organizationId)->whereIn('s.branch_id', $f->branchIds)->where('s.quantity_on_hand', '>', 0)
            ->groupBy('s.branch_id')->selectRaw('s.branch_id AS k, SUM(s.quantity_on_hand) AS units, SUM(s.quantity_on_hand * s.average_cost) AS value')->get()->keyBy('k');

        $seeCost = $user->can('products.view-cost');

        return [
            'trend' => $trend,
            'monthly' => ['this_year' => $year, 'last_year' => $year - 1, 'current' => $monthly($year), 'previous' => $monthly($year - 1)],
            'by_branch' => array_map(fn (array $r) => ['label' => $r['name'], 'value' => $r['sales']], $byBranch),
            'by_type' => $types->map(fn ($r) => ['label' => ReportDocument::typeLabel((string) $r->k), 'value' => (string) Money::of((string) $r->s), 'count' => (int) $r->c])->values()->all(),
            'repair_status' => collect(RepairStatus::cases())->map(fn (RepairStatus $s) => ['label' => $s->label(), 'color' => $s->color(), 'value' => (int) ($statuses->get($s->value)->c ?? 0)])
                ->filter(fn (array $r) => $r['value'] > 0)->values()->all(),
            'top_parts' => $parts->map(fn ($r) => ['label' => (string) $r->label, 'units' => (int) $r->units, 'revenue' => (string) Money::of((string) $r->revenue)])->all(),
            'top_services' => $services->map(fn ($r) => ['label' => (string) $r->label, 'times' => (int) $r->times, 'revenue' => (string) Money::of((string) $r->revenue)])->all(),
            'inventory_by_branch' => $branchNames->map(fn ($name, $id) => [
                'label' => (string) $name,
                'units' => (int) ($stock->get($id)->units ?? 0),
                'value' => $seeCost ? (string) Money::of((string) ($stock->get($id)->value ?? '0')) : null,
            ])->values()->all(),
        ];
    }

    /**
     * One row per branch, nine columns, each from the same definitions as the cards.
     *
     * @return list<array<string, mixed>>
     */
    public function branchOverview(ReportFilters $f, User $user): array
    {
        $rows = [];
        foreach (DB::table('branches')->whereIn('id', $f->branchIds)->where('is_active', true)->orderBy('name')->get(['id', 'code', 'name']) as $b) {
            $one = $f->onlyBranch((int) $b->id);
            $sales = Metrics::sales($one);
            $rows[] = [
                'id' => (int) $b->id,
                'code' => $b->code,
                'name' => $b->name,
                'sales' => $sales['sales'],
                'transactions' => $sales['count'],
                'collections' => Metrics::collections($one)['net'],
                'pending_repairs' => Metrics::pendingRepairs($one),
                'completed_repairs' => Metrics::completedRepairsQuery($one)->count(),
                'outstanding' => Metrics::outstanding($one),
                'inventory_value' => $user->can('products.view-cost') ? Metrics::inventoryValue($one) : null,
                'low_stock' => Metrics::lowStockQuery($one)->count(),
            ];
        }

        return $rows;
    }

    /**
     * What a branch manager should look at today.
     *
     * @return list<array{label: string, value: int, href: string|null}>
     */
    public function managerQueue(ReportFilters $f): array
    {
        $branches = $f->branchIds;

        return [
            ['label' => 'Adjustments waiting for approval', 'value' => InventoryAdjustment::query()->whereIn('branch_id', $branches)->where('status', InventoryAdjustment::PENDING)->count(), 'href' => route('inventory.adjustments.index', ['status' => 'pending'], false)],
            ['label' => 'Transfer requests to approve', 'value' => InventoryTransfer::query()->whereIn('from_branch_id', $branches)->where('status', InventoryTransfer::REQUESTED)->count(), 'href' => route('inventory.transfers.index', ['status' => 'requested'], false)],
            ['label' => 'Purchase orders to approve', 'value' => PurchaseOrder::query()->whereIn('branch_id', $branches)->where('status', PurchaseOrder::PENDING_APPROVAL)->count(), 'href' => route('purchasing.orders.index', ['status' => 'pending_approval'], false)],
            ['label' => 'Drawers to reconcile', 'value' => CashDrawer::query()->whereIn('branch_id', $branches)->where('status', CashDrawer::CLOSED)->count(), 'href' => route('cash-drawers.index', ['status' => 'closed'], false)],
            ['label' => 'Drawers open now', 'value' => CashDrawer::query()->whereIn('branch_id', $branches)->where('status', CashDrawer::OPEN)->count(), 'href' => route('cash-drawers.index', ['status' => 'open'], false)],
            ['label' => 'Ready for pickup', 'value' => Metrics::repairsQuery($f)->where('j.status_code', RepairStatus::ReadyForPickup->value)->count(), 'href' => route('repairs.index', ['status' => 'ready_for_pickup'], false)],
            ['label' => 'Overdue repairs', 'value' => Metrics::repairsQuery($f)->whereNotIn('j.status_code', Metrics::terminalStatuses())->whereNotNull('j.estimated_completion_at')->where('j.estimated_completion_at', '<', now())->count(), 'href' => route('repairs.index', ['overdue' => 1], false)],
        ];
    }

    /** @return array<string, mixed> */
    public function cashier(User $user, int $branchId): array
    {
        $today = CarbonImmutable::now($user->organization->timezone ?: 'UTC')->startOfDay();
        $f = ReportFilters::for($user->organization, [$branchId], $today, $today);
        $mine = new ReportFilters($f->organizationId, $f->timezone, $today, $today, [$branchId], staffId: $user->id);
        $drawer = app(CashDrawerService::class)->openFor($user, $branchId);
        $sales = Metrics::sales($mine);

        return [
            'drawer' => $drawer ? [
                'id' => $drawer->id,
                'opened_at' => $drawer->opened_at->toIso8601String(),
                'expected' => $user->can('cash-drawer.view-variance') ? (string) app(CashDrawerService::class)->expected($drawer) : null,
            ] : null,
            'today' => ['count' => $sales['count'], 'sales' => $sales['sales'], 'collected' => Metrics::collections($mine)['net']],
            'ready' => DB::table('repair_jobs as j')->join('customers as c', 'c.id', '=', 'j.customer_id')
                ->where('j.organization_id', $f->organizationId)->where('j.branch_id', $branchId)->whereNull('j.deleted_at')
                ->where('j.status_code', RepairStatus::ReadyForPickup->value)->orderBy('j.completed_at')->limit(10)
                ->get(['j.id', 'j.tracking_number', 'c.full_name', 'c.phone', 'j.balance', 'j.completed_at'])
                ->map(fn ($r) => ['id' => (int) $r->id, 'tracking_number' => $r->tracking_number, 'customer' => $r->full_name, 'phone' => $r->phone, 'balance' => (string) Money::of((string) $r->balance), 'ready_at' => $r->completed_at])->all(),
            'owed_count' => Transaction::query()->where('branch_id', $branchId)->where('status', '!=', Transaction::VOIDED)->where('balance', '>', 0)->count(),
        ];
    }

    /** @return array<string, mixed> */
    public function technician(User $user): array
    {
        $jobs = DB::table('repair_jobs as j')->join('customers as c', 'c.id', '=', 'j.customer_id')->join('devices as d', 'd.id', '=', 'j.device_id')
            ->where('j.organization_id', $user->organization_id)->where('j.technician_id', $user->id)->whereNull('j.deleted_at')
            ->whereNotIn('j.status_code', Metrics::terminalStatuses());

        $byStatus = (clone $jobs)->selectRaw('j.status_code AS k, COUNT(*) AS c')->groupBy('k')->pluck('c', 'k');
        $list = fn ($q) => $q->orderByRaw('j.estimated_completion_at IS NULL, j.estimated_completion_at')->limit(10)
            ->get(['j.id', 'j.tracking_number', 'j.status_code', 'j.priority', 'j.estimated_completion_at', 'c.full_name', 'd.brand_text', 'd.model_text'])
            ->map(fn ($r) => [
                'id' => (int) $r->id, 'tracking_number' => $r->tracking_number, 'status' => RepairStatus::from($r->status_code)->label(),
                'priority' => $r->priority, 'due' => $r->estimated_completion_at, 'customer' => $r->full_name, 'device' => trim("{$r->brand_text} {$r->model_text}"),
                'overdue' => $r->estimated_completion_at !== null && $r->estimated_completion_at < now()->toDateTimeString(),
            ])->all();

        return [
            'by_status' => collect(RepairStatus::cases())->filter(fn (RepairStatus $s) => ! $s->isTerminal())
                ->map(fn (RepairStatus $s) => ['label' => $s->label(), 'color' => $s->color(), 'value' => (int) ($byStatus[$s->value] ?? 0)])->values()->all(),
            'due' => $list(clone $jobs),
            'awaiting_parts' => $list((clone $jobs)->where('j.status_code', RepairStatus::AwaitingParts->value)),
        ];
    }

    /** @return array<string, mixed> */
    public function inventory(User $user, ReportFilters $f): array
    {
        $branches = $f->branchIds;
        $low = Metrics::lowStockQuery($f)->join('branches as b', 'b.id', '=', 's.branch_id')->orderBy('s.quantity_on_hand')->limit(10)
            ->get(['p.name', 'p.sku', 's.quantity_on_hand', 'p.reorder_level', 'b.name as branch'])
            ->map(fn ($r) => ['product' => $r->name, 'sku' => $r->sku, 'on_hand' => (int) $r->quantity_on_hand, 'reorder_level' => (int) $r->reorder_level, 'branch' => $r->branch])->all();

        return [
            'low_count' => Metrics::lowStockQuery($f)->count(),
            'low' => $low,
            'incoming' => InventoryTransfer::query()->whereIn('to_branch_id', $branches)->where('status', InventoryTransfer::IN_TRANSIT)->count(),
            'to_release' => InventoryTransfer::query()->whereIn('from_branch_id', $branches)->where('status', InventoryTransfer::APPROVED)->count(),
            'to_receive' => PurchaseOrder::query()->whereIn('branch_id', $branches)->whereIn('status', PurchaseOrder::RECEIVABLE)->count(),
            'open_counts' => StockCount::query()->whereIn('branch_id', $branches)->whereIn('status', StockCount::OPEN)->count(),
        ];
    }
}
