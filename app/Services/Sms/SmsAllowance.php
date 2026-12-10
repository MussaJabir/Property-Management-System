<?php

declare(strict_types=1);

namespace App\Services\Sms;

use App\Models\Client;
use App\Models\Plan;
use App\Models\SmsMessage;
use Illuminate\Support\Facades\DB;

/**
 * How many SMS a client may still send. Each plan includes SMS parts per
 * month (reset on the 1st); extra SMS given by BJP do not reset and are used
 * once the month's allowance is gone. Rejected and test messages don't count.
 */
class SmsAllowance
{
    public function monthly(Client $client): int
    {
        $plan = Plan::query()->find($client->plan_id);

        return $plan instanceof Plan ? $plan->sms_per_month : 0;
    }

    public function usedThisMonth(Client $client): int
    {
        return (int) SmsMessage::query()->withoutGlobalScopes()
            ->where('tenant_id', $client->getKey())
            ->where('created_at', '>=', now()->startOfMonth())
            ->where('is_test', false)
            ->where('status', '!=', SmsMessage::STATUS_REJECTED)
            ->sum('parts');
    }

    public function remaining(Client $client): int
    {
        return max(0, $this->monthly($client) - $this->usedThisMonth($client)) + (int) $client->sms_extra_credits;
    }

    public function canSend(Client $client, int $parts): bool
    {
        return $this->remaining($client) >= $parts;
    }

    /**
     * After a send: whatever went past the month's allowance comes out of
     * the extra SMS.
     */
    public function recordSent(Client $client, int $parts, int $usedBefore): void
    {
        $monthly = $this->monthly($client);
        $overflow = max(0, $usedBefore + $parts - $monthly) - max(0, $usedBefore - $monthly);
        if ($overflow <= 0) {
            return;
        }

        DB::table('tenants')->where('id', $client->getKey())
            ->update(['sms_extra_credits' => DB::raw('GREATEST(sms_extra_credits - '.(int) $overflow.', 0)')]);
        $client->sms_extra_credits = max(0, (int) $client->sms_extra_credits - $overflow);
    }

    /** SMS parts a text needs: 160/153 characters plain, 70/67 with accents or emoji. */
    public static function partsFor(string $text): int
    {
        $gsm = preg_match('/^[\x0A\x0D\x20-\x7E£¥èéùìòÇØøÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉÄÖÑÜ§¿äöñüà€\^{}\\\\\[~\]|]*$/u', $text) === 1;
        $length = mb_strlen($text);
        [$single, $multi] = $gsm ? [160, 153] : [70, 67];

        return $length <= $single ? 1 : (int) ceil($length / $multi);
    }
}
