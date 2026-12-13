<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A receipt says who applied a change (actor) and, when someone approved it
 * first, which approval it carries out: for example the Bextrust ask a key
 * holder said yes to on their phone, for exactly this digest.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('operation_receipts', function (Blueprint $table) {
            $table->string('approval')->nullable()->after('actor');
        });
    }

    public function down(): void
    {
        Schema::table('operation_receipts', function (Blueprint $table) {
            $table->dropColumn('approval');
        });
    }
};
