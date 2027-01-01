<?php

namespace App\Shared\Storage\Enums;

enum IntegrityStatus: string
{
    case Valid = 'valid';
    case Mismatch = 'mismatch';
}
