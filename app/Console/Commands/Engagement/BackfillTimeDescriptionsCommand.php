<?php

namespace App\Console\Commands\Engagement;

use App\Console\Commands\MutationCommand;
use App\Models\ClientProject;
use App\Models\User;
use App\Services\Engagement\TimeDescriptionBackfill;
use DomainException;

final class BackfillTimeDescriptionsCommand extends MutationCommand
{
    protected $signature = 'svc:engagement:backfill-time-descriptions
        {workspace : Workspace public UUID}
        {project : Project public UUID}
        {--actor= : Workspace owner/admin public UUID (required)}
        {--reason= : Reason for explicitly publishing the internal descriptions (required)}
        {--expected-plan= : Plan hash from the preview, required with --apply}';

    protected $description = 'Preview or explicitly publish missing client descriptions on approved billable time without changing approval or invoices';

    public function handle(TimeDescriptionBackfill $backfill): int
    {
        $workspace = $this->workspaceByPublicId((string) $this->argument('workspace'));
        $project = $workspace === null ? null : ClientProject::query()->where('workspace_id', $workspace->id)->where('public_id', (string) $this->argument('project'))->first();
        $actor = User::query()->where('public_id', (string) $this->option('actor'))->first();
        if ($workspace === null || $project === null || $actor === null) {
            $this->error('Workspace, project or actor not found.');

            return self::FAILURE;
        }
        $expected = $this->option('expected-plan');
        try {
            $result = $backfill->run($workspace, $project, $actor, (string) $this->option('reason'), $this->applying(), is_string($expected) ? $expected : null);
        } catch (DomainException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
        if ($this->option('format') === 'json') {
            $this->json($result);
        } else {
            $this->info(($result['dry_run'] ? 'Preview: ' : 'Applied: ').$result['changed'].' entries.');
            $this->line('Plan: '.$result['plan']);
            $this->line('Invoice snapshots are unchanged. Regenerate affected drafts separately.');
        }

        return self::SUCCESS;
    }
}
