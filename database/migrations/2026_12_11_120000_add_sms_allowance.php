<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SMS allowance: each plan includes SMS parts per month (0 until BJP sets
 * it), and BJP can give a client extra SMS that do not reset.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plans', function (Blueprint $table) {
            $table->unsignedInteger('sms_per_month')->default(0);
        });
        Schema::table('tenants', function (Blueprint $table) {
            $table->unsignedInteger('sms_extra_credits')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('plans', fn (Blueprint $table) => $table->dropColumn('sms_per_month'));
        Schema::table('tenants', fn (Blueprint $table) => $table->dropColumn('sms_extra_credits'));
    }
};
