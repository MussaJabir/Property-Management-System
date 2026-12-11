<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Client;

/**
 * Which SMS a workspace sends its renters (SMS page → SMS to renters). All
 * off until the client switches them on; every SMS uses the client's own
 * approved sender name and comes out of its SMS allowance.
 */
final class RentSms
{
    /** Rent due soon (same "days before" as the email reminder). */
    public const DUE = 'sms_rent_due';

    /** Rent became overdue. */
    public const OVERDUE = 'sms_rent_overdue';

    /** Payment received, with the receipt number. */
    public const PAYMENT = 'sms_payment_received';

    public static function enabled(?Client $client, string $kind): bool
    {
        return (bool) ($client?->settings[$kind] ?? false);
    }

    /** @return array<string, string> */
    public static function labels(): array
    {
        return [
            self::DUE => __('Rent due soon'),
            self::OVERDUE => __('Rent overdue'),
            self::PAYMENT => __('Payment received'),
        ];
    }

    public static function due(Client $client, string $amount, string $invoiceNumber, string $date): string
    {
        return __(':client: reminder, :amount for invoice :number is due on :date.', [
            'client' => $client->name, 'amount' => $amount, 'number' => $invoiceNumber, 'date' => $date,
        ]);
    }

    public static function overdue(Client $client, string $amount, string $invoiceNumber, string $date): string
    {
        return __(':client: :amount for invoice :number was due on :date and is now overdue. Please pay or contact us.', [
            'client' => $client->name, 'amount' => $amount, 'number' => $invoiceNumber, 'date' => $date,
        ]);
    }

    public static function payment(Client $client, string $amount, string $receiptNumber): string
    {
        return __(':client: we received :amount, thank you. Receipt :number.', [
            'client' => $client->name, 'amount' => $amount, 'number' => $receiptNumber,
        ]);
    }
}
