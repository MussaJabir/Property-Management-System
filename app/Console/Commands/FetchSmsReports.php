<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Sms\DeliveryReports;
use App\Services\Sms\NextSmsClient;
use Illuminate\Console\Command;

class FetchSmsReports extends Command
{
    protected $signature = 'sms:fetch-reports';

    protected $description = 'Collect NextSMS delivery reports not received by callback.';

    public function handle(NextSmsClient $api, DeliveryReports $reports): int
    {
        if (! $api->configured() || $api->testMode()) {
            return self::SUCCESS;
        }

        $applied = 0;
        // Each call returns reports not collected before; stop when empty (cap the loop).
        for ($i = 0; $i < 20; $i++) {
            $batch = $api->reports();
            if ($batch === []) {
                break;
            }
            foreach ($batch as $report) {
                $applied += $reports->apply($report) ? 1 : 0;
            }
        }

        $this->info("Delivery reports applied: {$applied}");

        return self::SUCCESS;
    }
}
