@php
    use Filament\Support\Icons\Heroicon;
@endphp

<x-filament::section class="fi-dashboard-hero fi-dashboard-hero-employee">
    <div class="flex flex-col gap-4 sm:flex-row sm:items-center">
        <span class="flex h-12 w-12 shrink-0 items-center justify-center rounded-2xl bg-c2me-secondary/10 text-c2me-primary">
            <x-filament::icon :icon="Heroicon::OutlinedHomeModern" class="h-6 w-6" />
        </span>

        <div class="min-w-0 space-y-1.5">
            <p class="text-xs font-semibold uppercase tracking-[0.18em] text-c2me-primary">
                Espace salarié
            </p>

            <h2 class="text-lg font-semibold text-c2me-text sm:text-xl">
                Votre espace personnel, en un coup d’œil
            </h2>

            <p class="max-w-3xl text-sm leading-6 text-c2me-text-muted">
                Retrouvez ici le résumé de votre dossier personnel. Les fonctionnalités non encore
                disponibles sont signalées explicitement.
            </p>
        </div>
    </div>
</x-filament::section>
