<?php

declare(strict_types=1);

namespace App\Livewire\Kupanga;

use App\Models\ListingReport;
use App\Models\Unit;
use App\Services\Kupanga\OwnerSignup;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * "Report this house" on a Kupanga room page: fake, a broker (dalali),
 * already rented, or something else. Goes to BJP staff in the console.
 * Runs inside the landlord's workspace, so the report is tied to it.
 */
class ReportListing extends Component
{
    /** Reports one visitor may send in an hour. */
    public const PER_HOUR = 5;

    #[Locked]
    public string $unitId = '';

    public string $reason = '';

    public string $note = '';

    public string $phone = '';

    public bool $sent = false;

    public function mount(Unit $unit): void
    {
        $this->unitId = (string) $unit->getKey();
    }

    public function send(): void
    {
        $this->validate([
            'reason' => ['required', Rule::in(ListingReport::REASONS)],
            'note' => ['nullable', 'string', 'max:500', Rule::requiredIf($this->reason === ListingReport::REASON_OTHER)],
            'phone' => ['nullable', 'string', 'max:20'],
        ], [
            'reason.required' => __('kupanga.report_pick_reason'),
            'note.required' => __('kupanga.report_say_more'),
        ]);

        $key = 'kupanga-report:'.request()->ip();
        if (RateLimiter::tooManyAttempts($key, self::PER_HOUR)) {
            $this->addError('reason', __('kupanga.report_too_many'));

            return;
        }
        RateLimiter::hit($key, 3600);

        $unit = Unit::query()->findOrFail($this->unitId);

        ListingReport::create([
            'unit_id' => $unit->getKey(),
            'reason' => $this->reason,
            'note' => trim($this->note) ?: null,
            'reporter_phone' => $this->phone !== '' ? OwnerSignup::normalisePhone($this->phone) : null,
            'ip' => request()->ip(),
            'status' => ListingReport::STATUS_NEW,
        ]);

        $this->reset('reason', 'note', 'phone');
        $this->sent = true;
    }

    public function render(): View
    {
        return view('livewire.kupanga.report-listing');
    }
}
