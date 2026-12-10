<?php

declare(strict_types=1);

namespace App\Services\Sms;

use App\Models\SmsMessage;
use Illuminate\Support\Carbon;

/**
 * Applies NextSMS delivery results (from the callback or the reports
 * endpoint) to sms_messages, matched by messageId.
 */
class DeliveryReports
{
    /**
     * @param  array<string, mixed>  $report  one result: messageId, status{groupName,name}, doneAt
     */
    public function apply(array $report): bool
    {
        $id = isset($report['messageId']) ? (string) $report['messageId'] : '';
        if ($id === '') {
            return false;
        }

        $status = is_array($report['status'] ?? null) ? $report['status'] : [];
        $group = strtoupper((string) ($status['groupName'] ?? $report['delivery'] ?? ''));
        $name = (string) ($status['name'] ?? $group);

        $mapped = match ($group) {
            'DELIVERED' => SmsMessage::STATUS_DELIVERED,
            'UNDELIVERABLE', 'EXPIRED', 'REJECTED', 'FAILED' => SmsMessage::STATUS_FAILED,
            default => null,
        };
        if ($mapped === null) {
            return false;
        }

        $changes = ['status' => $mapped, 'status_detail' => $name, 'updated_at' => now()];
        if ($mapped === SmsMessage::STATUS_DELIVERED) {
            $changes['delivered_at'] = isset($report['doneAt']) ? Carbon::parse((string) $report['doneAt'], 'Africa/Dar_es_Salaam') : now();
        }

        return SmsMessage::query()->withoutGlobalScopes()
            ->where('provider_message_id', $id)
            ->update($changes) > 0;
    }

    /**
     * A callback body may hold one report or a "results" list.
     *
     * @param  array<string, mixed>  $payload
     */
    public function applyPayload(array $payload): int
    {
        $reports = isset($payload['results']) && is_array($payload['results']) ? $payload['results'] : [$payload];
        $applied = 0;
        foreach ($reports as $report) {
            if (is_array($report) && $this->apply($report)) {
                $applied++;
            }
        }

        return $applied;
    }
}
