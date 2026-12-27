@php
    use Filament\Support\Icons\Heroicon;
@endphp

<x-filament-widgets::widget>
    <x-filament::section
        heading="Disponibilité Audit"
        description="Synthèse des contrôles de disponibilité du domaine Audit."
        :icon="Heroicon::OutlinedServerStack"
        icon-color="primary"
        heading-tag="h3"
        class="fi-dashboard-audit-availability"
    >
        @if ($state === 'forbidden')
            <p class="text-sm text-c2me-text-muted">Accès refusé : les contrôles techniques sont réservés au profil technique.</p>
        @elseif ($state === 'error')
            <div role="alert" class="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800 dark:border-red-900/60 dark:bg-red-950/40 dark:text-red-200">
                Impossible de charger les contrôles de disponibilité Audit pour le moment.
            </div>
        @elseif ($state === 'empty' || $checks === [])
            <p class="rounded-xl border border-dashed border-c2me-border bg-c2me-background/60 px-4 py-4 text-sm text-c2me-text-muted">
                Aucun contrôle de disponibilité Audit n’est disponible.
            </p>
        @else
            <div class="mb-4 flex items-center justify-between gap-3">
                <span class="text-sm font-medium text-c2me-text">État général</span>
                <x-filament::badge :color="$overallColor" size="sm">
                    {{ $overallLabel }}
                </x-filament::badge>
            </div>

            <ul role="list" class="divide-y divide-c2me-border">
                @foreach ($checks as $check)
                    <li class="flex items-center justify-between gap-3 py-2.5">
                        <span class="min-w-0 text-sm text-c2me-text">{{ $check['label'] }}</span>
                        <x-filament::badge :color="$check['color']" size="sm">
                            {{ $check['statusLabel'] }}
                        </x-filament::badge>
                    </li>
                @endforeach
            </ul>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
