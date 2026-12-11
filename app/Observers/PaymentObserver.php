<?php

namespace App\Observers;

use App\Models\Client;
use App\Models\Payment;
use App\Models\Receipt;
use App\Notifications\PaymentReceivedNotification;
use App\Notifications\ReceiptIssuedNotification;
use App\Services\Payments\PaymentAllocator;
use App\Services\ReceiptNumberGenerator;
use App\Services\Sms\Sms;
use App\Support\RentSms;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Throwable;

use function Illuminate\Support\defer;

/**
 * Shares a new payment across invoices (PaymentAllocator), keeps those
 * invoices' amount_paid / status in sync, and issues a Receipt the first
 * time a payment reaches `completed`.
 *
 * Idempotent on every event:
 *   - status recompute is a pure function of completed payments → safe to
 *     run repeatedly
 *   - receipt creation is gated on "no existing receipt for this payment"
 */
class PaymentObserver
{
    public function created(Payment $payment): void
    {
        // Share it across the payer's invoices (or as planned); refreshes them.
        app(PaymentAllocator::class)->allocate($payment, $payment->allocationPlan);
        $this->maybeIssueReceipt($payment);
    }

    public function updated(Payment $payment): void
    {
        $this->syncInvoice($payment);
        $this->maybeIssueReceipt($payment);
    }

    public function deleted(Payment $payment): void
    {
        $this->syncInvoice($payment);
    }

    public function restored(Payment $payment): void
    {
        $this->syncInvoice($payment);
        $this->maybeIssueReceipt($payment);
    }

    protected function syncInvoice(Payment $payment): void
    {
        app(PaymentAllocator::class)->refreshInvoices($payment);
    }

    protected function maybeIssueReceipt(Payment $payment): void
    {
        if (! $payment->isCompleted()) {
            return;
        }

        // One receipt per payment — even if the payment row gets toggled
        // through statuses we never write a duplicate.
        if ($payment->receipt()->exists()) {
            return;
        }

        $receipt = new Receipt([
            'payment_id' => $payment->id,
            'receipt_number' => app(ReceiptNumberGenerator::class)->next($payment->tenant_id),
            'issued_at' => now(),
        ]);
        $receipt->tenant_id = $payment->tenant_id;
        $receipt->save();

        $this->maybeEmail($payment, $receipt);
        $this->maybeBellNotify($payment);
        $this->maybeText($payment, $receipt);
    }

    /** "We received …" SMS to the renter, when the workspace has it on. After the response, like the email. */
    protected function maybeText(Payment $payment, Receipt $receipt): void
    {
        $client = Client::find($payment->tenant_id);
        $renter = $payment->renter ?? $payment->invoice?->lease?->renter;
        $phone = $renter !== null ? (string) $renter->getRawOriginal('phone') : '';
        if ($client === null || $phone === '' || ! RentSms::enabled($client, RentSms::PAYMENT)) {
            return;
        }

        defer(function () use ($client, $phone, $payment, $receipt): void {
            app(Sms::class)->forClient($client, $phone, RentSms::payment($client, $payment->formatted_amount, (string) $receipt->receipt_number), 'payment_received');
        });
    }

    /**
     * Database notification for the renter's portal bell. Cheap and never
     * blocks — wrapped in try/catch.
     */
    protected function maybeBellNotify(Payment $payment): void
    {
        try {
            $renterUser = ($payment->renter ?? $payment->invoice?->lease?->renter)?->user;
            if ($renterUser) {
                $renterUser->notify(new PaymentReceivedNotification($payment));
            }
        } catch (Throwable $e) {
            Log::warning('Failed to record payment-received bell notification', [
                'payment_id' => $payment->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Best-effort send to the renter's email. Failure is logged but never
     * blocks payment recording — operators record cash payments offline and
     * we don't want a flaky SMTP server to break that flow.
     *
     * Deferred until after the response: the email renders the receipt PDF
     * (headless Chrome, 15s+ on a small server), and the operator should see
     * "Payment recorded" straight away rather than wait for it.
     */
    protected function maybeEmail(Payment $payment, Receipt $receipt): void
    {
        $email = ($payment->renter ?? $payment->invoice?->lease?->renter)?->email;
        if (! $email) {
            return;
        }

        defer(function () use ($email, $receipt): void {
            try {
                Notification::route('mail', $email)
                    ->notify(new ReceiptIssuedNotification($receipt));
            } catch (Throwable $e) {
                Log::warning('Failed to send receipt email', [
                    'receipt_id' => $receipt->id,
                    'renter_email' => $email,
                    'error' => $e->getMessage(),
                ]);
            }
        });
    }
}
