<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Kupanga Tanzania self-serve listing:
 * - `tenants.source`: how a client joined ('manual' = set up by BJP,
 *   'kupanga' = an owner who signed up on Kupanga to list a house).
 * - the free "Listing" plan those owners start on: a few houses, listing
 *   only, not shown on the pricing page.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->string('source', 20)->default('manual')->index();
        });

        // A fresh database gets the plan from PlanSeeder; only an existing
        // catalogue (production) is topped up here.
        if (! DB::table('plans')->exists()) {
            return;
        }

        $now = now();
        $plan = [
            'name' => 'Listing',
            'price_tzs' => 0,
            'billing_period' => 'monthly',
            'max_properties' => 3,
            'max_units' => 3,
            'max_operators' => 1,
            'features' => json_encode(['marketplace_listing']),
            'is_public' => false,
            'sms_per_month' => 0,
            'updated_at' => $now,
        ];

        if (DB::table('plans')->where('slug', 'listing')->exists()) {
            DB::table('plans')->where('slug', 'listing')->update($plan);
        } else {
            DB::table('plans')->insert([...$plan, 'slug' => 'listing', 'created_at' => $now]);
        }
    }

    public function down(): void
    {
        DB::table('plans')->where('slug', 'listing')
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('tenants')->whereColumn('tenants.plan_id', 'plans.id'))
            ->delete();

        Schema::table('tenants', function (Blueprint $table) {
            $table->dropIndex(['source']);
            $table->dropColumn('source');
        });
    }
};
