<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Which copy a backup is: one on the school's own server ('local'), or one
 * that left it ('offsite'). Only an offsite copy survives the server itself
 * failing, so the school is shown each kind on its own.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('backup_logs', function (Blueprint $table) {
            $table->string('copy', 10)->default('local')->after('destination');
        });

        // What left the server before this column existed: a download from the
        // Backups page, and a dump kubo copied off the server.
        DB::table('backup_logs')
            ->where('destination', 'download')
            ->orWhere('destination', 'like', 'kubo backup%')
            ->update(['copy' => 'offsite']);
    }

    public function down(): void
    {
        Schema::table('backup_logs', function (Blueprint $table) {
            $table->dropColumn('copy');
        });
    }
};
