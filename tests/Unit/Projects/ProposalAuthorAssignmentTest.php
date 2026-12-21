<?php

namespace Tests\Unit\Projects;

use App\Services\WorkspaceProjectMutationAction;
use App\Support\Access\StaffRole;
use App\Support\AgentApi\ProjectRole;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(WorkspaceProjectMutationAction::class)]
final class ProposalAuthorAssignmentTest extends TestCase
{
    public function test_only_a_plain_member_needs_an_assignment_to_hold_the_project_they_proposed(): void
    {
        $this->assertSame(ProjectRole::Owner, WorkspaceProjectMutationAction::authorAssignment(StaffRole::Member));
        // They hold every project already.
        $this->assertNull(WorkspaceProjectMutationAction::authorAssignment(StaffRole::Owner));
        $this->assertNull(WorkspaceProjectMutationAction::authorAssignment(StaffRole::Admin));
        // No longer on the team.
        $this->assertNull(WorkspaceProjectMutationAction::authorAssignment(null));
    }
}
