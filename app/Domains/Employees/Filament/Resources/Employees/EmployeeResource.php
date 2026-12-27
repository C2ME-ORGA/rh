<?php

namespace App\Domains\Employees\Filament\Resources\Employees;

use App\Domains\Employees\Actions\DeactivateEmployee;
use App\Domains\Employees\Enums\EmployeeStatus;
use App\Domains\Employees\Filament\Resources\Employees\Pages\CreateEmployee;
use App\Domains\Employees\Filament\Resources\Employees\Pages\EditEmployee;
use App\Domains\Employees\Filament\Resources\Employees\Pages\ListEmployees;
use App\Domains\Employees\Filament\Resources\Employees\Pages\ManageEmployeeBankDetails;
use App\Domains\Employees\Filament\Resources\Employees\Pages\ViewEmployee;
use App\Domains\Employees\Models\Employee;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

/**
 * @extends resource<Employee>
 */
class EmployeeResource extends Resource
{
    protected static ?string $model = Employee::class;

    protected static ?string $recordTitleAttribute = 'employee_number';

    protected static ?string $modelLabel = 'Salarié';

    protected static ?string $pluralModelLabel = 'Salariés';

    protected static bool $hasTitleCaseModelLabel = false;

    protected static ?string $slug = 'employees';

    public static function getEloquentQuery(): Builder
    {
        $user = Auth::user();

        if (! $user instanceof User) {
            return Employee::query()->whereRaw('0 = 1');
        }

        return Employee::query()->visibleTo($user);
    }

    public static function getRecordRouteBindingEloquentQuery(): Builder
    {
        return Employee::query();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Matricule')
                    ->schema([
                        TextInput::make('employee_number')
                            ->label('Matricule')
                            ->disabled()
                            ->dehydrated(false)
                            ->placeholder('Généré automatiquement'),
                    ]),
                Section::make('Identité')
                    ->columns(2)
                    ->schema([
                        TextInput::make('birth_name')
                            ->label('Nom de naissance')
                            ->required()
                            ->maxLength(255),
                        TextInput::make('usage_name')
                            ->label('Nom d’usage')
                            ->maxLength(255),
                        TextInput::make('first_names')
                            ->label('Prénom(s)')
                            ->required()
                            ->maxLength(255),
                        DatePicker::make('birth_date')
                            ->label('Date de naissance')
                            ->required(),
                        TextInput::make('birth_place')
                            ->label('Lieu de naissance')
                            ->required()
                            ->maxLength(255),
                    ]),
                Section::make('Coordonnées')
                    ->columns(2)
                    ->schema([
                        TextInput::make('address')
                            ->label('Adresse postale')
                            ->required()
                            ->maxLength(255)
                            ->columnSpanFull(),
                        TextInput::make('address_complement')
                            ->label('Complément d’adresse')
                            ->maxLength(255)
                            ->columnSpanFull(),
                        TextInput::make('postal_code')
                            ->label('Code postal')
                            ->required()
                            ->maxLength(20),
                        TextInput::make('city')
                            ->label('Ville')
                            ->required()
                            ->maxLength(255),
                        TextInput::make('country_code')
                            ->label('Code pays ISO')
                            ->required()
                            ->maxLength(2)
                            ->helperText('Code ISO à deux lettres, par exemple FR.'),
                        TextInput::make('personal_phone')
                            ->label('Téléphone personnel')
                            ->tel()
                            ->required()
                            ->maxLength(30),
                        TextInput::make('personal_email')
                            ->label('Adresse e-mail personnelle')
                            ->email()
                            ->required()
                            ->maxLength(255),
                    ]),
                Section::make('Situation personnelle')
                    ->columns(2)
                    ->schema([
                        TextInput::make('marital_status')
                            ->label('Situation familiale')
                            ->required()
                            ->maxLength(50),
                        TextInput::make('dependents_count')
                            ->label('Nombre de personnes à charge')
                            ->integer()
                            ->required()
                            ->minValue(0)
                            ->maxValue(65535)
                            ->default(0),
                    ]),
                Section::make('Informations administratives')
                    ->columns(2)
                    ->schema([
                        DatePicker::make('company_entry_date')
                            ->label('Date d’entrée dans l’entreprise')
                            ->required(),
                        TextInput::make('establishment_name')
                            ->label('Établissement de rattachement')
                            ->maxLength(150),
                    ]),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Dossier salarié')
                    ->columns(2)
                    ->schema([
                        TextEntry::make('employee_number')->label('Matricule'),
                        TextEntry::make('status')
                            ->label('Statut')
                            ->badge()
                            ->formatStateUsing(fn (mixed $state): string => self::statusLabel($state))
                            ->color(fn (mixed $state): string => self::statusColor($state)),
                    ]),
                Section::make('Identité')
                    ->columns(2)
                    ->schema([
                        TextEntry::make('birth_name')->label('Nom de naissance'),
                        TextEntry::make('usage_name')->label('Nom d’usage')->placeholder('Non renseigné'),
                        TextEntry::make('first_names')->label('Prénom(s)'),
                        TextEntry::make('birth_date')->label('Date de naissance')->date('d/m/Y'),
                        TextEntry::make('birth_place')->label('Lieu de naissance'),
                    ]),
                Section::make('Coordonnées')
                    ->columns(2)
                    ->schema([
                        TextEntry::make('address')->label('Adresse postale'),
                        TextEntry::make('address_complement')->label('Complément d’adresse')->placeholder('Non renseigné'),
                        TextEntry::make('postal_code')->label('Code postal'),
                        TextEntry::make('city')->label('Ville'),
                        TextEntry::make('country_code')->label('Code pays ISO'),
                        TextEntry::make('personal_phone')->label('Téléphone personnel'),
                        TextEntry::make('personal_email')->label('Adresse e-mail personnelle'),
                    ]),
                Section::make('Situation personnelle')
                    ->columns(2)
                    ->schema([
                        TextEntry::make('marital_status')->label('Situation familiale'),
                        TextEntry::make('dependents_count')->label('Nombre de personnes à charge'),
                    ]),
                Section::make('Informations administratives')
                    ->columns(2)
                    ->schema([
                        TextEntry::make('company_entry_date')->label('Date d’entrée dans l’entreprise')->date('d/m/Y'),
                        TextEntry::make('establishment_name')->label('Établissement de rattachement')->placeholder('Non renseigné'),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('employee_number')
                    ->label('Matricule')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('birth_name')
                    ->label('Nom de naissance')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('usage_name')
                    ->label('Nom d’usage')
                    ->searchable()
                    ->sortable()
                    ->placeholder('—')
                    ->visibleFrom('xl'),
                TextColumn::make('first_names')
                    ->label('Prénom(s)')
                    ->searchable()
                    ->sortable()
                    ->visibleFrom('xl'),
                TextColumn::make('status')
                    ->label('Statut')
                    ->badge()
                    ->formatStateUsing(fn (mixed $state): string => self::statusLabel($state))
                    ->color(fn (mixed $state): string => self::statusColor($state)),
            ])
            ->stackedOnMobile()
            ->defaultSort('employee_number')
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
                self::deactivateAction(),
            ]);
    }

    public static function deactivateAction(): Action
    {
        return Action::make('deactivate')
            ->label('Désactiver')
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading('Désactiver le salarié')
            ->modalDescription('Le dossier du salarié sera conservé et son statut passera à inactif.')
            ->authorize('deactivate')
            ->visible(fn (Employee $record): bool => $record->status === EmployeeStatus::Active)
            ->action(function (Employee $record): void {
                $actor = Auth::user();

                abort_unless($actor instanceof User, 403);

                app(DeactivateEmployee::class)->execute($record, $actor);
            });
    }

    /**
     * @return array<string, PageRegistration>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListEmployees::route('/'),
            'create' => CreateEmployee::route('/create'),
            'view' => ViewEmployee::route('/{record}'),
            'edit' => EditEmployee::route('/{record}/edit'),
            'bank-details' => ManageEmployeeBankDetails::route('/{record}/bank-details'),
        ];
    }

    private static function statusLabel(mixed $state): string
    {
        if ($state instanceof EmployeeStatus) {
            return $state->label();
        }

        return EmployeeStatus::tryFrom((string) $state)?->label() ?? '';
    }

    private static function statusColor(mixed $state): string
    {
        $status = $state instanceof EmployeeStatus
            ? $state
            : EmployeeStatus::tryFrom((string) $state);

        return $status === EmployeeStatus::Active ? 'success' : 'gray';
    }
}
