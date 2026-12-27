@php
    use Filament\Support\Icons\Heroicon;
@endphp

<x-filament-widgets::widget>
    <x-filament::section
        heading="Mon dossier salarié"
        description="Aperçu des informations administratives de votre dossier."
        :icon="Heroicon::OutlinedIdentification"
        icon-color="primary"
        heading-tag="h3"
        class="fi-dashboard-self-summary"
    >
        <x-slot name="afterHeader">
            @if ($state !== 'forbidden')
                <x-filament::button
                    tag="a"
                    :href="$profileUrl"
                    size="sm"
                    color="gray"
                    outlined
                >
                    Ouvrir mon dossier
                </x-filament::button>
            @endif
        </x-slot>

        @if ($state === 'forbidden')
            <p class="text-sm text-c2me-text-muted">Accès refusé : la consultation de votre dossier n’est pas autorisée.</p>
        @elseif ($state === 'error')
            <x-filament::callout
                color="danger"
                role="alert"
                :icon="Heroicon::OutlinedExclamationTriangle"
                icon-color="danger"
                description="Impossible de charger le résumé de votre dossier pour le moment."
            />
        @elseif ($state === 'empty')
            <p class="rounded-xl border border-dashed border-c2me-border bg-c2me-background/60 px-4 py-4 text-sm text-c2me-text-muted">
                Aucun dossier salarié n’est associé à votre compte.
            </p>
        @else
            <dl class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div>
                    <dt class="text-xs font-medium uppercase tracking-wide text-c2me-text-muted">Matricule</dt>
                    <dd class="mt-1 text-sm font-medium text-c2me-text">{{ $employeeNumber }}</dd>
                </div>
                <div>
                    <dt class="text-xs font-medium uppercase tracking-wide text-c2me-text-muted">Statut</dt>
                    <dd class="mt-1">
                        <x-filament::badge :color="$statusColor" size="sm">
                            {{ $statusLabel }}
                        </x-filament::badge>
                    </dd>
                </div>
                <div>
                    <dt class="text-xs font-medium uppercase tracking-wide text-c2me-text-muted">Établissement</dt>
                    <dd class="mt-1 text-sm text-c2me-text">{{ $establishmentLabel }}</dd>
                </div>
                <div>
                    <dt class="text-xs font-medium uppercase tracking-wide text-c2me-text-muted">Date d’entrée</dt>
                    <dd class="mt-1 text-sm text-c2me-text">{{ $entryDateLabel }}</dd>
                </div>
            </dl>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
