<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Staff who sign in with a PIN they chose themselves, at school, on the
 * screen of whoever manages the accounts; and a lock after too many wrong
 * tries, since pupils share the school's network.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('uses_pin')->default(false);
            $table->boolean('sign_in_pending')->default(false);
            $table->unsignedSmallInteger('failed_logins')->default(0);
            $table->timestamp('locked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['uses_pin', 'sign_in_pending', 'failed_logins', 'locked_at']);
        });
    }
};
