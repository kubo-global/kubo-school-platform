<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('grades', function (Blueprint $table) {
            // Whether this grade's marks are entered in KUBO. Off for grades
            // graded elsewhere (often nursery): readiness then asks no subjects
            // of their classes, and usage and reports leave their marks out.
            $table->boolean('marks_in_kubo')->default(true)->after('student_login_enabled');
        });
    }

    public function down(): void
    {
        Schema::table('grades', function (Blueprint $table) {
            $table->dropColumn('marks_in_kubo');
        });
    }
};
