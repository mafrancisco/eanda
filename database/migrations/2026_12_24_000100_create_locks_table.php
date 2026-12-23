<?php

use App\Support\Mutex;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Rows used only as mutexes (App\Support\Mutex). Nothing references this table, so locking a row here
        // never collides with the shared locks that foreign keys take on organizations, branches and users.
        Schema::create('locks', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();
        });

        // Lock rows for everything that already exists. New records get theirs when they are created.
        $names = [];
        foreach (DB::table('organizations')->pluck('id') as $id) {
            array_push($names, ...Mutex::names('organization', (int) $id));
        }
        foreach (DB::table('branches')->pluck('id') as $id) {
            array_push($names, ...Mutex::names('branch', (int) $id));
        }
        foreach (DB::table('users')->pluck('id') as $id) {
            array_push($names, ...Mutex::names('user', (int) $id));
        }
        foreach (array_chunk($names, 500) as $chunk) {
            DB::table('locks')->insertOrIgnore(array_map(fn (string $n) => ['name' => $n], $chunk));
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('locks');
    }
};
