<?php

namespace App\Support\Filament\Auth;

use Filament\Auth\Pages\Login;
use Illuminate\Contracts\Auth\Authenticatable;

final class AuditLogin extends Login
{
    public const string PANEL_ACCESS_DENIED_ATTRIBUTE = 'audit.authentication.panel_access_denied';

    protected function isUserAllowedToAccessPanel(Authenticatable $user): bool
    {
        $allowed = parent::isUserAllowedToAccessPanel($user);

        if (app()->bound('request')) {
            request()->attributes->set(self::PANEL_ACCESS_DENIED_ATTRIBUTE, ! $allowed);
        }

        return $allowed;
    }
}
