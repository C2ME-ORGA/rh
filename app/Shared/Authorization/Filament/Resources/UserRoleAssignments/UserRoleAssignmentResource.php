<?php

namespace App\Shared\Authorization\Filament\Resources\UserRoleAssignments;

use App\Models\User;
use App\Shared\Authorization\Enums\SystemRole;
use App\Shared\Authorization\Exceptions\ActorNotAuthorizedException;
use App\Shared\Authorization\Exceptions\AuthorizationMutationException;
use App\Shared\Authorization\Filament\Resources\UserRoleAssignments\Pages\ListUserRoleAssignments;
use App\Shared\Authorization\Filament\Resources\UserRoleAssignments\Pages\ViewUserRoleAssignment;
use App\Shared\Authorization\Models\Role;
use App\Shared\Authorization\Services\RoleAssignmentService;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/**
 * @extends resource<User>
 */
class UserRoleAssignmentResource extends Resource
{
    protected static ?string $model = User::class;

    protected static ?string $recordTitleAttribute = 'name';

    protected static ?string $modelLabel = 'Attribution de profil';

    protected static ?string $pluralModelLabel = 'Attributions de profils';

    protected static bool $hasTitleCaseModelLabel = false;

    protected static ?string $slug = 'user-role-assignments';

    protected static ?string $navigationLabel = 'Attributions';

    protected static string|UnitEnum|null $navigationGroup = 'Habilitations';

    protected static ?int $navigationSort = 30;

    /**
     * @return Builder<User>
     */
    public static function getEloquentQuery(): Builder
    {
        return User::query()->with(['role', 'employee']);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Compte')
                    ->columns(2)
                    ->schema([
                        TextEntry::make('name')
                            ->label('Nom'),
                        TextEntry::make('email')
                            ->label('Adresse e-mail'),
                        TextEntry::make('employee.first_names')
                            ->label('Prénom(s) du salarié')
                            ->placeholder('Non disponible'),
                    ]),
                Section::make('Profil attribué')
                    ->columns(2)
                    ->schema([
                        TextEntry::make('role_display')
                            ->label('Profil actuellement attribué')
                            ->badge()
                            ->state(fn (User $record): string => self::roleLabel($record))
                            ->color(fn (string $state): string => self::roleColor($state)),
                        TextEntry::make('role_type')
                            ->label('Type de profil')
                            ->badge()
                            ->state(fn (User $record): string => self::roleTypeLabel($record))
                            ->color(fn (string $state): string => self::roleTypeColor($state)),
                    ]),
                Section::make('Rattachement salarié')
                    ->schema([
                        TextEntry::make('employee.employee_number')
                            ->label('Dossier salarié')
                            ->placeholder('Aucun dossier salarié'),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label('Nom')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('employee.first_names')
                    ->label('Prénom(s) du salarié')
                    ->placeholder('Non disponible')
                    ->visibleFrom('2xl'),
                TextColumn::make('email')
                    ->label('Adresse e-mail')
                    ->searchable()
                    ->sortable()
                    ->visibleFrom('xl'),
                TextColumn::make('role_display')
                    ->label('Profil actuellement attribué')
                    ->badge()
                    ->state(fn (User $record): string => self::roleLabel($record))
                    ->color(fn (string $state): string => self::roleColor($state)),
                TextColumn::make('role_type')
                    ->label('Type de profil')
                    ->badge()
                    ->state(fn (User $record): string => self::roleTypeLabel($record))
                    ->color(fn (string $state): string => self::roleTypeColor($state))
                    ->visibleFrom('2xl'),
                TextColumn::make('employee.employee_number')
                    ->label('Dossier salarié')
                    ->placeholder('Aucun dossier salarié')
                    ->visibleFrom('xl')
                    ->extraCellAttributes(['class' => 'c2me-hide-from-2xl'])
                    ->extraHeaderAttributes(['class' => 'c2me-hide-from-2xl']),
            ])
            ->stackedOnMobile()
            ->defaultSort('name')
            ->recordActions([
                ViewAction::make(),
                self::assignAction(),
                self::changeAction(),
                self::removeAction(),
            ]);
    }

    public static function assignAction(): Action
    {
        return Action::make('assign')
            ->label('Attribuer')
            ->color('success')
            ->requiresConfirmation()
            ->modalHeading('Attribuer un profil')
            ->modalDescription(fn (User $record, array $data): string => self::assignConfirmationDescription($record, $data))
            ->modalSubmitActionLabel('Confirmer l’attribution')
            ->schema([
                self::roleSelect('Profil à attribuer'),
            ])
            ->visible(fn (User $record): bool => self::canUseAction('assignRole', $record))
            ->authorize('assignRole')
            ->action(function (User $record, array $data): void {
                self::performAssign($record, $data);
            });
    }

    public static function changeAction(): Action
    {
        return Action::make('change')
            ->label('Changer')
            ->color('warning')
            ->requiresConfirmation()
            ->modalHeading('Changer le profil')
            ->modalDescription(fn (User $record, array $data): string => self::changeConfirmationDescription($record, $data))
            ->modalSubmitActionLabel('Confirmer le changement')
            ->schema([
                self::roleSelect('Nouveau profil'),
            ])
            ->visible(fn (User $record): bool => self::canUseAction('changeRole', $record))
            ->authorize('changeRole')
            ->action(function (User $record, array $data): void {
                self::performChange($record, $data);
            });
    }

    public static function removeAction(): Action
    {
        return Action::make('remove')
            ->label('Retirer')
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading('Retirer le profil')
            ->modalDescription(fn (User $record): string => self::removeConfirmationDescription($record))
            ->modalSubmitActionLabel('Confirmer le retrait du profil')
            ->visible(fn (User $record): bool => self::canUseAction('removeRole', $record))
            ->authorize('removeRole')
            ->action(function (User $record): void {
                self::performRemove($record);
            });
    }

    /**
     * @return array<string, PageRegistration>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListUserRoleAssignments::route('/'),
            'view' => ViewUserRoleAssignment::route('/{record}'),
        ];
    }

    private static function roleSelect(string $label): Select
    {
        return Select::make('role')
            ->label($label)
            ->options(self::systemRoleOptions())
            ->required()
            ->in(array_keys(self::systemRoleOptions()))
            ->native(false)
            ->helperText('Seuls les profils système peuvent être attribués.');
    }

    /**
     * @return array<string, string>
     */
    private static function systemRoleOptions(): array
    {
        $options = [];

        foreach (SystemRole::cases() as $systemRole) {
            $options[$systemRole->value] = $systemRole->label();
        }

        return $options;
    }

    private static function canUseAction(string $ability, User $target): bool
    {
        $actor = Auth::user();

        return $actor instanceof User
            && Gate::forUser($actor)->allows($ability, $target);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function performAssign(User $record, array $data): void
    {
        $target = self::freshTarget($record);

        if (! $target instanceof User) {
            self::notifyDanger('Attribution impossible', 'L’utilisateur cible est introuvable.');

            return;
        }

        if ($target->role_id !== null) {
            self::notifyDanger(
                'Attribution impossible',
                'Un profil est déjà attribué à cet utilisateur. Utilisez l’action « Changer ».',
            );

            return;
        }

        $role = self::resolveSelectedRole($data);

        if (! $role instanceof SystemRole) {
            self::notifyDanger('Profil invalide', 'Le profil sélectionné n’est pas un profil système valide.');

            return;
        }

        try {
            app(RoleAssignmentService::class)->assign($target, $role);
        } catch (AuthorizationMutationException|ActorNotAuthorizedException $exception) {
            self::notifyDanger('Attribution impossible', $exception->getMessage());

            return;
        }

        $record->refresh();

        Notification::make()
            ->success()
            ->title('Profil attribué')
            ->body("Le profil « {$role->label()} » a été attribué à {$record->name}.")
            ->send();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function performChange(User $record, array $data): void
    {
        $target = self::freshTarget($record);

        if (! $target instanceof User) {
            self::notifyDanger('Changement impossible', 'L’utilisateur cible est introuvable.');

            return;
        }

        if ($target->role_id === null) {
            self::notifyDanger(
                'Changement impossible',
                'Aucun profil n’est actuellement attribué à cet utilisateur. Utilisez l’action « Attribuer ».',
            );

            return;
        }

        $role = self::resolveSelectedRole($data);

        if (! $role instanceof SystemRole) {
            self::notifyDanger('Profil invalide', 'Le profil sélectionné n’est pas un profil système valide.');

            return;
        }

        try {
            app(RoleAssignmentService::class)->change($target, $role);
        } catch (AuthorizationMutationException|ActorNotAuthorizedException $exception) {
            self::notifyDanger('Changement impossible', $exception->getMessage());

            return;
        }

        $record->refresh();

        Notification::make()
            ->success()
            ->title('Profil modifié')
            ->body("Le profil de {$record->name} est maintenant « {$role->label()} ».")
            ->send();
    }

    private static function performRemove(User $record): void
    {
        $target = self::freshTarget($record);

        if (! $target instanceof User) {
            self::notifyDanger('Retrait impossible', 'L’utilisateur cible est introuvable.');

            return;
        }

        if ($target->role_id === null) {
            self::notifyDanger(
                'Retrait impossible',
                'Aucun profil n’est actuellement attribué à cet utilisateur.',
            );

            return;
        }

        try {
            app(RoleAssignmentService::class)->remove($target);
        } catch (AuthorizationMutationException|ActorNotAuthorizedException $exception) {
            self::notifyDanger('Retrait impossible', $exception->getMessage());

            return;
        }

        $record->refresh();

        Notification::make()
            ->success()
            ->title('Profil retiré')
            ->body("Le profil de {$record->name} a été retiré.")
            ->send();
    }

    private static function freshTarget(User $record): ?User
    {
        return User::query()->whereKey($record->getKey())->first();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function resolveSelectedRole(array $data): ?SystemRole
    {
        $value = $data['role'] ?? null;

        return is_string($value) ? SystemRole::tryFrom($value) : null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function assignConfirmationDescription(User $record, array $data): string
    {
        $profile = self::resolveSelectedRole($data)?->label();

        if ($profile === null) {
            return "Sélectionnez le profil à attribuer à {$record->name} ({$record->email})."
                .' Aucune modification ne sera effectuée avant confirmation.';
        }

        return "Le profil « {$profile} » sera attribué à {$record->name} ({$record->email}).";
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function changeConfirmationDescription(User $record, array $data): string
    {
        $current = self::currentRoleDescription($record);
        $profile = self::resolveSelectedRole($data)?->label();

        if ($profile === null) {
            return "Le profil actuel de {$record->name} ({$record->email}) est « {$current} »."
                .' Sélectionnez le nouveau profil à appliquer. Aucune modification ne sera effectuée avant confirmation.';
        }

        return "Le profil actuel de {$record->name} ({$record->email}) est « {$current} »."
            ." Il sera remplacé par « {$profile} ».";
    }

    private static function removeConfirmationDescription(User $record): string
    {
        $current = self::currentRoleDescription($record);

        return "Le profil « {$current} » sera retiré à {$record->name} ({$record->email})."
            .' L’utilisateur perdra immédiatement les droits associés à ce profil lors de ses prochaines requêtes authentifiées.'
            .' Aucune révocation globale de session n’est effectuée.';
    }

    private static function currentRoleDescription(User $user): string
    {
        if (! $user->role instanceof Role) {
            return 'Aucun profil attribué';
        }

        return self::roleLabel($user).' — '.self::roleTypeLabel($user);
    }

    private static function notifyDanger(string $title, string $body): void
    {
        Notification::make()
            ->danger()
            ->title($title)
            ->body($body)
            ->send();
    }

    private static function roleLabel(User $user): string
    {
        $role = $user->role;

        if (! $role instanceof Role) {
            return 'Aucun profil attribué';
        }

        return "{$role->name} ({$role->code})";
    }

    private static function roleTypeLabel(User $user): string
    {
        $role = $user->role;

        if (! $role instanceof Role) {
            return 'Aucun profil';
        }

        return $role->is_system ? 'Système' : 'Historique / personnalisé';
    }

    private static function roleColor(string $label): string
    {
        return $label === 'Aucun profil attribué' ? 'gray' : 'primary';
    }

    private static function roleTypeColor(string $label): string
    {
        return match ($label) {
            'Système' => 'success',
            'Historique / personnalisé' => 'warning',
            default => 'gray',
        };
    }
}
