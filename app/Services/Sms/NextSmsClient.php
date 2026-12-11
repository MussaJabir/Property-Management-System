<?php

declare(strict_types=1);

namespace App\Services\Sms;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * Thin client for the NextSMS v2 API (https://messaging-service.co.tz):
 * send, balance and delivery reports. Numbers go out as 255XXXXXXXXX.
 * messageId values are 64-bit, so JSON is decoded with big integers as text.
 */
class NextSmsClient
{
    public function configured(): bool
    {
        $token = config('services.nextsms.token');

        return is_string($token) && $token !== '';
    }

    public function testMode(): bool
    {
        return (bool) config('services.nextsms.test_mode');
    }

    /**
     * Send one text to one number. Returns the per-number result, or null when
     * the request itself failed (network, 401, 422, 5xx).
     *
     * @return array{to: string, message_id: ?string, parts: int, price: ?string, accepted: bool, status: string}|null
     */
    public function send(string $from, string $to, string $text, ?string $reference = null): ?array
    {
        $path = $this->testMode() ? '/api/sms/v2/test/text/single' : '/api/sms/v2/text/single';
        $body = array_filter([
            'from' => $from,
            'to' => self::msisdn($to),
            'text' => $text,
            'reference' => $reference,
        ], fn ($v) => $v !== null);

        $response = $this->http()->post($path, $body);
        if (! $response->successful()) {
            return null;
        }

        $data = json_decode($response->body(), true, 512, JSON_BIGINT_AS_STRING);
        $first = is_array($data) ? ($data['messages'][0] ?? null) : null;
        if (! is_array($first)) {
            return null;
        }

        $group = (string) ($first['status']['groupName'] ?? '');

        return [
            'to' => (string) ($first['to'] ?? self::msisdn($to)),
            'message_id' => isset($first['messageId']) ? (string) $first['messageId'] : null,
            'parts' => (int) ($first['smsCount'] ?? 1),
            'price' => isset($first['price']) ? (string) $first['price'] : null,
            'accepted' => $group !== 'REJECTED',
            'status' => (string) ($first['status']['name'] ?? $group),
        ];
    }

    /** @return array<string, mixed>|null e.g. ['sms_balance' => 66058, 'display' => '66,058 TZS', ...] */
    public function balance(): ?array
    {
        $response = $this->http()->get('/api/v2/balance');
        if (! $response->successful()) {
            return null;
        }

        $data = json_decode($response->body(), true, 512, JSON_BIGINT_AS_STRING);

        return is_array($data) ? $data : null;
    }

    /**
     * The delivery report of one message we sent, looked up by its ID. This
     * never takes reports away from the account's shared report inbox, so
     * other apps using the same NextSMS account are not affected.
     *
     * @return array<string, mixed>|null null while there is no result yet
     */
    public function report(string $messageId): ?array
    {
        $response = $this->http()->get('/api/v2/reports', ['messageId' => $messageId]);
        if (! $response->successful()) {
            return null;
        }

        $data = json_decode($response->body(), true, 512, JSON_BIGINT_AS_STRING);
        $first = is_array($data) ? ($data['results'][0] ?? null) : null;

        return is_array($first) ? $first : null;
    }

    /** "+255 712 345 678" or "0712345678" → "255712345678". */
    public static function msisdn(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        if (str_starts_with($digits, '0') && strlen($digits) === 10) {
            return '255'.substr($digits, 1);
        }

        return $digits;
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl((string) config('services.nextsms.base_url'))
            ->withToken((string) config('services.nextsms.token'))
            ->acceptJson()
            ->asJson()
            ->timeout(20)
            ->retry(2, 500, throw: false);
    }
}
