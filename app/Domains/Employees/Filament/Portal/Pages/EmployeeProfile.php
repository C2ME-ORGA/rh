<?php

namespace App\Domains\Employees\Filament\Portal\Pages;

use App\Domains\Employees\Models\Employee;
use App\Models\User;
use Filament\Infolists\Components\TextEntry;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

class EmployeeProfile extends Page
{
    protected static ?string $slug = 'mon-dossier';

    protected static ?string $navigationLabel = 'Mon dossier';

    protected static ?int $navigationSort = 1;

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user instanceof User
            && Gate::forUser($user)->allows('viewOwnProfile', Employee::class);
    }

    public function getTitle(): string
    {
        return 'Mon dossier salarié';
    }

    public function content(Schema $schema): Schema
    {
        $employee = $this->employee();

        if (! $employee instanceof Employee) {
            return $schema->components([
                Section::make('Mon dossier salarié')
                    ->schema([
                        TextEntry::make('empty_state')
                            ->label('État du dossier')
                            ->state('Aucun dossier salarié n’est associé à votre compte.'),
                    ]),
            ]);
        }

        return $schema->components([
            Section::make('Identité')
                ->columns(2)
                ->schema([
                    TextEntry::make('employee_number')
                        ->label('Matricule')
                        ->state($employee->employee_number),
                    TextEntry::make('status')
                        ->label('Statut')
                        ->state($employee->status->label()),
                    TextEntry::make('birth_name')
                        ->label('Nom de naissance')
                        ->state($employee->birth_name),
                    TextEntry::make('usage_name')
                        ->label('Nom d’usage')
                        ->state($employee->usage_name)
                        ->placeholder('Non renseigné'),
                    TextEntry::make('first_names')
                        ->label('Prénom(s)')
                        ->state($employee->first_names),
                    TextEntry::make('birth_date')
                        ->label('Date de naissance')
                        ->state($employee->birth_date->format('d/m/Y')),
                    TextEntry::make('birth_place')
                        ->label('Lieu de naissance')
                        ->state($employee->birth_place),
                ]),
            Section::make('Coordonnées')
                ->columns(2)
                ->schema([
                    TextEntry::make('address')
                        ->label('Adresse postale')
                        ->state($employee->address),
                    TextEntry::make('address_complement')
                        ->label('Complément d’adresse')
                        ->state($employee->address_complement)
                        ->placeholder('Non renseigné'),
                    TextEntry::make('postal_code')
                        ->label('Code postal')
                        ->state($employee->postal_code),
                    TextEntry::make('city')
                        ->label('Ville')
                        ->state($employee->city),
                    TextEntry::make('country_code')
                        ->label('Code pays ISO')
                        ->state($employee->country_code),
                    TextEntry::make('personal_phone')
                        ->label('Téléphone personnel')
                        ->state($employee->personal_phone),
                    TextEntry::make('personal_email')
                        ->label('Adresse e-mail personnelle')
                        ->state($employee->personal_email),
                ]),
            Section::make('Situation personnelle')
                ->columns(2)
                ->schema([
                    TextEntry::make('marital_status')
                        ->label('Situation familiale')
                        ->state($employee->marital_status),
                    TextEntry::make('dependents_count')
                        ->label('Nombre de personnes à charge')
                        ->state($employee->dependents_count),
                ]),
            Section::make('Informations administratives')
                ->columns(2)
                ->schema([
                    TextEntry::make('company_entry_date')
                        ->label('Date d’entrée dans l’entreprise')
                        ->state($employee->company_entry_date->format('d/m/Y')),
                    TextEntry::make('establishment_name')
                        ->label('Établissement de rattachement')
                        ->state($employee->establishment_name)
                        ->placeholder('Non renseigné'),
                ]),
        ]);
    }

    private function employee(): ?Employee
    {
        $user = Auth::user();

        if (! $user instanceof User) {
            return null;
        }

        return Employee::query()
            ->visibleTo($user)
            ->where('employees.user_id', $user->getKey())
            ->first();
    }
}
