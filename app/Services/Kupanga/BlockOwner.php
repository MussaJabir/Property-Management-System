<?php

declare(strict_types=1);

namespace App\Services\Kupanga;

use App\Models\BlockedPhone;
use App\Models\Client;
use App\Models\ListingReport;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Blocks a Kupanga owner: their workspace is suspended (houses leave the
 * search, sign-in stops) and their phone numbers can never sign up again.
 * Only for owners on the free Listing plan; paying clients are handled in
 * Clients.
 */
class BlockOwner
{
    public function block(Client $client, string $reason): void
    {
        DB::transaction(function () use ($client, $reason): void {
            $phones = User::query()
                ->where('tenant_id', $client->getKey())
                ->whereNotNull('phone')
                ->pluck('phone')
                ->push($client->contact_phone)
                ->filter()
                ->unique();

            foreach ($phones as $phone) {
                BlockedPhone::query()->updateOrCreate(['phone' => (string) $phone], ['reason' => $reason]);
            }

            $client->update(['status' => 'suspended']);

            ListingReport::query()
                ->where('tenant_id', $client->getKey())
                ->where('status', ListingReport::STATUS_NEW)
                ->update(['status' => ListingReport::STATUS_HANDLED, 'handled_at' => now()]);
        });
    }
}
