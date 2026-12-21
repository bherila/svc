<?php

use App\Models\ClientCompany;
use App\Models\ClientProposal;
use App\Models\ClientRequest;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Access\WorkspaceAccess;
use App\Services\Engagement\ProposalMutationAction;
use App\Services\WorkspaceProjectMutationAction;
use App\Support\Access\AccessMutationContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$decoded = base64_decode((string) ($argv[1] ?? ''), true);
if ($decoded === false) {
    exit(2);
}
$input = json_decode($decoded, true, flags: JSON_THROW_ON_ERROR);
if (! $app->environment('testing') || ! str_starts_with($input['connection']['database'], 'svc_probe_')) {
    exit(2);
}
$barrierPrefix = sys_get_temp_dir().DIRECTORY_SEPARATOR.'svc-engagement-race-';
foreach (['paused', 'release'] as $key) {
    if ($input[$key] !== null && (! is_string($input[$key]) || ! str_starts_with($input[$key], $barrierPrefix))) {
        exit(2);
    }
}
config(['database.connections.engagement_race' => $input['connection'], 'database.default' => 'engagement_race']);
DB::purge('engagement_race');

$hold = static function () use ($input): void {
    if (! touch($input['paused'])) {
        exit(3);
    }
    $deadline = microtime(true) + 20;
    while (! is_file($input['release']) && microtime(true) < $deadline) {
        usleep(10_000);
    }
    if (! is_file($input['release'])) {
        exit(3);
    }
};

$workspace = Workspace::query()->findOrFail((int) $input['workspace']);
$owner = User::query()->findOrFail((int) $input['owner']);
$act = static fn (): mixed => match ($input['act']) {
    'accept' => app(ProposalMutationAction::class)->accept($owner, $workspace,
        ClientProposal::query()->where('workspace_id', $workspace->id)->findOrFail((int) $input['proposal']), 'Synthetic Signer', null),
    'create' => app(WorkspaceProjectMutationAction::class)->create($owner, $workspace,
        ClientCompany::query()->where('workspace_id', $workspace->id)->findOrFail((int) $input['company']), ['name' => $input['name']]),
    // A project made for the request, and the request put on it.
    'move' => ClientRequest::query()->where('workspace_id', $workspace->id)->where('client_proposal_id', (int) $input['proposal'])->update([
        'client_project_id' => app(WorkspaceProjectMutationAction::class)->create($owner, $workspace,
            ClientCompany::query()->where('workspace_id', $workspace->id)->findOrFail((int) $input['company']), ['name' => 'Synthetic moved'])->id,
    ]),
    'remove' => app(WorkspaceAccess::class)->removeStaff(AccessMutationContext::user($owner), $workspace, User::query()->findOrFail((int) $input['author'])),
    default => throw new LogicException('Unknown act.'),
};

// Held with its new project written and every acceptance lock taken.
if ($input['hold'] === 'project') {
    $held = false;
    Event::listen(static function (QueryExecuted $query) use ($hold, &$held): void {
        if (! $held && preg_match('/^insert into .client_projects./i', $query->sql) === 1) {
            $held = true;
            $hold();
        }
    });
}

try {
    if ($input['hold'] === 'snapshot') {
        // As the agent API's executor does: an outer transaction whose
        // ordinary read fixes the snapshot before acceptance takes any lock.
        DB::transaction(static function () use ($workspace, $hold, $act): void {
            DB::table('client_projects')->where('workspace_id', $workspace->id)->count();
            $hold();
            $act();
        });
    } else {
        $act();
    }
    echo json_encode(['refusal' => null], JSON_THROW_ON_ERROR)."\n";
} catch (Throwable $exception) {
    echo json_encode(['refusal' => $exception::class, 'message' => $exception->getMessage()], JSON_THROW_ON_ERROR)."\n";
}
