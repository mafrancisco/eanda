<?php

namespace App\Reports;

use App\Models\User;
use App\Reports\Financial\ExpenseReport;
use App\Reports\Financial\OutstandingBalancesReport;
use App\Reports\Financial\PaymentMethodReport;
use App\Reports\Financial\PeriodSalesReport;
use App\Reports\Financial\ProfitSummaryReport;
use App\Reports\Financial\SalesByGroupReport;
use App\Reports\Inventory\FastSlowMovingReport;
use App\Reports\Inventory\PurchaseHistoryReport;
use App\Reports\Inventory\StockMovementReport;
use App\Reports\Inventory\StockReport;
use App\Reports\Inventory\TransferReport;
use App\Reports\Inventory\ValuationReport;
use App\Reports\Repairs\CompletionTimeReport;
use App\Reports\Repairs\RepairListReport;
use App\Reports\Repairs\TechnicianPerformanceReport;
use App\Reports\Repairs\WarrantyClaimsReport;

/** Every report, in the order the reports hub lists them. */
final class ReportRegistry
{
    /** @return list<Report> */
    public static function all(): array
    {
        return [
            new PeriodSalesReport(PeriodSalesReport::DAY),
            new PeriodSalesReport(PeriodSalesReport::WEEK),
            new PeriodSalesReport(PeriodSalesReport::MONTH),
            new PeriodSalesReport(PeriodSalesReport::YEAR),
            new SalesByGroupReport(SalesByGroupReport::BRANCH),
            new SalesByGroupReport(SalesByGroupReport::CASHIER),
            new ProfitSummaryReport,
            new PaymentMethodReport,
            new OutstandingBalancesReport,
            new ExpenseReport,

            new RepairListReport(RepairListReport::RECEIVED),
            new RepairListReport(RepairListReport::COMPLETED),
            new RepairListReport(RepairListReport::PENDING),
            new RepairListReport(RepairListReport::CANCELLED),
            new TechnicianPerformanceReport,
            new CompletionTimeReport,
            new WarrantyClaimsReport,

            new StockReport(StockReport::CURRENT),
            new ValuationReport,
            new StockReport(StockReport::LOW),
            new StockReport(StockReport::OUT),
            new StockMovementReport,
            new TransferReport,
            new PurchaseHistoryReport,
            new FastSlowMovingReport,
        ];
    }

    public static function find(string $key): ?Report
    {
        foreach (self::all() as $report) {
            if ($report->key() === $key) {
                return $report;
            }
        }

        return null;
    }

    /** @return list<Report> */
    public static function visibleTo(User $user): array
    {
        return array_values(array_filter(self::all(), fn (Report $r) => $r->visibleTo($user)));
    }
}
