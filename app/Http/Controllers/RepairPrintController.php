<?php

namespace App\Http\Controllers;

use App\Models\RepairJob;
use App\Services\AuditLogger;
use App\Services\SettingsService;
use App\Support\RepairPrintData;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

class RepairPrintController extends Controller
{
    public const DOCUMENTS = ['service-order', 'claim-stub'];

    public const SIZES = ['58mm', '80mm', 'a4'];

    public function show(Request $request, RepairJob $repair, string $document, AuditLogger $audit, SettingsService $settings): View
    {
        abort_unless(in_array($document, self::DOCUMENTS, true), 404);
        $this->authorize('print', $repair);

        $size = $request->query('size') ?? $settings->get($request->user()->organization, 'receipt.paper_size', '80mm');
        abort_unless(in_array($size, self::SIZES, true), 422, 'Unknown paper size.');

        $audit->record('repair_job.printed', $repair, [], ['document' => $document, 'size' => $size], actor: $request->user());

        return view("print.{$document}", [
            'repair' => $repair,
            'document' => $document,
            'size' => $size,
            'title' => $document === 'service-order' ? 'Service order' : 'Claim stub',
            'reference' => $repair->tracking_number,
            'sizeUrls' => array_combine(self::SIZES, array_map(fn (string $s) => route('repairs.print', [$repair, $document, 'size' => $s]), self::SIZES)),
            'backUrl' => route('repairs.show', $repair),
            'backLabel' => 'Back to job',
            'data' => RepairPrintData::for($repair),
        ]);
    }
}
