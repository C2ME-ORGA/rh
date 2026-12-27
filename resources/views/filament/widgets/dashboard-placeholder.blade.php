@php
    use Filament\Support\Icons\Heroicon;
@endphp

<x-filament-widgets::widget>
    <x-filament::section
        :heading="$heading"
        :description="$description"
        :icon="$icon"
        icon-color="primary"
        heading-tag="h3"
        class="fi-dashboard-placeholder"
    >
        <x-slot name="afterHeader">
            <x-filament::badge color="gray" size="sm">
                À venir
            </x-filament::badge>
        </x-slot>

        <div class="flex min-h-24 items-center gap-3 rounded-xl border border-dashed border-c2me-border bg-c2me-background/60 px-4 py-4">
            <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-c2me-primary/10 text-c2me-primary">
                <x-filament::icon :icon="Heroicon::OutlinedSparkles" class="h-4 w-4" />
            </span>

            <div class="min-w-0">
                <p class="text-sm font-medium text-c2me-text">Emplacement réservé</p>
                <p class="mt-0.5 text-xs leading-5 text-c2me-text-muted">
                    Cette zone est prête à accueillir un futur widget métier.
                </p>
            </div>
        </div>
    </x-filament::section>
</x-filament-widgets::widget>
