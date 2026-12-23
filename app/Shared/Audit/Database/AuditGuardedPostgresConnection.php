<?php

namespace App\Shared\Audit\Database;

use Illuminate\Database\PostgresConnection;

final class AuditGuardedPostgresConnection extends PostgresConnection
{
    use GuardsAuditConnectionQueries;
}
