<x-filament-panels::page>
    <div class="space-y-6">
        {{ $this->form }}

        <x-filament::section :heading="__('Columns in this template')" collapsible>
            <table class="w-full text-sm">
                <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                    @foreach ($this->columnsHelp() as $key => [$what, $required])
                        <tr>
                            <td class="py-1.5 pr-4 font-mono text-xs">{{ $key }}</td>
                            <td class="py-1.5 pr-4">{{ $what }}</td>
                            <td class="py-1.5 text-xs {{ $required ? 'font-semibold text-danger-600' : 'text-gray-500' }}">{{ $required ? __('Required') : __('Optional') }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </x-filament::section>

        <div class="flex flex-wrap gap-3">
            <x-filament::button wire:click="checkFile" icon="heroicon-o-magnifying-glass">{{ __('Check file') }}</x-filament::button>
            @if ($checked && $problems === [] && $readyCount > 0)
                <x-filament::button wire:click="importFile" color="success" icon="heroicon-o-arrow-up-tray">
                    {{ __('Import :count rows', ['count' => $readyCount]) }}
                </x-filament::button>
            @endif
        </div>

        @if ($checked)
            @if ($problems !== [])
                <x-filament::section :heading="__('Fix these rows, then check again. Nothing has been saved.')" icon="heroicon-o-exclamation-triangle" icon-color="danger">
                    <ul class="space-y-1 text-sm">
                        @foreach ($problems as $line => $lineProblems)
                            <li><span class="font-semibold">{{ __('Row :line', ['line' => $line]) }}:</span> {{ implode('; ', $lineProblems) }}</li>
                        @endforeach
                    </ul>
                </x-filament::section>
            @elseif ($readyCount === 0)
                <p class="text-sm text-gray-500">{{ __('The file has no rows to import.') }}</p>
            @else
                <p class="text-sm text-success-600">{{ __('All :count rows are ready to import.', ['count' => $readyCount]) }}</p>
            @endif
        @endif
    </div>
</x-filament-panels::page>
