@php
    use Filament\Support\Icons\Heroicon;
@endphp

<x-filament-widgets::widget>
    <x-filament::section
        heading="Activité récente Audit"
        description="Les cinq derniers événements du journal Audit."
        :icon="Heroicon::OutlinedClock"
        icon-color="primary"
        heading-tag="h3"
        class="fi-dashboard-audit-activity"
    >
        <x-slot name="afterHeader">
            @if ($auditUrl !== null && $state !== 'forbidden')
                <x-filament::link :href="$auditUrl" size="sm">
                    Consulter le journal d’audit
                </x-filament::link>
            @endif
        </x-slot>

        @if ($state === 'forbidden')
            <p class="text-sm text-c2me-text-muted">Accès refusé : le journal Audit est réservé au profil technique.</p>
        @elseif ($state === 'error')
            <x-filament::callout
                color="danger"
                role="alert"
                :icon="Heroicon::OutlinedExclamationTriangle"
                icon-color="danger"
                description="Impossible de charger l’activité récente Audit pour le moment."
            />
        @elseif ($state === 'empty' || $events === [])
            <p class="rounded-xl border border-dashed border-c2me-border bg-c2me-background/60 px-4 py-4 text-sm text-c2me-text-muted">
                Aucun événement Audit enregistré.
            </p>
        @else
            <div
                class="-mx-4 overflow-x-auto overscroll-x-contain"
                role="region"
                aria-label="Activité récente Audit — tableau des cinq derniers événements"
                tabindex="0"
                data-scroll-region
            >
                <table class="w-full min-w-[36rem] text-left text-sm">
                    <thead class="border-b border-c2me-border text-xs uppercase tracking-wide text-c2me-text-muted">
                        <tr>
                            <th scope="col" class="px-4 py-2 font-medium">Date</th>
                            <th scope="col" class="px-4 py-2 font-medium">Action</th>
                            <th scope="col" class="px-4 py-2 font-medium">Acteur</th>
                            <th scope="col" class="px-4 py-2 font-medium">Résultat</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-c2me-border">
                        @foreach ($events as $event)
                            <tr>
                                <td class="whitespace-nowrap px-4 py-2.5 text-c2me-text-muted">{{ $event['occurredAt'] }}</td>
                                <td class="px-4 py-2.5 font-medium text-c2me-text">{{ $event['action'] }}</td>
                                <td class="px-4 py-2.5 text-c2me-text">{{ $event['actorTypeLabel'] }}</td>
                                <td class="px-4 py-2.5">
                                    <x-filament::badge :color="$event['outcomeColor']" size="sm">
                                        {{ $event['outcomeLabel'] }}
                                    </x-filament::badge>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
