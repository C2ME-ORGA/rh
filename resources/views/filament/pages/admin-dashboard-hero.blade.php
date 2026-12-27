@php
    use Filament\Support\Icons\Heroicon;
@endphp

<x-filament::section class="fi-dashboard-hero fi-dashboard-hero-admin">
    <div class="flex flex-col gap-4 sm:flex-row sm:items-center">
        <span class="flex h-12 w-12 shrink-0 items-center justify-center rounded-2xl bg-c2me-primary/10 text-c2me-accent">
            <x-filament::icon :icon="Heroicon::OutlinedPresentationChartBar" class="h-6 w-6" />
        </span>

        <div class="min-w-0 space-y-1.5">
            <p class="text-xs font-semibold uppercase tracking-[0.18em] text-c2me-accent">
                Administration
            </p>

            <h2 class="text-lg font-semibold text-c2me-text sm:text-xl">
                Bienvenue dans votre espace de gestion
            </h2>

            <p class="max-w-3xl text-sm leading-6 text-c2me-text-muted">
                Retrouvez ici la synthèse des effectifs autorisée et, selon votre profil, les informations
                techniques disponibles. Les fonctionnalités non encore livrées sont signalées explicitement.
            </p>
        </div>
    </div>
</x-filament::section>
