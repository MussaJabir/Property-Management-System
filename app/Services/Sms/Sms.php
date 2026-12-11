<?php

declare(strict_types=1);

namespace App\Services\Sms;

use App\Models\Client;
use App\Models\SmsMessage;
use App\Models\SmsSenderName;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * The one way PMS sends SMS.
 *
 * - platform(): BJP's own messages (staff activation links), from BJP's
 *   sender name, not charged to any client.
 * - forClient(): messages a client sends to its renters or staff, from the
 *   client's own approved sender name. Nothing goes out until that name is
 *   approved.
 *
 * Every attempt NextSMS answers is written to sms_messages. Never throws.
 */
class Sms
{
    public function __construct(
        private readonly NextSmsClient $api,
        private readonly SmsAllowance $allowance,
    ) {}

    public function platform(string $to, string $text, string $purpose): bool
    {
        $message = $this->deliver(null, (string) config('services.nextsms.platform_sender'), $to, $text, $purpose);

        return $message !== null && $message->status !== SmsMessage::STATUS_REJECTED;
    }

    public function forClient(Client $client, string $to, string $text, string $purpose): bool
    {
        $sender = $this->senderFor($client);
        if ($sender === null || ! $this->allowance->canSend($client, SmsAllowance::partsFor($text))) {
            return false;
        }

        $usedBefore = $this->allowance->usedThisMonth($client);
        $message = $this->deliver((string) $client->getKey(), $sender, $to, $text, $purpose);
        if ($message === null || $message->status === SmsMessage::STATUS_REJECTED) {
            return false;
        }

        if (! $message->is_test) {
            $this->allowance->recordSent($client, $message->parts, $usedBefore);
        }

        return true;
    }

    /** The client's approved sender name, or null while it has none. */
    public function senderFor(Client $client): ?string
    {
        return SmsSenderName::currentFor((string) $client->getKey());
    }

    private function deliver(?string $tenantId, string $sender, string $to, string $text, string $purpose): ?SmsMessage
    {
        $recipient = NextSmsClient::msisdn($to);
        if (! $this->api->configured() || $recipient === '' || trim($text) === '') {
            return null;
        }

        try {
            $result = $this->api->send($sender, $recipient, $text, $tenantId !== null ? Str::limit($tenantId, 50, '') : 'bjp-platform');
        } catch (Throwable $e) {
            Log::warning('NextSMS send failed', ['purpose' => $purpose, 'error' => $e->getMessage()]);
            $result = null;
        }

        if ($result === null) {
            return null;
        }

        $message = new SmsMessage([
            'tenant_id' => $tenantId,
            'purpose' => $purpose,
            'sender' => $sender,
            'recipient' => $result['to'],
            'body' => $text,
            'parts' => $result['parts'],
            'price' => $result['price'],
            'provider_message_id' => $result['message_id'],
            'status' => match (true) {
                ! $result['accepted'] => SmsMessage::STATUS_REJECTED,
                $this->api->testMode() => SmsMessage::STATUS_TEST,
                default => SmsMessage::STATUS_PENDING,
            },
            'status_detail' => $result['status'],
            'is_test' => $this->api->testMode(),
        ]);
        // saveQuietly: the tenant id is set here on purpose (null for BJP's own
        // messages), so the tenancy trait must not fill in the current client.
        $message->saveQuietly();

        return $message;
    }
}
