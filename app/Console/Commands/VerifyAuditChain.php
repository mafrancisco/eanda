<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Services\AuditLogger;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('audit:verify {--organization= : Only verify one organization}')]
#[Description('Recompute the audit trail hash chain and report tampered or missing rows')]
class VerifyAuditChain extends Command
{
    public function handle(): int
    {
        $organizations = $this->option('organization')
            ? [(int) $this->option('organization')]
            : AuditLog::withoutGlobalScopes()->distinct()->pluck('organization_id')->all();

        $failures = 0;
        $checked = 0;

        foreach ($organizations as $organizationId) {
            $previous = null;

            AuditLog::withoutGlobalScopes()->where('organization_id', $organizationId)->orderBy('id')
                ->chunk(1000, function ($rows) use (&$previous, &$failures, &$checked) {
                    foreach ($rows as $row) {
                        $checked++;
                        $raw = $row->getAttributes();

                        if ($raw['prev_hash'] !== $previous) {
                            $failures++;
                            $this->error("Row {$row->id}: chain broken (previous row missing or altered).");
                        } elseif (AuditLogger::hash($raw) !== $raw['row_hash']) {
                            $failures++;
                            $this->error("Row {$row->id}: content does not match its hash.");
                        }

                        $previous = $raw['row_hash'];
                    }
                });
        }

        if ($failures > 0) {
            $this->error("Audit verification failed: {$failures} problem(s) in {$checked} rows.");

            return self::FAILURE;
        }

        $this->info("Audit trail intact: {$checked} rows verified.");

        return self::SUCCESS;
    }
}
