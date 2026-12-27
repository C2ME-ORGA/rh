@php
    use Filament\Support\Icons\Heroicon;
@endphp

<x-filament-widgets::widget>
    <x-filament::section
        heading="Synthèse des effectifs"
        description="Effectifs enregistrés dans votre périmètre autorisé."
        :icon="Heroicon::OutlinedUsers"
        icon-color="primary"
        heading-tag="h3"
        class="fi-dashboard-headcount"
    >
        @if ($state === 'forbidden')
            <p class="text-sm text-c2me-text-muted">Accès refusé : la consultation des salariés n’est pas autorisée.</p>
        @elseif ($state === 'error')
            <x-filament::callout
                color="danger"
                role="alert"
                :icon="Heroicon::OutlinedExclamationTriangle"
                icon-color="danger"
                description="Impossible de charger la synthèse des effectifs pour le moment."
            />
        @elseif ($state === 'empty' || $summary === null)
            <p class="rounded-xl border border-dashed border-c2me-border bg-c2me-background/60 px-4 py-4 text-sm text-c2me-text-muted">
                Aucun salarié enregistré dans le périmètre autorisé.
            </p>
        @else
            <dl class="grid grid-cols-1 gap-3 sm:grid-cols-3 xl:grid-cols-1 2xl:grid-cols-3">
                <div class="rounded-xl border border-c2me-border bg-c2me-background/60 px-4 py-3">
                    <dt class="text-xs font-medium uppercase tracking-wide text-c2me-text-muted">Effectif total</dt>
                    <dd class="mt-1 text-2xl font-semibold text-c2me-text">{{ $summary->totalCount }}</dd>
                </div>
                <div class="rounded-xl border border-c2me-border bg-c2me-background/60 px-4 py-3">
                    <dt class="text-xs font-medium uppercase tracking-wide text-c2me-text-muted">Actifs</dt>
                    <dd class="mt-1 text-2xl font-semibold text-c2me-success">{{ $summary->activeCount }}</dd>
                </div>
                <div class="rounded-xl border border-c2me-border bg-c2me-background/60 px-4 py-3">
                    <dt class="text-xs font-medium uppercase tracking-wide text-c2me-text-muted">Inactifs</dt>
                    <dd class="mt-1 text-2xl font-semibold text-c2me-text">{{ $summary->inactiveCount }}</dd>
                </div>
            </dl>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
