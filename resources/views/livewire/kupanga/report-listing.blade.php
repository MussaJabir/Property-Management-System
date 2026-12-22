{{-- "Report this house": a small folded form at the foot of a room page. --}}
<div x-data="{ open: false }" class="flex flex-col gap-3 border-t border-slate-200 pt-6">
    @if ($sent)
        <p class="rounded-xl bg-emerald-50 px-4 py-3 text-[15px] font-semibold text-emerald-800" role="status">{{ __('kupanga.report_thanks') }}</p>
    @else
        <button type="button" @click="open = ! open" :aria-expanded="open"
                class="inline-flex min-h-[44px] items-center gap-2 self-start text-sm font-semibold text-slate-600 underline hover:text-slate-900">
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 22V4a1 1 0 0 1 1-1h12l-2 4 2 4H5"/></svg>
            {{ __('kupanga.report_link') }}
        </button>

        <form x-show="open" x-cloak wire:submit="send" class="flex max-w-[520px] flex-col gap-4 rounded-2xl border border-slate-200 p-5">
            <fieldset class="flex flex-col gap-2">
                <legend class="mb-1 text-[15px] font-bold">{{ __('kupanga.report_question') }}</legend>
                @foreach (\App\Models\ListingReport::REASONS as $option)
                    <label class="flex min-h-[44px] cursor-pointer items-center gap-3 rounded-xl border border-slate-200 px-3.5 has-[:checked]:border-teal-700 has-[:checked]:bg-teal-50">
                        <input type="radio" wire:model.live="reason" value="{{ $option }}" class="h-4 w-4 accent-teal-700">
                        <span class="text-[15px]">{{ __('kupanga.report_reason_'.$option) }}</span>
                    </label>
                @endforeach
                @error('reason') <p class="text-sm font-semibold text-red-700">{{ $message }}</p> @enderror
            </fieldset>

            <label class="flex flex-col gap-1.5">
                <span class="text-sm font-semibold">{{ __('kupanga.report_note') }}</span>
                <textarea wire:model="note" rows="3" maxlength="500" class="rounded-xl border border-slate-300 px-3.5 py-2.5 text-[15px]"></textarea>
                @error('note') <span class="text-sm font-semibold text-red-700">{{ $message }}</span> @enderror
            </label>

            <label class="flex flex-col gap-1.5">
                <span class="text-sm font-semibold">{{ __('kupanga.report_phone') }}</span>
                <input type="tel" wire:model="phone" inputmode="tel" autocomplete="tel" placeholder="0712 345 678" class="min-h-[44px] rounded-xl border border-slate-300 px-3.5 text-[15px]">
            </label>

            <button type="submit" wire:loading.attr="disabled"
                    class="inline-flex min-h-[48px] items-center justify-center rounded-xl bg-slate-900 px-5 text-[15px] font-bold text-white hover:bg-slate-700 disabled:opacity-60">
                {{ __('kupanga.report_send') }}
            </button>
        </form>
    @endif
</div>
