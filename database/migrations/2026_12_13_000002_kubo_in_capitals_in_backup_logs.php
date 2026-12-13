<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The name is KUBO, in capitals. Backups that `kubo backup` recorded before it
 * wrote it so are shown with the right name too.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('backup_logs')
            ->where('destination', 'kubo backup, copied off the server')
            ->update(['destination' => 'KUBO backup, copied off the server']);
    }

    public function down(): void
    {
        // Nothing to undo: the old spelling was a mistake.
    }
};
