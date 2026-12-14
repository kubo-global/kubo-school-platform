<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The agent an apply came from, kept beside the approval (Bextrust Action Protocol, apply rule 4). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('operation_receipts', function (Blueprint $table) {
            $table->string('agent')->nullable()->after('approval');
        });
    }

    public function down(): void
    {
        Schema::table('operation_receipts', function (Blueprint $table) {
            $table->dropColumn('agent');
        });
    }
};
