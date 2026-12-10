<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every SMS PMS sends through NextSMS: who it was for, the text, parts used,
 * cost and delivery status. tenant_id is null for BJP's own platform messages.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sms_messages', function (Blueprint $table) {
            $table->id();
            $table->string('tenant_id')->nullable();
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            // e.g. portal_invite, request_alert, operator_activation, rent_due
            $table->string('purpose', 40);
            $table->string('sender', 20);
            $table->string('recipient', 20); // 255XXXXXXXXX
            $table->text('body');
            $table->unsignedSmallInteger('parts')->default(1);
            $table->decimal('price', 10, 2)->nullable(); // TZS, as NextSMS reports it
            // NextSMS messageId is a 64-bit number: kept as text.
            $table->string('provider_message_id', 32)->nullable();
            // pending | delivered | failed | rejected | test
            $table->string('status', 20)->default('pending');
            $table->string('status_detail')->nullable();
            $table->boolean('is_test')->default(false);
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'created_at']);
            $table->index('provider_message_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sms_messages');
    }
};
