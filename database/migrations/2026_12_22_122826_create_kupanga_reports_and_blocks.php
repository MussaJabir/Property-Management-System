<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kupanga Tanzania safety and counts:
 * - listing_reports: a visitor reports a house (fake, broker, already let);
 * - blocked_phones: numbers BJP has blocked from listing again;
 * - units.call_taps / whatsapp_taps: how often renters tapped to contact.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('listing_reports', function (Blueprint $table) {
            $table->id();
            $table->string('tenant_id');
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreignUuid('unit_id')->constrained('units')->cascadeOnDelete();
            $table->string('reason', 20);
            $table->string('note', 500)->nullable();
            $table->string('reporter_phone', 20)->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('status', 20)->default('new');
            $table->timestamp('handled_at')->nullable();
            $table->timestamps();

            $table->index('tenant_id');
            $table->index(['status', 'created_at']);
        });

        Schema::create('blocked_phones', function (Blueprint $table) {
            $table->id();
            $table->string('phone', 20)->unique();
            $table->string('reason', 300)->nullable();
            $table->timestamps();
        });

        Schema::table('units', function (Blueprint $table) {
            $table->unsignedInteger('call_taps')->default(0);
            $table->unsignedInteger('whatsapp_taps')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('units', function (Blueprint $table) {
            $table->dropColumn(['call_taps', 'whatsapp_taps']);
        });
        Schema::dropIfExists('blocked_phones');
        Schema::dropIfExists('listing_reports');
    }
};
