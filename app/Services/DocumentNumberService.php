<?php

namespace App\Services;

use App\Enums\DocumentType;
use App\Models\Branch;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Sole issuer of human-readable document numbers.
 *
 * Call inside the same database transaction that saves the document, so a
 * rolled-back save also gives the number back. The sequence row is locked
 * with SELECT ... FOR UPDATE, and the unique index on the document's number
 * column is the final guard.
 *
 * Formats: {BRANCH}-{PREFIX}-{YYMMDD}-{NNNN}, for example MNL-RJ-260115-0007.
 * Customer codes are organization-wide: C-000001.
 */
class DocumentNumberService
{
    public function next(DocumentType $type, ?Branch $branch, ?Carbon $date = null): string
    {
        if ($type->isPerBranch() && $branch === null) {
            throw new InvalidArgumentException("A branch is required to number {$type->value}.");
        }

        $organizationId = $branch !== null ? $branch->organization_id : $this->organizationId();
        $branchId = $type->isPerBranch() ? $branch->id : null;
        $date = ($date ?? now())->copy()->timezone($this->timezone($branch));
        $period = $type->isDaily() ? $date->format('ymd') : 'all';

        $number = DB::transaction(function () use ($organizationId, $branchId, $type, $period): int {
            $key = [
                'organization_id' => $organizationId,
                'branch_id' => $branchId,
                'type' => $type->value,
                'period_key' => $period,
            ];

            // Lock the parent row first. This serializes numbering per branch (or per
            // organization) and avoids gap-lock deadlocks when the first row of a
            // new period is created by two requests at once. MySQL unique indexes
            // also ignore NULL branch ids, so organization-wide sequences need it.
            DB::table($branchId === null ? 'organizations' : 'branches')
                ->where('id', $branchId ?? $organizationId)
                ->lockForUpdate()
                ->first();

            $row = DB::table('document_sequences')->where($key)->lockForUpdate()->first();

            if ($row === null) {
                $id = DB::table('document_sequences')->insertGetId($key + [
                    'last_number' => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $row = (object) ['id' => $id, 'last_number' => 0];
            }

            $next = $row->last_number + 1;
            DB::table('document_sequences')->where('id', $row->id)->update([
                'last_number' => $next,
                'updated_at' => now(),
            ]);

            return $next;
        });

        $running = str_pad((string) $number, $type->width(), '0', STR_PAD_LEFT);

        return $type->isPerBranch()
            ? "{$branch->code}-{$type->prefix()}-{$period}-{$running}"
            : "{$type->prefix()}-{$running}";
    }

    private function organizationId(): int
    {
        $id = auth()->user()?->organization_id;

        if ($id === null) {
            throw new InvalidArgumentException('An organization is required to issue this number.');
        }

        return $id;
    }

    private function timezone(?Branch $branch): string
    {
        return $branch !== null ? $branch->organization->timezone : config('app.timezone');
    }
}
