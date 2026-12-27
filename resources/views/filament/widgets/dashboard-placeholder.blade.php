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
                Fonctionnalité non disponible
            </x-filament::badge>
        </x-slot>

        <div class="rounded-xl border border-dashed border-c2me-border bg-c2me-background/60 px-4 py-4">
            <div class="flex items-start gap-3">
                <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-c2me-primary/10 text-c2me-primary">
                    <x-filament::icon :icon="Heroicon::OutlinedClock" class="h-4 w-4" />
                </span>

                <div class="min-w-0">
                    <p class="text-sm font-medium text-c2me-text">
                        {{ count($features) > 1
                            ? 'Les fonctionnalités suivantes ne sont pas encore disponibles.'
                            : 'Cette fonctionnalité n’est pas encore disponible.' }}
                    </p>

                    @if ($features !== [])
                        <ul role="list" class="mt-3 flex flex-wrap gap-2">
                            @foreach ($features as $feature)
                                <li class="rounded-lg border border-c2me-border bg-c2me-surface px-2.5 py-1 text-xs text-c2me-text-muted">
                                    {{ $feature }}
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            </div>
        </div>
    </x-filament::section>
</x-filament-widgets::widget>
