<?php

namespace App\Shared\Audit\Alerts;

use App\Models\User;
use App\Shared\Authorization\Enums\SystemRole;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Throwable;

final class AuditAlertRecipientResolver
{
    /**
     * @return list<string>
     */
    public function resolve(): array
    {
        return $this->resolveDetails()['recipients'];
    }

    /**
     * @return array{recipients: list<string>, database_available: bool, source: string}
     */
    public function resolveDetails(bool $logFailure = true): array
    {
        $databaseAvailable = true;

        try {
            $administrators = $this->technicalAdminRecipients();
        } catch (Throwable $exception) {
            $databaseAvailable = false;

            if ($logFailure) {
                Log::warning('audit_alert_recipient_resolution_unavailable', [
                    'exception_class' => $exception::class,
                ]);
            }

            $administrators = [];
        }

        if ($administrators !== []) {
            return [
                'recipients' => $administrators,
                'database_available' => true,
                'source' => 'technical_admin',
            ];
        }

        $fallback = $this->fallbackRecipients();

        return [
            'recipients' => $fallback,
            'database_available' => $databaseAvailable,
            'source' => $fallback === [] ? 'none' : 'fallback',
        ];
    }

    /**
     * @return list<string>
     */
    public function technicalAdminRecipients(): array
    {
        $roleCode = SystemRole::TechnicalAdmin->value;

        $emails = User::query()
            ->whereHas('role', function (Builder $query) use ($roleCode): void {
                $query->where('code', $roleCode);
            })
            ->whereNotNull('email')
            ->orderBy('id')
            ->pluck('email')
            ->all();

        return $this->normalizeEmails($emails);
    }

    /**
     * @return list<string>
     */
    public function fallbackRecipients(): array
    {
        $configured = config('audit.alerts.fallback_recipients', []);

        if (is_string($configured)) {
            $configured = explode(',', $configured);
        }

        if (! is_array($configured)) {
            return [];
        }

        return $this->normalizeEmails($configured);
    }

    /**
     * @param  iterable<mixed>  $emails
     * @return list<string>
     */
    private function normalizeEmails(iterable $emails): array
    {
        $normalized = [];

        foreach ($emails as $email) {
            if (! is_string($email)) {
                continue;
            }

            $email = trim($email);

            if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                continue;
            }

            $normalized[strtolower($email)] = strtolower($email);
        }

        return array_values($normalized);
    }
}
