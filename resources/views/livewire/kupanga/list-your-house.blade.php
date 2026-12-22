<div class="bg-slate-50">
    <div class="mx-auto flex max-w-lg flex-col gap-6 px-4 py-8 sm:py-12">
        <div class="flex flex-col gap-2">
            <h1 class="text-[27px] font-extrabold leading-tight sm:text-3xl">{{ __('kupanga.title') }}</h1>
            <p class="text-sm text-slate-600 sm:text-base">{{ __('kupanga.intro') }}</p>
        </div>

        <ol class="flex gap-2 text-xs font-semibold text-slate-500" aria-label="{{ __('kupanga.steps') }}">
            <li @class(['rounded-full px-3 py-1', 'bg-teal-700 text-white' => $step === 'details', 'bg-slate-200' => $step !== 'details'])>1. {{ __('kupanga.step_details') }}</li>
            <li @class(['rounded-full px-3 py-1', 'bg-teal-700 text-white' => $step === 'code', 'bg-slate-200' => $step !== 'code'])>2. {{ __('kupanga.step_code') }}</li>
        </ol>

        <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm sm:p-6">
            @if ($step === 'details')
                <form wire:submit="sendCode" class="flex flex-col gap-4">
                    <label class="flex flex-col gap-1">
                        <span class="text-sm font-semibold text-slate-800">{{ __('kupanga.name') }}</span>
                        <input type="text" wire:model="name" autocomplete="name" maxlength="80" required
                               class="rounded-xl border-slate-300 text-[15px] focus:border-teal-600 focus:ring-teal-600">
                        @error('name') <span class="text-sm text-red-700">{{ $message }}</span> @enderror
                    </label>

                    <label class="flex flex-col gap-1">
                        <span class="text-sm font-semibold text-slate-800">{{ __('kupanga.phone') }}</span>
                        <input type="tel" wire:model="phone" autocomplete="tel" inputmode="tel" maxlength="20" placeholder="0712 345 678" required
                               class="rounded-xl border-slate-300 text-[15px] focus:border-teal-600 focus:ring-teal-600">
                        <span class="text-xs text-slate-500">{{ __('kupanga.phone_help') }}</span>
                        @error('phone') <span class="text-sm text-red-700">{{ $message }}</span> @enderror
                    </label>

                    {{-- Honeypot: hidden from people; bots that fill it get nothing. --}}
                    <div class="absolute -left-[9999px] h-px w-px overflow-hidden" aria-hidden="true">
                        <label>Website <input type="text" wire:model="website" tabindex="-1" autocomplete="off"></label>
                    </div>

                    <label class="flex items-start gap-3">
                        <input type="checkbox" wire:model="owns" class="mt-1 h-5 w-5 rounded border-slate-300 text-teal-700 focus:ring-teal-600">
                        <span class="text-sm text-slate-700">{{ __('kupanga.owns') }}</span>
                    </label>
                    @error('owns') <span class="-mt-2 text-sm text-red-700">{{ $message }}</span> @enderror

                    <button type="submit" wire:loading.attr="disabled"
                            class="inline-flex min-h-[48px] items-center justify-center rounded-xl bg-teal-700 px-4 text-[15px] font-semibold text-white hover:bg-teal-800 disabled:opacity-60">
                        <span wire:loading.remove wire:target="sendCode">{{ __('kupanga.send_code') }}</span>
                        <span wire:loading wire:target="sendCode">{{ __('kupanga.sending') }}</span>
                    </button>
                </form>
            @else
                <form wire:submit="create" class="flex flex-col gap-4">
                    <p class="text-sm text-slate-700">{{ __('kupanga.code_sent', ['phone' => $e164 ?: $phone]) }}</p>

                    <label class="flex flex-col gap-1">
                        <span class="text-sm font-semibold text-slate-800">{{ __('kupanga.code') }}</span>
                        <input type="text" wire:model="code" inputmode="numeric" autocomplete="one-time-code" maxlength="10" required
                               class="rounded-xl border-slate-300 text-[15px] tracking-[0.3em] focus:border-teal-600 focus:ring-teal-600">
                        @error('code') <span class="text-sm text-red-700">{{ $message }}</span> @enderror
                        @if (session('kupanga.resent'))
                            <span class="text-sm text-teal-800">{{ __('kupanga.resent') }}</span>
                        @endif
                    </label>

                    <label class="flex flex-col gap-1">
                        <span class="text-sm font-semibold text-slate-800">{{ __('kupanga.password') }}</span>
                        <input type="password" wire:model="password" autocomplete="new-password" minlength="8" required
                               class="rounded-xl border-slate-300 text-[15px] focus:border-teal-600 focus:ring-teal-600">
                        <span class="text-xs text-slate-500">{{ __('kupanga.password_help') }}</span>
                        @error('password') <span class="text-sm text-red-700">{{ $message }}</span> @enderror
                    </label>

                    <label class="flex flex-col gap-1">
                        <span class="text-sm font-semibold text-slate-800">{{ __('kupanga.password_confirm') }}</span>
                        <input type="password" wire:model="password_confirmation" autocomplete="new-password" minlength="8" required
                               class="rounded-xl border-slate-300 text-[15px] focus:border-teal-600 focus:ring-teal-600">
                    </label>

                    <button type="submit" wire:loading.attr="disabled"
                            class="inline-flex min-h-[48px] items-center justify-center rounded-xl bg-teal-700 px-4 text-[15px] font-semibold text-white hover:bg-teal-800 disabled:opacity-60">
                        <span wire:loading.remove wire:target="create">{{ __('kupanga.create') }}</span>
                        <span wire:loading wire:target="create">{{ __('kupanga.creating') }}</span>
                    </button>

                    <div class="flex flex-wrap justify-between gap-2 text-sm font-semibold">
                        <button type="button" wire:click="back" class="min-h-[44px] text-slate-600 hover:text-slate-900">{{ __('kupanga.change_number') }}</button>
                        <button type="button" wire:click="resend" class="min-h-[44px] text-teal-800 hover:text-teal-950">{{ __('kupanga.resend') }}</button>
                    </div>
                </form>
            @endif
        </div>

        <ul class="flex flex-col gap-1.5 text-sm text-slate-600">
            <li>{{ __('kupanga.point_free') }}</li>
            <li>{{ __('kupanga.point_review') }}</li>
            <li>{{ __('kupanga.point_owners') }}</li>
        </ul>

        <p class="text-sm text-slate-600">
            {{ __('kupanga.have_account') }}
            <a href="{{ \App\Support\Kupanga::mainUrl('manage/login') }}" class="font-semibold text-teal-800 hover:text-teal-950">{{ __('kupanga.sign_in') }}</a>
        </p>
    </div>
</div>
