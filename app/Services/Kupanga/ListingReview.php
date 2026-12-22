<?php

declare(strict_types=1);

namespace App\Services\Kupanga;

use App\Models\Client;
use App\Models\Unit;
use App\Models\User;
use App\Services\Sms\Sms;

/**
 * BJP staff's decision on a house an owner listed on Kupanga Tanzania. The
 * owner is told by SMS either way (in their language, from BJP's sender).
 */
class ListingReview
{
    public function __construct(private readonly Sms $sms) {}

    public function approve(Unit $unit): void
    {
        $unit->forceFill([
            'review_status' => Unit::REVIEW_APPROVED,
            'review_note' => null,
            'reviewed_at' => now(),
        ]);
        $unit->renewKupangaListing();

        $this->tell($unit, 'kupanga.sms_approved', [
            'url' => route('marketplace.room', ['tenant' => $unit->tenant_id, 'unit' => $unit->getKey()]),
        ]);
    }

    public function reject(Unit $unit, string $reason): void
    {
        $reason = trim($reason);

        $unit->forceFill([
            'review_status' => Unit::REVIEW_REJECTED,
            'review_note' => $reason,
            'reviewed_at' => now(),
        ])->save();

        $this->tell($unit, 'kupanga.sms_rejected', ['reason' => $reason]);
    }

    /** @param  array<string, string>  $replace */
    public function tell(Unit $unit, string $key, array $replace): void
    {
        $client = Client::query()->find($unit->tenant_id);
        $owner = User::query()
            ->where('tenant_id', $unit->tenant_id)
            ->where('type', User::TYPE_OPERATOR)
            ->whereNotNull('phone')
            ->oldest()
            ->first();

        $phone = $owner->phone ?? $client->contact_phone ?? null;
        if (! $phone) {
            return;
        }

        $locale = in_array($owner?->locale, ['en', 'sw'], true) ? $owner->locale : 'sw';
        $text = (string) __($key, ['house' => $unit->publicTitle(), ...$replace], $locale);

        $this->sms->platform((string) $phone, $text, 'kupanga_review');
    }
}
