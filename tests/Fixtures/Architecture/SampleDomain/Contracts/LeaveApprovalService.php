<?php

namespace Tests\Fixtures\Architecture\SampleDomain\Contracts;

interface LeaveApprovalService
{
    public function approve(int $leaveId, int $approverId): void;
}
