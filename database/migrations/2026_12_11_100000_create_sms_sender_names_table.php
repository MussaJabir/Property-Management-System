<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sender names clients ask for. BJP registers each one in NextSMS by hand
 * and records the outcome here; a client's SMS go out only under its
 * approved (current) name.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sms_sender_names', function (Blueprint $table) {
            $table->id();
            $table->string('tenant_id');
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->string('name', 11);
            // requested | pending | approved | rejected
            $table->string('status', 20)->default('requested');
            // The approved name the client's SMS go out under (one per client).
            $table->boolean('is_current')->default(false);
            $table->string('rejection_reason', 500)->nullable();
            $table->foreignId('requested_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sms_sender_names');
    }
};
