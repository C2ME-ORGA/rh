<?php

namespace Tests\Fixtures\Architecture\SampleDomain\Services;

use Tests\Fixtures\Architecture\SampleDomain\Contracts\LeaveApprovalService;

final class DefaultLeaveApprovalService implements LeaveApprovalService
{
    /**
     * @var list<array{leaveId: int, approverId: int}>
     */
    public array $approvals = [];

    public function approve(int $leaveId, int $approverId): void
    {
        $this->approvals[] = [
            'leaveId' => $leaveId,
            'approverId' => $approverId,
        ];
    }
}
