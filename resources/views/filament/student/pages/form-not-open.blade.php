<x-filament-panels::page>
    <x-filament::section>
        <div class="flex flex-col items-center gap-6 py-12 text-center" role="status">
            <div class="rounded-full bg-primary-50 p-5 text-primary-600 dark:bg-primary-950 dark:text-primary-400">
                <x-filament::icon icon="heroicon-o-calendar-days" class="h-12 w-12" />
            </div>

            <div class="space-y-3">
                <p class="text-sm font-medium text-primary-600 dark:text-primary-400">{{ $formName }}</p>
                <h2 class="text-2xl font-bold text-gray-950 dark:text-white">{{ $notice['title'] }}</h2>
                <p class="whitespace-pre-wrap break-words leading-8 text-gray-600 dark:text-gray-400">{{ $notice['message'] }}</p>
            </div>

            @if ($status['start_date'] ?? null)
                <p class="rounded-lg bg-gray-50 px-5 py-3 text-sm text-gray-700 dark:bg-gray-800 dark:text-gray-300">
                    {{ __('closing_dates.start_date') }}: {{ $status['start_date'] }}
                </p>
            @endif

            <x-filament::button tag="a" :href="\Filament\Facades\Filament::getUrl()" icon="heroicon-o-home">
                {{ $notice['button_label'] }}
            </x-filament::button>
        </div>
    </x-filament::section>
</x-filament-panels::page>
