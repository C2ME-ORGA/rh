<?php

namespace App\Shared\Audit\Database;

use Illuminate\Database\SQLiteConnection;

final class AuditGuardedSqliteConnection extends SQLiteConnection
{
    use GuardsAuditConnectionQueries;
}
