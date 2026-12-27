<?php

namespace App\Shared\Audit\Database;

use Illuminate\Database\MariaDbConnection;

final class AuditGuardedMariaDbConnection extends MariaDbConnection
{
    use GuardsAuditConnectionQueries;
}
