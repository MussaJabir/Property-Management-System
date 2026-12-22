<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Review before a house goes public on Kupanga Tanzania. Houses listed by
 * owners on the free Listing plan wait for BJP staff ('pending'), then are
 * 'approved' or 'rejected' with a reason. Null = no review needed (units of
 * paying clients, listed as before).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('units', function (Blueprint $table) {
            $table->string('review_status', 20)->nullable()->index();
            $table->string('review_note', 500)->nullable();
            $table->timestamp('reviewed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('units', function (Blueprint $table) {
            $table->dropIndex(['review_status']);
            $table->dropColumn(['review_status', 'review_note', 'reviewed_at']);
        });
    }
};
