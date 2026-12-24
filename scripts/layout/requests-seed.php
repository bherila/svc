<?php

use App\Models\ClientAgreement;
use App\Models\ClientCompany;
use App\Models\ClientProject;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Engagement\ProposalWorkflow;
use App\Services\Requests\Files\DeclaredBatch;
use App\Services\Requests\Files\RequestFileAudience;
use App\Services\Requests\Files\RequestFileUploads;
use App\Services\Requests\RequestActor;
use App\Services\Requests\RequestDetails;
use App\Services\Requests\RequestParticipants;
use App\Services\Requests\RequestProposals;
use App\Services\Requests\RequestWorkflow;
use App\Services\SharedProjects\SharedProjectParticipations;
use App\Support\AgentApi\AgentApiVersion;
use App\Support\Requests\RequestBudgetBand;
use App\Support\Requests\RequestKind;
use App\Support\Requests\RequestPriority;
use App\Support\Requests\RequestSide;
use App\Support\Requests\RequestTransition;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;

// Synthetic, deliberately oversized fixtures for scripts/check-requests-layout.mjs.
// Every name and address is made up; the database is a disposable SQLite file.
if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('Synthetic request fixtures require CLI.');
}
$runtime = getenv('SVC_LAYOUT_RUNTIME');
$app = require __DIR__.'/bootstrap.php';
if (! is_string($runtime) || filesize($runtime.'/database.sqlite') !== 0) {
    throw new RuntimeException('An empty disposable SQLite database is required.');
}
Artisan::call('migrate', ['--force' => true]);

$owner = User::factory()->create(['name' => str_repeat('SyntheticOperator', 8), 'email' => 'requests-layout@synthetic.test']);
$workspace = Workspace::query()->create(['name' => str_repeat('SyntheticStudio', 8), 'slug' => 'synthetic-requests-layout']);
$workspace->memberships()->create(['user_id' => $owner->id, 'role' => 'owner']);
$company = ClientCompany::query()->create(['workspace_id' => $workspace->id, 'name' => str_repeat('SyntheticClient', 10), 'slug' => 'synthetic-requests-company']);
$project = ClientProject::query()->create(['workspace_id' => $workspace->id, 'client_company_id' => $company->id,
    'name' => str_repeat('SyntheticProject', 10), 'is_visible_to_client' => true]);
$hourlyProject = ClientProject::query()->create(['workspace_id' => $workspace->id, 'client_company_id' => $company->id,
    'name' => str_repeat('SyntheticHourlyProject', 8), 'is_visible_to_client' => true]);
// Terms the approve dialog reads back: a retainer on the main project, hourly on the other.
foreach ([
    [$project, str_repeat('SyntheticRetainerAgreement', 6), ['retainer_minutes' => 600, 'retainer_amount' => 150000, 'hourly_rate_amount' => 15000, 'billing_cadence' => 'monthly']],
    [$hourlyProject, str_repeat('SyntheticHourlyAgreement', 6), ['hourly_rate_amount' => 15000]],
] as [$billed, $title, $terms]) {
    ClientAgreement::query()->create(['workspace_id' => $workspace->id, 'client_company_id' => $company->id, 'client_project_id' => $billed->id,
        'title' => $title, 'status' => 'active', 'currency' => 'USD', 'starts_on' => CarbonImmutable::today()->startOfMonth()->toDateString(), ...$terms]);
}
$contact = User::factory()->create(['name' => str_repeat('SyntheticContact', 8), 'email' => 'requests-layout-portal@synthetic.test']);
$company->portalUsers()->attach($contact->id, ['role' => 'viewer', 'access_scope' => 'company']);

$workflow = app(RequestWorkflow::class);
$client = RequestActor::client($contact);
$operator = RequestActor::workspace($owner);
$longBody = 'Synthetic request body.'."\n\n".str_repeat('SyntheticUnbrokenBody', 80)."\n\n".str_repeat('A synthetic sentence that wraps normally. ', 30);

$requests = [];
foreach (RequestKind::cases() as $index => $kind) {
    $requests[] = $workflow->submit($company, $index % 2 === 0 ? $client : $operator, new RequestDetails(
        $kind,
        match ($index) {
            0 => str_repeat('SyntheticUnbrokenRequestTitle', 12),
            3 => str_repeat('SyntheticUnbrokenProposalTitle', 10),
            default => null,
        } ?? 'Synthetic '.$kind->label().' request '.($index + 1),
        $longBody,
        $index === 1 ? RequestPriority::Urgent : RequestPriority::Normal,
        $index % 3 === 0 ? $project : null,
        CarbonImmutable::parse('2027-02-26'),
        $index === 0 ? RequestBudgetBand::cases()[1] : null,
    ));
}

$main = $requests[0];
$move = function (RequestTransition $transition, ?string $message = null) use ($workflow, $operator, $client, &$main): void {
    $main->refresh();
    $main = $workflow->transition($main, $transition->side()->name === 'Client' ? $client : $operator, $transition, $main->lock_version, $message);
};
$move(RequestTransition::Review);
$workflow->comment($main->refresh(), $operator, 'Synthetic internal note.'."\n".str_repeat('SyntheticInternalNote', 40), true);
$move(RequestTransition::Ask, 'Synthetic question for the client. '.str_repeat('SyntheticQuestion', 40));
$workflow->comment($main->refresh(), $client, 'Synthetic answer from the client. '.str_repeat('SyntheticAnswer', 40), false);
for ($index = 1; $index <= 12; $index++) {
    $workflow->comment($main->refresh(), $index % 2 === 0 ? $client : $operator, 'Synthetic reply '.$index.' '.str_repeat('Synthetic words wrap. ', 12), false);
}

// A second request waiting on the client, so the portal's "Waiting on you" has cards.
$waiting = $requests[2]->refresh();
$waiting = $workflow->transition($waiting, $operator, RequestTransition::Ask, $waiting->lock_version, 'Synthetic: which staging address should we use?');

// A request with a proposal sent from it, so both sides show the proposal card.
$proposed = $requests[3]->refresh();
$proposed = $workflow->transition($proposed, $operator, RequestTransition::Review, $proposed->lock_version, null);
$proposal = app(RequestProposals::class)->draft($owner, $proposed, RequestSide::Workspace, [
    'expected_version' => AgentApiVersion::for($proposed),
    'project' => $hourlyProject->public_id,
    'hourly_rate_amount' => 900000000000,
    'valid_until' => CarbonImmutable::today()->addDays(30)->toDateString(),
    'items' => [
        ['description' => str_repeat('SyntheticUnbrokenLineItem', 10), 'quantity' => 1, 'unit_amount' => 1200000, 'cadence' => 'one_time'],
        ['description' => 'Synthetic monthly support after launch', 'quantity' => 1, 'unit_amount' => 90000, 'cadence' => 'monthly'],
        // Every other cadence, one at the largest amount an item takes, so each total has to fit.
        ['description' => 'Synthetic quarterly review', 'quantity' => 1.5, 'unit_amount' => 30000, 'cadence' => 'quarterly'],
        ['description' => 'Synthetic half-yearly audit', 'quantity' => 1, 'unit_amount' => 125000, 'cadence' => 'semi_annual'],
        ['description' => 'Synthetic licence', 'quantity' => 10000, 'unit_amount' => 900000000000, 'cadence' => 'annual'],
    ],
]);
app(ProposalWorkflow::class)->send($proposal, $owner);

// Uploads each side left unfinished, so both pages of the main request offer to resume them:
// a large file, a small one and a folder, under names with nowhere to break.
foreach ([[$owner, RequestFileAudience::Operator], [$contact, RequestFileAudience::Portal]] as [$uploader, $audience]) {
    foreach ([
        [null, [str_repeat('SyntheticUnbrokenVideoName', 8).'.mov' => 3000000000]],
        [null, ['synthetic-notes.txt' => 1200]],
        [str_repeat('SyntheticFolder', 10), [str_repeat('SyntheticFolder', 10).'/index.html' => 4000, str_repeat('SyntheticFolder', 10).'/'.str_repeat('SyntheticUnbrokenAsset', 9).'.png' => 90000]],
    ] as [$rootName, $files]) {
        app(RequestFileUploads::class)->declare($uploader, $main->refresh(), $audience, DeclaredBatch::fromInput(['root_name' => $rootName,
            'files' => array_map(static fn (string $path, int $bytes): array => ['relative_path' => $path, 'bytes' => $bytes], array_keys($files), $files)]));
    }
}

// Another whose proposal the client turned down, with the longest reason they can give.
$turnedDown = $requests[4]->refresh();
$turnedDown = $workflow->transition($turnedDown, $operator, RequestTransition::Review, $turnedDown->lock_version, null);
$declined = app(RequestProposals::class)->draft($owner, $turnedDown, RequestSide::Workspace, [
    'expected_version' => AgentApiVersion::for($turnedDown),
    'valid_until' => CarbonImmutable::today()->addDays(30)->toDateString(),
    'items' => [['description' => 'Synthetic fixed price', 'quantity' => 1, 'unit_amount' => 250000, 'cadence' => 'one_time']],
]);
app(ProposalWorkflow::class)->send($declined, $owner);
app(ProposalWorkflow::class)->decline($declined, $contact, RequestSide::Client, mb_substr("Synthetic reason that wraps.\n".str_repeat('SyntheticUnbrokenReason', 50), 0, 1000));

// A partner taking part in the main request's project, given that request: the team's page shows who
// has access, and the partner reads it from their own workspace.
$partner = User::factory()->create(['name' => str_repeat('SyntheticPartner', 8), 'email' => 'requests-layout-partner@synthetic.test']);
$partnerWorkspace = Workspace::query()->create(['name' => str_repeat('SyntheticPartnerStudio', 6), 'slug' => 'synthetic-requests-partner']);
$partnerWorkspace->memberships()->create(['user_id' => $partner->id, 'role' => 'owner']);
$sharing = app(SharedProjectParticipations::class);
$sharing->accept($partner, $sharing->invite($owner, $workspace, $project->public_id, $partner->email)->public_id, $partnerWorkspace);
$access = app(RequestParticipants::class);
$access->grant($owner, $workspace, $main, $partnerWorkspace->public_id, $partner->public_id);
$access->grant($owner, $workspace, $main, $partnerWorkspace->public_id, null);
$workflow->comment($main->refresh(), RequestActor::subcontractor($partner, $partnerWorkspace), 'Synthetic reply from the partner. '.str_repeat('SyntheticPartnerReply', 30), false);

file_put_contents($runtime.'/fixture.json', json_encode([
    'user_id' => $owner->id,
    'portal_user_id' => $contact->id,
    'partner_user_id' => $partner->id,
    'partner_root' => '/workspaces/'.$partnerWorkspace->public_id.'/',
    'shared_project' => route('shared-projects.show', [$partnerWorkspace, $project->public_id], absolute: false),
    'shared_project_older' => route('shared-projects.show', [$partnerWorkspace, $project->public_id, 'requests_before' => 99999999], absolute: false),
    'shared_request' => route('shared-projects.requests.show', [$partnerWorkspace, $project->public_id, $main->public_id], absolute: false),
    'workspace_index' => route('requests.workspace.index', [$workspace], absolute: false),
    'workspace_filtered' => route('requests.workspace.index', [$workspace, 'client' => $company->public_id, 'priority' => 'normal', 'assignee' => 'unassigned'], absolute: false),
    'client_index' => route('requests.client.index', [$workspace, $company], absolute: false),
    'operator_show' => route('requests.show', [$workspace, $company, $main], absolute: false),
    'portal_index' => route('portal.requests.index', [$company], absolute: false),
    'portal_create' => route('portal.requests.create', [$company], absolute: false),
    'portal_show' => route('portal.requests.show', [$company, $main], absolute: false),
    'operator_proposal' => route('requests.show', [$workspace, $company, $proposed], absolute: false),
    // Where scripts/layout/request-resume.mjs interrupts and resumes a real upload.
    'portal_resume' => route('portal.requests.show', [$company, end($requests)], absolute: false),
    'resume_uploads' => route('agent-api.v1.requests.uploads.store', [$workspace, end($requests)], absolute: false),
    'portal_proposal' => route('portal.requests.show', [$company, $proposed], absolute: false),
    // What that proposal comes to for each cadence, and the one figure no screen may show.
    'mixed_amounts' => ['$12,000.00', '$900.00', '$450.00', '$1,250.00', '$90,000,000,000,000.00'],
    'mixed_sum' => '$90,000,000,014,600.00',
    'operator_declined' => route('requests.show', [$workspace, $company, $turnedDown], absolute: false),
    'operator_proposal_page' => route('clients.proposal', [$workspace, $company, $proposal], absolute: false),
    'operator_declined_page' => route('clients.proposal', [$workspace, $company, $declined], absolute: false),
    'client_agreements' => route('clients.agreements', [$workspace, $company], absolute: false),
    'portal_proposal_page' => route('portal.proposal', [$company, $proposal], absolute: false),
    'portal_declined_page' => route('portal.proposal', [$company, $declined], absolute: false),
], JSON_THROW_ON_ERROR));
