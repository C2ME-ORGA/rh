<?php

namespace App\Shared\Authorization\Enums;

enum SystemRole: string
{
    case TechnicalAdmin = 'technical_admin';
    case Management = 'management';
    case Employee = 'employee';

    public function label(): string
    {
        return match ($this) {
            self::TechnicalAdmin => 'Administrateur technique',
            self::Management => 'Direction',
            self::Employee => 'Salarié',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::TechnicalAdmin => 'Profil technique chargé de la gestion des habilitations.',
            self::Management => 'Profil de direction chargé de la gestion administrative des salariés.',
            self::Employee => 'Profil du salarié limité à son espace personnel.',
        };
    }
}
