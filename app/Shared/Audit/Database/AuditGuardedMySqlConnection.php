<?php

namespace App\Shared\Audit\Database;

use Illuminate\Database\MySqlConnection;

final class AuditGuardedMySqlConnection extends MySqlConnection
{
    use GuardsAuditConnectionQueries;
}
