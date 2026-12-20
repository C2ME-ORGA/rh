<?php

namespace App\Domains\Employees\Services;

use Illuminate\Support\Facades\DB;
use LogicException;
use RuntimeException;

final class EmployeeNumberGenerator
{
    public const int SEQUENCE_ID = 1;

    public const int MINIMUM_DIGITS = 4;

    /**
     * Reserve the next employee number.
     *
     * This method must be called inside the same database transaction as the
     * employee creation. The sequence row is locked with lockForUpdate() on
     * engines that support row locking (MySQL/MariaDB).
     */
    public function next(): string
    {
        if (DB::connection()->transactionLevel() < 1) {
            throw new LogicException('Le matricule doit être généré dans une transaction de base de données active.');
        }

        $sequence = DB::table('employee_number_sequences')
            ->where('id', self::SEQUENCE_ID)
            ->lockForUpdate()
            ->first(['last_number']);

        if ($sequence === null) {
            throw new RuntimeException('La séquence des matricules salariés n’est pas initialisée.');
        }

        $nextNumber = ((int) $sequence->last_number) + 1;

        DB::table('employee_number_sequences')
            ->where('id', self::SEQUENCE_ID)
            ->update([
                'last_number' => $nextNumber,
                'updated_at' => now(),
            ]);

        return str_pad((string) $nextNumber, self::MINIMUM_DIGITS, '0', STR_PAD_LEFT);
    }
}
