<?php

namespace App\Shared\Audit\Database;

use Illuminate\Database\SqlServerConnection;

final class AuditGuardedSqlServerConnection extends SqlServerConnection
{
    use GuardsAuditConnectionQueries;
}
