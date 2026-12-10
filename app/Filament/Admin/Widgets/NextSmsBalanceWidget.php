<?php

declare(strict_types=1);

namespace App\Filament\Admin\Widgets;

use App\Services\Sms\NextSmsClient;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * BJP's NextSMS balance (one account for every client), checked at most every
 * 10 minutes. Turns red below the warning level so we top up in time.
 */
class NextSmsBalanceWidget extends BaseWidget
{
    /** Below this many SMS the card warns. */
    public const LOW_SMS = 1000;

    protected static ?int $sort = 1;

    protected ?string $pollingInterval = null;

    protected function getStats(): array
    {
        $api = app(NextSmsClient::class);
        if (! $api->configured()) {
            return [Stat::make('NextSMS balance', 'Not set up')->description('Add NEXTSMS_TOKEN on the server')->color('gray')];
        }

        $balance = Cache::remember('nextsms.balance', 600, function () use ($api): ?array {
            try {
                return $api->balance();
            } catch (Throwable) {
                return null;
            }
        });

        if ($balance === null) {
            return [Stat::make('NextSMS balance', 'Unavailable')->description('NextSMS did not answer; try again later')->color('gray')];
        }

        $sms = (int) ($balance['default_balance'] ?? 0);
        $low = $sms < self::LOW_SMS;

        return [
            Stat::make('NextSMS balance', number_format($sms).' SMS')
                ->description(($balance['display'] ?? '').($low ? ' · Top up soon' : ''))
                ->descriptionIcon('heroicon-m-chat-bubble-bottom-center-text')
                ->color($low ? 'danger' : 'success'),
        ];
    }
}
