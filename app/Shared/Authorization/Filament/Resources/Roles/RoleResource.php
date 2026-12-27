<?php

namespace App\Shared\Authorization\Filament\Resources\Roles;

use App\Shared\Authorization\Filament\Resources\Roles\Pages\ListRoles;
use App\Shared\Authorization\Filament\Resources\Roles\Pages\ViewRole;
use App\Shared\Authorization\Models\Permission;
use App\Shared\Authorization\Models\Role;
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
 * @extends resource<Role>
 */
class RoleResource extends Resource
{
    protected static ?string $model = Role::class;

    protected static ?string $recordTitleAttribute = 'name';

    protected static ?string $modelLabel = 'Profil';

    protected static ?string $pluralModelLabel = 'Profils';

    protected static bool $hasTitleCaseModelLabel = false;

    protected static ?string $slug = 'roles';

    protected static ?string $navigationLabel = 'Profils';

    protected static string|UnitEnum|null $navigationGroup = 'Habilitations';

    protected static ?int $navigationSort = 10;

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Profil')
                    ->columns(2)
                    ->schema([
                        TextEntry::make('code')
                            ->label('Code'),
                        TextEntry::make('name')
                            ->label('Nom'),
                        TextEntry::make('description')
                            ->label('Description')
                            ->placeholder('Non renseignée')
                            ->columnSpanFull(),
                        TextEntry::make('is_system')
                            ->label('Statut')
                            ->badge()
                            ->formatStateUsing(fn (bool $state): string => self::roleStatusLabel($state))
                            ->color(fn (bool $state): string => $state ? 'success' : 'warning'),
                    ]),
                Section::make('Utilisation')
                    ->columns(2)
                    ->schema([
                        TextEntry::make('users_count')
                            ->label('Utilisateurs associés')
                            ->counts('users'),
                        TextEntry::make('permissions_count')
                            ->label('Permissions associées')
                            ->counts('permissions'),
                    ]),
                Section::make('Permissions associées')
                    ->schema([
                        TextEntry::make('permissions_list')
                            ->label('Permissions')
                            ->state(fn (Role $record): array => $record->permissions()
                                ->orderBy('code')
                                ->get()
                                ->map(fn (Permission $permission): string => "{$permission->code} — {$permission->name}")
                                ->all())
                            ->listWithLineBreaks()
                            ->placeholder('Aucune permission associée')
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
                    ->sortable(),
                TextColumn::make('description')
                    ->label('Description')
                    ->searchable()
                    ->limit(80)
                    ->placeholder('Non renseignée')
                    ->visibleFrom('2xl'),
                TextColumn::make('is_system')
                    ->label('Statut')
                    ->badge()
                    ->formatStateUsing(fn (bool $state): string => self::roleStatusLabel($state))
                    ->color(fn (bool $state): string => $state ? 'success' : 'warning'),
                TextColumn::make('users_count')
                    ->label('Utilisateurs')
                    ->counts('users')
                    ->visibleFrom('xl'),
                TextColumn::make('permissions_count')
                    ->label('Permissions')
                    ->counts('permissions'),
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
            'index' => ListRoles::route('/'),
            'view' => ViewRole::route('/{record}'),
        ];
    }

    private static function roleStatusLabel(bool $isSystem): string
    {
        return $isSystem ? 'Système' : 'Historique / personnalisé';
    }
}
