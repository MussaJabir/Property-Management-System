<?php

declare(strict_types=1);

namespace App\Livewire\Kupanga;

use App\Services\Kupanga\OwnerSignup;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\Features\SupportRedirects\Redirector;

/**
 * "List your house" on Kupanga Tanzania. Two short steps:
 *   1. name, phone and "I own the house" → an SMS code is sent;
 *   2. the code and a password → the owner's free workspace is created and
 *      they land signed in on their dashboard to add houses.
 */
class ListYourHouse extends Component
{
    /** 'details' or 'code'. */
    public string $step = 'details';

    public string $name = '';

    public string $phone = '';

    public bool $owns = false;

    /** Honeypot: hidden from people, bots fill it in. */
    public string $website = '';

    public string $code = '';

    public string $password = '';

    public string $password_confirmation = '';

    /** The verified-to-be number, in E.164, once a code was sent. */
    public string $e164 = '';

    public function sendCode(OwnerSignup $signup): void
    {
        $this->validate([
            'name' => ['required', 'string', 'min:3', 'max:80'],
            'phone' => ['required', 'string', 'max:20'],
            'owns' => ['accepted'],
        ], [
            'owns.accepted' => __('kupanga.error_owns'),
        ], [
            'name' => __('kupanga.name'),
            'phone' => __('kupanga.phone'),
        ]);

        if ($this->website !== '') {
            // A bot filled the hidden field: look like it worked, send nothing.
            $this->step = 'code';

            return;
        }

        $phone = OwnerSignup::normalisePhone($this->phone);

        if ($phone === null) {
            $this->addError('phone', __('kupanga.error_phone'));

            return;
        }

        if (OwnerSignup::phoneTaken($phone)) {
            $this->addError('phone', __('kupanga.error_phone_taken'));

            return;
        }

        if (! $signup->sendCode($phone, (string) request()->ip())) {
            $this->addError('phone', __('kupanga.error_too_many', [
                'minutes' => max(1, (int) ceil($signup->retryAfter($phone, (string) request()->ip()) / 60)),
            ]));

            return;
        }

        $this->e164 = $phone;
        $this->step = 'code';
    }

    public function resend(OwnerSignup $signup): void
    {
        if ($this->e164 === '') {
            $this->step = 'details';

            return;
        }

        if (! $signup->sendCode($this->e164, (string) request()->ip())) {
            $this->addError('code', __('kupanga.error_too_many', [
                'minutes' => max(1, (int) ceil($signup->retryAfter($this->e164, (string) request()->ip()) / 60)),
            ]));

            return;
        }

        session()->flash('kupanga.resent', true);
    }

    public function back(): void
    {
        $this->reset(['code', 'password', 'password_confirmation']);
        $this->step = 'details';
    }

    public function create(OwnerSignup $signup): RedirectResponse|Redirector|null
    {
        $this->validate([
            'code' => ['required', 'string', 'max:10'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ], [], [
            'code' => __('kupanga.code'),
            'password' => __('kupanga.password'),
        ]);

        if ($this->e164 === '' || ! $signup->checkCode($this->e164, $this->code)) {
            $this->addError('code', __('kupanga.error_code'));

            return null;
        }

        if (OwnerSignup::phoneTaken($this->e164)) {
            $this->addError('code', __('kupanga.error_phone_taken'));

            return null;
        }

        $user = $signup->createOwner($this->name, $this->e164, $this->password);

        Auth::guard('web')->login($user, remember: true);
        session()->regenerate();

        return redirect()->route('filament.operator.pages.dashboard');
    }

    #[Layout('components.layouts.marketplace')]
    public function render(): View
    {
        return view('livewire.kupanga.list-your-house')->layoutData([
            'title' => __('kupanga.title'),
            'description' => __('kupanga.intro'),
        ]);
    }
}
