<?php

namespace App\Shared\Audit\Contracts;

use App\Shared\Audit\Data\AuditPostDeployResult;

interface AuditPostDeployFilamentInspector
{
    /**
     * @return list<AuditPostDeployResult>
     */
    public function inspect(): array;
}
