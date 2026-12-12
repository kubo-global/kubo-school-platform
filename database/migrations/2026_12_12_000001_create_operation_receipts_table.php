<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('operation_receipts', function (Blueprint $table) {
            $table->id();
            $table->string('operation');
            $table->char('digest', 64);
            $table->json('effect');
            $table->string('actor')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['operation', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('operation_receipts');
    }
};
