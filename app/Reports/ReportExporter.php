<?php

namespace App\Reports;

use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;

/** Writes a report to an Excel file or a PDF. Both read the same rows as the screen. */
final class ReportExporter
{
    public function __construct(private readonly ReportRunner $runner, private readonly ReportDocument $document) {}

    /** Streams every row into an .xlsx file at $path, so a long report never sits in memory. */
    public function xlsx(Report $report, ReportFilters $f, User $user, string $path): void
    {
        $doc = $this->document->build($report, $f, $user, withRows: false);
        $columns = $report->columns($f, $user);
        $bold = (new Style)->withFontBold(true);
        $money = (new Style)->withFormat('#,##0.00');
        $moneyBold = $money->withFontBold(true);

        $writer = new Writer;
        $writer->openToFile($path);

        $writer->addRow(Row::fromValuesWithStyle([$doc['business']], $bold));
        $writer->addRow(Row::fromValuesWithStyle([$doc['title']], $bold));
        foreach ($doc['filters'] as $line) {
            $writer->addRow(Row::fromValues([$line['label'], $line['value']]));
        }
        $writer->addRow(Row::fromValues(['Generated', $doc['generated_at'].' by '.$doc['generated_by']]));
        $writer->addRow(Row::fromValues([]));

        $writer->addRow(Row::fromValuesWithStyle(array_map(fn (Column $c) => $c->label, $columns), $bold));

        $styles = array_map(fn (Column $c) => $c->type === Column::MONEY ? $money : new Style, $columns);
        foreach ($this->runner->rows($report, $f, $user) as $row) {
            $writer->addRow(Row::fromValuesWithStyles(array_map(fn (Column $c) => $this->cell($c, $row[$c->key] ?? null), $columns), $styles));
        }

        if ($doc['totals'] !== []) {
            $cells = array_map(fn (Column $c, int $i) => $i === 0 ? 'Total' : (array_key_exists($c->key, $doc['totals']) ? $this->cell($c, $doc['totals'][$c->key]) : null), $columns, array_keys($columns));
            $writer->addRow(Row::fromValuesWithStyles($cells, array_map(fn (Column $c) => $c->type === Column::MONEY ? $moneyBold : $bold, $columns)));
        }

        foreach ($doc['summary'] as $line) {
            $writer->addRow(Row::fromValues([$line['label'], $line['type'] === 'money' ? (float) $line['value'] : $line['value']]));
        }
        foreach ($doc['notes'] as $note) {
            $writer->addRow(Row::fromValues(['Note', $note]));
        }

        $writer->close();
    }

    /** A PDF of the same document the print view shows, on A4 landscape. */
    public function pdf(Report $report, ReportFilters $f, User $user): string
    {
        $doc = $this->document->build($report, $f, $user);

        return Pdf::loadView('reports.document', ['doc' => $doc, 'pdf' => true])->setPaper('a4', 'landscape')->output();
    }

    /** Numbers stay numbers so a spreadsheet can add them up. */
    private function cell(Column $c, mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }

        return match ($c->type) {
            Column::MONEY, Column::DECIMAL => (float) $value,
            Column::INT => (int) $value,
            default => (string) $value,
        };
    }
}
