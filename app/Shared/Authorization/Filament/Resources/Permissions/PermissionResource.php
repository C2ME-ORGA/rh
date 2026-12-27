<?php

namespace App\Shared\Authorization\Filament\Resources\Permissions;

use App\Shared\Authorization\Filament\Resources\Permissions\Pages\ListPermissions;
use App\Shared\Authorization\Filament\Resources\Permissions\Pages\ViewPermission;
use App\Shared\Authorization\Models\Permission;
use App\Shared\Authorization\Models\Role;
use App\Shared\Authorization\Services\PermissionRegistry;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

/**
 * @extends resource<Permission>
 */
class PermissionResource extends Resource
{
    private const string DECLARED_LABEL = 'Déclarée';

    private const string UNDECLARED_LABEL = 'Non déclarée actuellement';

    protected static ?string $model = Permission::class;

    protected static ?string $recordTitleAttribute = 'name';

    protected static ?string $modelLabel = 'Permission';

    protected static ?string $pluralModelLabel = 'Permissions';

    protected static bool $hasTitleCaseModelLabel = false;

    protected static ?string $slug = 'permissions';

    protected static ?string $navigationLabel = 'Permissions';

    protected static string|UnitEnum|null $navigationGroup = 'Habilitations';

    protected static ?int $navigationSort = 20;

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Permission')
                    ->columns(2)
                    ->schema([
                        TextEntry::make('code')
                            ->label('Code'),
                        TextEntry::make('name')
                            ->label('Nom'),
                        TextEntry::make('domain')
                            ->label('Domaine'),
                        TextEntry::make('is_sensitive')
                            ->label('Sensibilité')
                            ->badge()
                            ->formatStateUsing(fn (bool $state): string => self::sensitiveLabel($state))
                            ->color(fn (bool $state): string => $state ? 'danger' : 'gray'),
                        TextEntry::make('declaration')
                            ->label('Déclaration')
                            ->badge()
                            ->state(fn (Permission $record): string => self::declarationLabel($record))
                            ->color(fn (string $state): string => $state === self::DECLARED_LABEL ? 'success' : 'warning'),
                        TextEntry::make('description')
                            ->label('Description')
                            ->placeholder('Non renseignée')
                            ->columnSpanFull(),
                    ]),
                Section::make('Profils associés')
                    ->schema([
                        TextEntry::make('roles_list')
                            ->label('Profils')
                            ->state(fn (Permission $record): array => $record->roles()
                                ->orderBy('name')
                                ->get()
                                ->map(fn (Role $role): string => "{$role->code} — {$role->name}")
                                ->all())
                            ->listWithLineBreaks()
                            ->placeholder('Aucun profil associé')
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('code')
                    ->label('Code')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('name')
                    ->label('Nom')
                    ->searchable()
                    ->sortable()
                    ->visibleFrom('xl'),
                TextColumn::make('domain')
                    ->label('Domaine')
                    ->searchable()
                    ->sortable()
                    ->visibleFrom('xl'),
                TextColumn::make('description')
                    ->label('Description')
                    ->searchable()
                    ->limit(80)
                    ->placeholder('Non renseignée')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('is_sensitive')
                    ->label('Sensible')
                    ->badge()
                    ->formatStateUsing(fn (bool $state): string => self::sensitiveLabel($state))
                    ->color(fn (bool $state): string => $state ? 'danger' : 'gray')
                    ->visibleFrom('xl'),
                TextColumn::make('roles.name')
                    ->label('Profils associés')
                    ->badge()
                    ->listWithLineBreaks()
                    ->placeholder('Aucun')
                    ->visibleFrom('2xl'),
                TextColumn::make('declaration')
                    ->label('Déclaration')
                    ->badge()
                    ->state(fn (Permission $record): string => self::declarationLabel($record))
                    ->color(fn (string $state): string => $state === self::DECLARED_LABEL ? 'success' : 'warning'),
            ])
            ->stackedOnMobile()
            ->defaultSort('code')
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
            'index' => ListPermissions::route('/'),
            'view' => ViewPermission::route('/{record}'),
        ];
    }

    private static function declarationLabel(Permission $permission): string
    {
        return app(PermissionRegistry::class)->find($permission->code) !== null
            ? self::DECLARED_LABEL
            : self::UNDECLARED_LABEL;
    }

    private static function sensitiveLabel(bool $isSensitive): string
    {
        return $isSensitive ? 'Oui' : 'Non';
    }
}
