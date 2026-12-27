@php
    use Filament\Support\Icons\Heroicon;
@endphp

<x-filament-widgets::widget>
    <x-filament::section
        heading="Répartition par établissement"
        description="Effectifs visibles regroupés selon l’établissement enregistré."
        :icon="Heroicon::OutlinedBuildingOffice2"
        icon-color="primary"
        heading-tag="h3"
        class="fi-dashboard-establishment-distribution"
    >
        @if ($state === 'forbidden')
            <p class="text-sm text-c2me-text-muted">Accès refusé : la consultation des salariés n’est pas autorisée.</p>
        @elseif ($state === 'error')
            <div role="alert" class="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800 dark:border-red-900/60 dark:bg-red-950/40 dark:text-red-200">
                Impossible de charger la répartition par établissement pour le moment.
            </div>
        @elseif ($state === 'empty' || $distribution === [])
            <p class="rounded-xl border border-dashed border-c2me-border bg-c2me-background/60 px-4 py-4 text-sm text-c2me-text-muted">
                Aucun salarié enregistré dans le périmètre autorisé.
            </p>
        @else
            <ul role="list" class="divide-y divide-c2me-border">
                @foreach ($distribution as $entry)
                    <li class="flex items-center justify-between gap-3 py-2.5">
                        <span class="min-w-0 truncate text-sm text-c2me-text">
                            {{ $entry->establishmentName ?? 'Non renseigné' }}
                        </span>
                        <x-filament::badge color="gray" size="sm">
                            {{ $entry->employeeCount }}
                        </x-filament::badge>
                    </li>
                @endforeach
            </ul>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
