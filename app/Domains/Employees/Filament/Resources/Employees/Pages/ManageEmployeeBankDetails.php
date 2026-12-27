<?php

namespace App\Domains\Employees\Filament\Resources\Employees\Pages;

use App\Domains\Employees\Actions\UpdateEmployeeBankDetails;
use App\Domains\Employees\Filament\Resources\Employees\EmployeeResource;
use App\Domains\Employees\Models\Employee;
use App\Domains\Employees\Models\EmployeeBankDetails;
use App\Domains\Employees\Services\EmployeeValidator;
use App\Models\User;
use App\Shared\Audit\Contracts\AuditLogger;
use App\Shared\Audit\Data\AuditEventData;
use App\Shared\Audit\Enums\AuditActorType;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

/**
 * @property-read Schema $form
 */
class ManageEmployeeBankDetails extends Page
{
    use InteractsWithRecord;

    protected static string $resource = EmployeeResource::class;

    /**
     * @var array<string, mixed> | null
     */
    public ?array $data = [];

    public function getRecord(): Employee
    {
        $record = $this->record;

        abort_unless($record instanceof Employee, 404);

        return $record;
    }

    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);

        $this->authorizeBankAccess();

        $bankDetails = $this->bankDetails();

        if ($bankDetails->exists) {
            $this->recordSensitiveDataAccess($bankDetails);
        }

        $this->fillForm($bankDetails);
    }

    public function hydrate(): void
    {
        $this->authorizeBankAccess();
    }

    public static function authorizeResourceAccess(): void
    {
        // Cette page possède sa propre autorisation bancaire, contrôlée par canAccess(), mount() et hydrate().
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    public static function canAccess(array $parameters = []): bool
    {
        $record = $parameters['record'] ?? null;

        if (is_int($record) || is_string($record)) {
            $record = Employee::query()->find($record);
        }

        $user = Auth::user();

        return $record instanceof Employee
            && $user instanceof User
            && Gate::forUser($user)->allows('viewBankDetails', $record);
    }

    public function getTitle(): string
    {
        return 'Coordonnées bancaires';
    }

    public function defaultForm(Schema $schema): Schema
    {
        return $schema
            ->model($this->bankDetails())
            ->operation('edit')
            ->statePath('data');
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Coordonnées bancaires')
                    ->description('Coordonnées bancaires du salarié, affichées uniquement aux profils autorisés.')
                    ->columns(2)
                    ->schema([
                        TextInput::make('iban')
                            ->label('IBAN')
                            ->required()
                            ->maxLength(34)
                            ->regex(EmployeeValidator::IBAN_PATTERN)
                            ->disabled(fn (): bool => ! $this->canUpdateBankDetails()),
                        TextInput::make('bic')
                            ->label('BIC')
                            ->required()
                            ->maxLength(11)
                            ->regex(EmployeeValidator::BIC_PATTERN)
                            ->disabled(fn (): bool => ! $this->canUpdateBankDetails()),
                    ]),
            ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                $this->getFormContentComponent(),
            ]);
    }

    public function getFormContentComponent(): Component
    {
        return Form::make([EmbeddedSchema::make('form')])
            ->id('form')
            ->livewireSubmitHandler('save')
            ->footer([
                Actions::make($this->getFormActions())
                    ->alignment($this->getFormActionsAlignment())
                    ->sticky($this->areFormActionsSticky())
                    ->key('form-actions'),
            ]);
    }

    public function save(): void
    {
        $this->authorizeBankAccess();

        $actor = Auth::user();

        abort_unless($actor instanceof User && $this->canUpdateBankDetails(), 403);

        $data = $this->form->getState();

        app(UpdateEmployeeBankDetails::class)->execute($this->getRecord(), $data, $actor);

        $this->fillForm();

        Notification::make()
            ->success()
            ->title('Coordonnées bancaires enregistrées')
            ->send();
    }

    /**
     * @return array<int, Action>
     */
    protected function getFormActions(): array
    {
        if (! $this->canUpdateBankDetails()) {
            return [];
        }

        return [
            Action::make('save')
                ->label('Enregistrer')
                ->submit('save')
                ->authorize(fn (): bool => $this->canUpdateBankDetails()),
        ];
    }

    protected function fillForm(?EmployeeBankDetails $bankDetails = null): void
    {
        $bankDetails ??= $this->bankDetails();

        $this->form->fill([
            'iban' => $bankDetails->iban,
            'bic' => $bankDetails->bic,
        ]);
    }

    protected function recordSensitiveDataAccess(EmployeeBankDetails $bankDetails): void
    {
        $actor = Auth::user();

        abort_unless($actor instanceof User, 403);

        app(AuditLogger::class)->record(new AuditEventData(
            action: 'sensitive_data.accessed',
            actorType: AuditActorType::User,
            actorId: (int) $actor->getKey(),
            subjectType: EmployeeBankDetails::class,
            subjectId: (int) $bankDetails->getKey(),
            ipAddress: request()->ip(),
            properties: [
                'source' => 'web',
                'operation' => 'read',
            ],
        ));
    }

    protected function authorizeBankAccess(): void
    {
        abort_unless(static::canAccess(['record' => $this->getRecord()]), 403);
    }

    protected function canUpdateBankDetails(): bool
    {
        $user = Auth::user();

        return $user instanceof User
            && Gate::forUser($user)->allows('updateBankDetails', $this->getRecord());
    }

    protected function bankDetails(): EmployeeBankDetails
    {
        $employee = $this->getRecord();
        $bankDetails = $employee->bankDetails()->first();

        if ($bankDetails instanceof EmployeeBankDetails) {
            return $bankDetails;
        }

        $bankDetails = new EmployeeBankDetails;
        $bankDetails->employee_id = $employee->getKey();

        return $bankDetails;
    }
}
