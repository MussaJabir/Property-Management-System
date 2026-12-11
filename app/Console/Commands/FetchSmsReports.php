<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\SmsMessage;
use App\Services\Sms\DeliveryReports;
use App\Services\Sms\NextSmsClient;
use Illuminate\Console\Command;

/**
 * Delivery status for SMS PMS sent, asked one message at a time by its
 * NextSMS message ID. It never reads the account's shared report inbox, so
 * other apps on the same NextSMS account keep getting their own reports.
 */
class FetchSmsReports extends Command
{
    /** Stop asking about a message after this many days. */
    private const LOOK_BACK_DAYS = 3;

    /** At most this many lookups per run (every 10 minutes). */
    private const PER_RUN = 200;

    protected $signature = 'sms:fetch-reports';

    protected $description = 'Check the delivery status of SMS PMS sent that are still waiting.';

    public function handle(NextSmsClient $api, DeliveryReports $reports): int
    {
        if (! $api->configured() || $api->testMode()) {
            return self::SUCCESS;
        }

        $applied = 0;

        SmsMessage::query()->withoutGlobalScopes()
            ->where('status', SmsMessage::STATUS_PENDING)
            ->where('is_test', false)
            ->whereNotNull('provider_message_id')
            ->where('created_at', '>=', now()->subDays(self::LOOK_BACK_DAYS))
            ->oldest('id')
            ->limit(self::PER_RUN)
            ->pluck('provider_message_id')
            ->each(function (string $messageId) use ($api, $reports, &$applied): void {
                $report = $api->report($messageId);
                if ($report !== null && $reports->apply($report)) {
                    $applied++;
                }
            });

        $this->info("Delivery reports applied: {$applied}");

        return self::SUCCESS;
    }
}
