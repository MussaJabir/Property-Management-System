<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Client;
use App\Models\Plan;
use App\Models\User;

/**
 * A workspace on the free Listing plan: an owner who signed up on Kupanga
 * Tanzania to list a few houses. Their dashboard is cut down to "My houses"
 * until they move to a full PMS plan.
 */
final class ListingOnly
{
    public static function client(?Client $client): bool
    {
        return $client?->plan?->slug === Plan::LISTING_SLUG;
    }

    public static function user(mixed $user): bool
    {
        if (! $user instanceof User || ! $user->isOperator()) {
            return false;
        }

        $client = $user->client;

        return $client instanceof Client && self::client($client);
    }

    public static function forCurrentUser(): bool
    {
        return self::user(auth('web')->user());
    }
}
