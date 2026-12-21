<?php

namespace Tests\Unit\Engagement;

use App\Support\Engagement\AcceptedWorkPlacement;
use App\Support\Engagement\RequestedProject;
use App\Support\Requests\RequestStatus;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(AcceptedWorkPlacement::class)]
#[CoversClass(RequestedProject::class)]
final class AcceptedWorkPlacementTest extends TestCase
{
    /** @return iterable<string, array{AcceptedWorkPlacement, bool, RequestStatus|null, bool, RequestedProject|null}> */
    public static function placements(): iterable
    {
        $sent = RequestStatus::ProposalSent;
        $free = new RequestedProject('active', true, false);
        // expected, proposal names a project, request, agreement linked, the project the request is on
        yield 'no request' => [AcceptedWorkPlacement::ProposalScope, false, null, false, null];
        yield 'no request, agreement linked' => [AcceptedWorkPlacement::ProposalScope, false, null, true, null];
        yield 'the proposal names a project' => [AcceptedWorkPlacement::ProposalScope, true, $sent, false, null];
        yield 'the proposal names one and the agreement is linked' => [AcceptedWorkPlacement::ProposalScope, true, $sent, true, $free];
        yield 'new engagement' => [AcceptedWorkPlacement::NewProject, false, $sent, false, null];
        yield 'agreement linked' => [AcceptedWorkPlacement::LinkedAgreement, false, $sent, true, null];
        yield 'agreement linked, request on a billed project' => [AcceptedWorkPlacement::LinkedAgreement, false, $sent, true, new RequestedProject('active', true, true)];
        yield 'request on an unbilled project' => [AcceptedWorkPlacement::RequestProject, false, $sent, false, $free];
        yield 'request on a billed project' => [AcceptedWorkPlacement::ProposalScope, false, $sent, false, new RequestedProject('active', true, true)];
        yield 'request on an archived project' => [AcceptedWorkPlacement::ProposalScope, false, $sent, false, new RequestedProject('archived', true, false)];
        yield 'request on a completed project' => [AcceptedWorkPlacement::ProposalScope, false, $sent, false, new RequestedProject('completed', true, false)];
        yield 'request on a project hidden from the client' => [AcceptedWorkPlacement::ProposalScope, false, $sent, false, new RequestedProject('active', false, false)];
    }

    #[DataProvider('placements')]
    public function test_it_places_the_accepted_work(AcceptedWorkPlacement $expected, bool $names, ?RequestStatus $request, bool $linked, ?RequestedProject $project): void
    {
        $this->assertSame($expected, AcceptedWorkPlacement::decide($names, $request, $linked, $project));
    }

    public function test_only_a_finished_request_places_nothing(): void
    {
        foreach (RequestStatus::cases() as $status) {
            $finished = in_array($status, [RequestStatus::Closed, RequestStatus::Declined, RequestStatus::Withdrawn], true);
            $this->assertSame($finished ? AcceptedWorkPlacement::ProposalScope : AcceptedWorkPlacement::NewProject,
                AcceptedWorkPlacement::decide(false, $status, false, null), $status->value);
            $this->assertSame($finished ? AcceptedWorkPlacement::ProposalScope : AcceptedWorkPlacement::LinkedAgreement,
                AcceptedWorkPlacement::decide(false, $status, true, null), $status->value);
        }
    }
}
