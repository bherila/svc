<?php

use App\Models\ClientCompany;
use App\Models\ClientProject;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Requests\RequestActor;
use App\Services\Requests\RequestDetails;
use App\Services\Requests\RequestWorkflow;
use App\Support\Requests\RequestBudgetBand;
use App\Support\Requests\RequestKind;
use App\Support\Requests\RequestPriority;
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
        $index === 0 ? str_repeat('SyntheticUnbrokenRequestTitle', 12) : 'Synthetic '.$kind->label().' request '.($index + 1),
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

file_put_contents($runtime.'/fixture.json', json_encode([
    'user_id' => $owner->id,
    'portal_user_id' => $contact->id,
    'workspace_index' => route('requests.workspace.index', [$workspace], absolute: false),
    'client_index' => route('requests.client.index', [$workspace, $company], absolute: false),
    'operator_show' => route('requests.show', [$workspace, $company, $main], absolute: false),
    'portal_index' => route('portal.requests.index', [$company], absolute: false),
    'portal_create' => route('portal.requests.create', [$company], absolute: false),
    'portal_show' => route('portal.requests.show', [$company, $main], absolute: false),
], JSON_THROW_ON_ERROR));
