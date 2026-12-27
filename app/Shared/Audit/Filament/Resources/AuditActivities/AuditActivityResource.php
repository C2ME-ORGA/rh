<?php

namespace App\Shared\Audit\Filament\Resources\AuditActivities;

use App\Models\User;
use App\Shared\Audit\Enums\AuditActorType;
use App\Shared\Audit\Enums\AuditFailureReason;
use App\Shared\Audit\Enums\AuditOutcome;
use App\Shared\Audit\Filament\Resources\AuditActivities\Pages\ListAuditActivities;
use App\Shared\Audit\Filament\Resources\AuditActivities\Pages\ViewAuditActivity;
use App\Shared\Audit\Models\AuditActivity;
use App\Shared\Audit\Services\SpatieAuditLogger;
use App\Shared\Audit\Support\AuditMetadata;
use Carbon\Carbon;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use UnitEnum;

/**
 * Consultation strictement en lecture seule du journal Audit.
 *
 * @extends resource<AuditActivity>
 */
class AuditActivityResource extends Resource
{
    protected static ?string $model = AuditActivity::class;

    protected static ?string $recordTitleAttribute = 'description';

    protected static ?string $modelLabel = 'Événement Audit';

    protected static ?string $pluralModelLabel = "Journal d'audit";

    protected static bool $hasTitleCaseModelLabel = false;

    protected static ?string $slug = 'audit-events';

    protected static ?string $navigationLabel = "Journal d'audit";

    protected static string|UnitEnum|null $navigationGroup = 'Audit';

    protected static ?int $navigationSort = 10;

    protected static bool $isGloballySearchable = false;

    /**
     * @return Builder<AuditActivity>
     */
    public static function getEloquentQuery(): Builder
    {
        return AuditActivity::query()
            ->with('causerUser')
            ->where('log_name', SpatieAuditLogger::LOG_NAME);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Identité technique')
                    ->columns(2)
                    ->schema([
                        TextEntry::make('id')
                            ->label('Identifiant'),
                        TextEntry::make('event_uuid')
                            ->label('Event UUID')
                            ->copyable(),
                        TextEntry::make('correlation_id')
                            ->label('Correlation ID')
                            ->copyable(),
                        TextEntry::make('created_at')
                            ->label('Date et heure')
                            ->dateTime('d/m/Y H:i:s'),
                    ]),
                Section::make('Événement')
                    ->columns(2)
                    ->schema([
                        TextEntry::make('description')
                            ->label('Action'),
                        TextEntry::make('outcome')
                            ->label('Résultat')
                            ->badge()
                            ->state(fn (AuditActivity $record): ?string => self::stringProperty($record, 'outcome'))
                            ->formatStateUsing(fn (mixed $state): string => self::outcomeLabel($state))
                            ->color(fn (mixed $state): string => self::outcomeColor($state)),
                        TextEntry::make('failure_reason')
                            ->label('Motif d’échec')
                            ->state(fn (AuditActivity $record): ?string => self::stringProperty($record, 'failure_reason'))
                            ->formatStateUsing(fn (mixed $state): string => self::failureReasonLabel($state))
                            ->placeholder('Aucun'),
                        TextEntry::make('ip_address')
                            ->label('Adresse IP')
                            ->state(fn (AuditActivity $record): ?string => self::stringProperty($record, 'ip_address'))
                            ->placeholder('Non renseignée'),
                    ]),
                Section::make('Acteur')
                    ->columns(2)
                    ->schema([
                        TextEntry::make('actor_type')
                            ->label('Type d’acteur')
                            ->badge()
                            ->state(fn (AuditActivity $record): ?string => self::stringProperty($record, 'actor_type'))
                            ->formatStateUsing(fn (mixed $state): string => self::actorTypeLabel($state))
                            ->color(fn (mixed $state): string => self::actorTypeColor($state)),
                        TextEntry::make('actor')
                            ->label('Acteur')
                            ->state(fn (AuditActivity $record): string => self::actorLabel($record)),
                    ]),
                Section::make('Ressource')
                    ->columns(2)
                    ->schema([
                        TextEntry::make('subject_type')
                            ->label('Type de ressource')
                            ->placeholder('Non renseigné'),
                        TextEntry::make('subject_id')
                            ->label('Identifiant ressource')
                            ->placeholder('Non renseigné'),
                    ]),
                Section::make('Métadonnées autorisées')
                    ->schema([
                        TextEntry::make('authorized_metadata')
                            ->label('Métadonnées')
                            ->state(fn (AuditActivity $record): array => self::authorizedMetadata($record))
                            ->listWithLineBreaks()
                            ->placeholder('Aucune métadonnée autorisée')
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('created_at')
                    ->label('Date et heure')
                    ->dateTime('d/m/Y H:i:s')
                    ->sortable(),
                TextColumn::make('description')
                    ->label('Action')
                    ->searchable()
                    ->sortable()
                    ->wrap(),
                TextColumn::make('actor_type')
                    ->label('Type d’acteur')
                    ->badge()
                    ->state(fn (AuditActivity $record): ?string => self::stringProperty($record, 'actor_type'))
                    ->formatStateUsing(fn (mixed $state): string => self::actorTypeLabel($state))
                    ->color(fn (mixed $state): string => self::actorTypeColor($state))
                    ->visibleFrom('xl'),
                TextColumn::make('actor')
                    ->label('Acteur')
                    ->state(fn (AuditActivity $record): string => self::actorLabel($record))
                    ->visibleFrom('xl'),
                TextColumn::make('subject_type')
                    ->label('Type de ressource')
                    ->placeholder('Non renseigné')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('subject_id')
                    ->label('Identifiant ressource')
                    ->placeholder('Non renseigné')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('outcome')
                    ->label('Résultat')
                    ->badge()
                    ->state(fn (AuditActivity $record): ?string => self::stringProperty($record, 'outcome'))
                    ->formatStateUsing(fn (mixed $state): string => self::outcomeLabel($state))
                    ->color(fn (mixed $state): string => self::outcomeColor($state)),
                TextColumn::make('failure_reason')
                    ->label('Motif d’échec')
                    ->state(fn (AuditActivity $record): ?string => self::stringProperty($record, 'failure_reason'))
                    ->formatStateUsing(fn (mixed $state): string => self::failureReasonLabel($state))
                    ->placeholder('Aucun')
                    ->toggleable()
                    ->visibleFrom('xl'),
                TextColumn::make('ip_address')
                    ->label('Adresse IP')
                    ->state(fn (AuditActivity $record): ?string => self::stringProperty($record, 'ip_address'))
                    ->placeholder('Non renseignée')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('correlation_id')
                    ->label('Correlation ID')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('event_uuid')
                    ->label('Event UUID')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('action')
                    ->label('Action')
                    ->options(fn (): array => self::actionOptions())
                    ->searchable()
                    ->attribute('description'),
                SelectFilter::make('actor_type')
                    ->label('Type d’acteur')
                    ->options(self::actorTypeOptions())
                    ->query(function (Builder $query, array $data): void {
                        $value = $data['value'] ?? null;

                        if (is_string($value) && $value !== '') {
                            $query->where('properties->actor_type', $value);
                        }
                    }),
                SelectFilter::make('actor')
                    ->label('Acteur')
                    ->options(fn (): array => self::actorOptions())
                    ->searchable()
                    ->query(function (Builder $query, array $data): void {
                        $value = $data['value'] ?? null;

                        if (is_scalar($value) && ctype_digit((string) $value)) {
                            $query
                                ->where('properties->actor_type', AuditActorType::User->value)
                                ->where('causer_type', (new User)->getMorphClass())
                                ->where('causer_id', (int) $value);
                        }
                    }),
                Filter::make('period')
                    ->label('Période')
                    ->form([
                        DatePicker::make('from')
                            ->label('Date de début'),
                        DatePicker::make('to')
                            ->label('Date de fin'),
                    ])
                    ->query(function (Builder $query, array $data): void {
                        $from = $data['from'] ?? null;
                        $to = $data['to'] ?? null;

                        if (is_string($from) && $from !== '') {
                            $query->where('created_at', '>=', Carbon::parse($from)->startOfDay()->toDateTimeString());
                        }

                        if (is_string($to) && $to !== '') {
                            $query->where('created_at', '<=', Carbon::parse($to)->endOfDay()->toDateTimeString());
                        }
                    }),
                SelectFilter::make('outcome')
                    ->label('Résultat')
                    ->options(self::outcomeOptions())
                    ->query(function (Builder $query, array $data): void {
                        $value = $data['value'] ?? null;

                        if (is_string($value) && $value !== '') {
                            $query->where('properties->outcome', $value);
                        }
                    }),
                Filter::make('correlation_id')
                    ->label('Correlation ID')
                    ->form([
                        TextInput::make('value')
                            ->label('Correlation ID')
                            ->placeholder('UUID exact'),
                    ])
                    ->query(function (Builder $query, array $data): void {
                        $value = $data['value'] ?? null;

                        if (is_string($value) && trim($value) !== '') {
                            $query->where('correlation_id', trim($value));
                        }
                    }),
            ])
            ->defaultSort(fn (Builder $query): Builder => $query->orderByDesc('created_at')->orderByDesc('id'))
            ->defaultKeySort(false)
            ->paginated([25, 50, 100])
            ->defaultPaginationPageOption(25)
            ->stackedOnMobile()
            ->toolbarActions([])
            ->recordActions([
                ViewAction::make(),
            ]);
    }

    /**
     * @return array<string, PageRegistration>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListAuditActivities::route('/'),
            'view' => ViewAuditActivity::route('/{record}'),
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function actionOptions(): array
    {
        return self::baseQuery()
            ->select('description')
            ->distinct()
            ->orderBy('description')
            ->pluck('description', 'description')
            ->mapWithKeys(fn (mixed $description, mixed $key): array => [(string) $key => (string) $description])
            ->all();
    }

    /**
     * @return array<string, string>
     */
    private static function actorOptions(): array
    {
        return User::query()
            ->orderBy('name')
            ->orderBy('id')
            ->get(['id', 'name'])
            ->mapWithKeys(fn (User $user): array => [
                (string) $user->getKey() => "{$user->name} (#{$user->getKey()})",
            ])
            ->all();
    }

    /**
     * @return array<string, string>
     */
    private static function actorTypeOptions(): array
    {
        return [
            AuditActorType::User->value => 'Utilisateur',
            AuditActorType::System->value => 'Système',
            AuditActorType::Anonymous->value => 'Anonyme',
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function outcomeOptions(): array
    {
        return [
            AuditOutcome::Success->value => 'Succès',
            AuditOutcome::Failure->value => 'Échec',
        ];
    }

    /**
     * @return Builder<AuditActivity>
     */
    private static function baseQuery(): Builder
    {
        return AuditActivity::query()
            ->where('log_name', SpatieAuditLogger::LOG_NAME);
    }

    private static function property(AuditActivity $record, string $key): mixed
    {
        $properties = $record->properties;

        if (! $properties instanceof Collection) {
            return null;
        }

        return $properties->get($key);
    }

    private static function stringProperty(AuditActivity $record, string $key): ?string
    {
        $value = self::property($record, $key);

        return is_string($value) && $value !== '' ? $value : null;
    }

    private static function actorTypeLabel(mixed $state): string
    {
        return match ($state) {
            AuditActorType::User->value => 'Utilisateur',
            AuditActorType::System->value => 'Système',
            AuditActorType::Anonymous->value => 'Anonyme',
            default => 'Non renseigné',
        };
    }

    private static function actorTypeColor(mixed $state): string
    {
        return match ($state) {
            AuditActorType::User->value => 'info',
            AuditActorType::System->value => 'gray',
            AuditActorType::Anonymous->value => 'warning',
            default => 'gray',
        };
    }

    private static function actorLabel(AuditActivity $record): string
    {
        $actorType = self::stringProperty($record, 'actor_type');

        if ($actorType === AuditActorType::System->value) {
            return 'Système';
        }

        if ($actorType === AuditActorType::Anonymous->value) {
            return 'Anonyme';
        }

        if ($actorType === AuditActorType::User->value) {
            return self::userActorLabel($record);
        }

        return 'Non renseigné';
    }

    private static function userActorLabel(AuditActivity $record): string
    {
        $causerId = $record->causer_id === null ? null : (int) $record->causer_id;

        if ($causerId === null || $causerId < 1) {
            return 'Utilisateur (identité incomplète)';
        }

        if ($record->causer_type !== (new User)->getMorphClass()) {
            return "Utilisateur #{$causerId} (type incohérent)";
        }

        $causer = $record->causerUser;

        if ($causer instanceof User) {
            return "{$causer->name} (#{$causerId})";
        }

        return "Utilisateur #{$causerId} (introuvable)";
    }

    private static function outcomeLabel(mixed $state): string
    {
        return match ($state) {
            AuditOutcome::Success->value => 'Succès',
            AuditOutcome::Failure->value => 'Échec',
            default => 'Non renseigné',
        };
    }

    private static function outcomeColor(mixed $state): string
    {
        return match ($state) {
            AuditOutcome::Success->value => 'success',
            AuditOutcome::Failure->value => 'danger',
            default => 'gray',
        };
    }

    private static function failureReasonLabel(mixed $state): string
    {
        return match ($state) {
            AuditFailureReason::AuthorizationDenied->value => 'Autorisation refusée',
            AuditFailureReason::AuthenticationFailed->value => 'Authentification échouée',
            AuditFailureReason::ValidationFailed->value => 'Validation échouée',
            AuditFailureReason::OperationFailed->value => 'Opération échouée',
            AuditFailureReason::TechnicalError->value => 'Erreur technique',
            default => is_string($state) && $state !== '' ? $state : 'Aucun',
        };
    }

    /**
     * @return list<string>
     */
    private static function authorizedMetadata(AuditActivity $record): array
    {
        $properties = $record->properties;

        if (! $properties instanceof Collection) {
            return [];
        }

        $lines = [];

        foreach (AuditMetadata::ALLOWED_KEYS as $key) {
            if (! $properties->has($key)) {
                continue;
            }

            $value = $properties->get($key);

            if (! ($value === null || is_scalar($value))) {
                continue;
            }

            $lines[] = "{$key} : ".self::formatScalar($value);
        }

        return $lines;
    }

    private static function formatScalar(mixed $value): string
    {
        if ($value === null) {
            return '—';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        return (string) $value;
    }
}
