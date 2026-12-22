<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kupanga listings last 30 days from approval; the owner renews from
 * "My houses" (an SMS reminds them a few days before). Paying clients'
 * units are not reviewed and never expire (both columns stay null).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('units', function (Blueprint $table) {
            $table->timestamp('listed_until')->nullable()->index();
            $table->timestamp('expiry_reminded_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('units', function (Blueprint $table) {
            $table->dropIndex(['listed_until']);
            $table->dropColumn(['listed_until', 'expiry_reminded_at']);
        });
    }
};
