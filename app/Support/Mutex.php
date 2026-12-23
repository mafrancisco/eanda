<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Serializes work inside a database transaction by locking one named row in `locks` until the transaction
 * ends. Use it instead of locking an organizations, branches or users row: those rows are parents of almost
 * every table, so inserts elsewhere hold shared locks on them and an exclusive lock there forms deadlocks.
 *
 * Lock rows are created ahead of time, when the organization, branch or user they belong to is created
 * (see names()), and a migration made them for everything that existed before. lock() creates a missing one
 * only as a fallback.
 */
final class Mutex
{
    /** Blocks until this transaction holds the named lock. Call it inside DB::transaction(). */
    public static function lock(string $name): void
    {
        $found = DB::table('locks')->where('name', $name)->lockForUpdate()->value('id');

        if ($found === null) {
            // Not prepared yet: the owner is being created in this very transaction (its audit entry comes
            // before its created hook), or it predates the locks table. Create the row here and lock it.
            self::prepare($name);
            DB::table('locks')->where('name', $name)->lockForUpdate()->value('id');
        }
    }

    /** Creates lock rows that do not exist yet. Safe inside the transaction that creates their owner. */
    public static function prepare(string ...$names): void
    {
        DB::table('locks')->insertOrIgnore(array_map(fn (string $n) => ['name' => $n], $names));
    }

    /**
     * @param  'organization'|'branch'|'user'  $kind
     * @return list<string> The locks an owner needs.
     */
    public static function names(string $kind, int $id): array
    {
        return match ($kind) {
            'organization' => ["audit:organization:{$id}", "numbers:organization:{$id}"],
            'branch' => ["numbers:branch:{$id}", "stock-count:branch:{$id}"],
            'user' => ["drawer-open:user:{$id}"],
        };
    }
}
