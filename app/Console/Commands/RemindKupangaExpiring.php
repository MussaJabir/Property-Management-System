<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Unit;
use App\Services\Kupanga\ListingReview;
use App\Support\Kupanga;
use Illuminate\Console\Command;
use Stancl\Tenancy\Database\TenantScope;

/**
 * Kupanga listings last 30 days. Three days before a house comes off the
 * search, text the owner a link to "My houses" to renew it. Once per
 * listing period (renewing clears the mark).
 */
class RemindKupangaExpiring extends Command
{
    protected $signature = 'kupanga:remind-expiring';

    protected $description = 'SMS Kupanga owners whose house listing ends in the next 3 days';

    public const DAYS_BEFORE = 3;

    public function handle(ListingReview $review): int
    {
        $sent = 0;

        Unit::query()
            ->withoutGlobalScope(TenantScope::class)
            ->where('review_status', Unit::REVIEW_APPROVED)
            ->where('status', Unit::STATUS_VACANT)
            ->whereNull('expiry_reminded_at')
            ->whereBetween('listed_until', [now(), now()->addDays(self::DAYS_BEFORE)])
            ->with('property')
            ->chunkById(100, function ($units) use ($review, &$sent): void {
                foreach ($units as $unit) {
                    /** @var Unit $unit */
                    $review->tell($unit, 'kupanga.sms_expiring', [
                        'date' => (string) $unit->listed_until?->format('d/m/Y'),
                        'url' => Kupanga::mainUrl('manage/my-houses'),
                    ]);
                    $unit->forceFill(['expiry_reminded_at' => now()])->save();
                    $sent++;
                }
            });

        $this->info("Reminded {$sent} owner(s).");

        return self::SUCCESS;
    }
}
