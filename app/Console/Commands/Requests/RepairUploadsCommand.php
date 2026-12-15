<?php

namespace App\Console\Commands\Requests;

use App\Console\Commands\MutationCommand;
use App\Services\Requests\Files\RequestFilesFeature;
use App\Services\Requests\Files\RequestUploadRepair;

/**
 * Abandons request file uploads nobody finished: pending or uploading for
 * longer than --hours (48 by default) after they were declared. Each one's
 * multipart upload is aborted, whatever reached storage removed, and the file
 * marked failed; then storage's own stale staging is swept. Previews by
 * default: without --apply it lists what it would abandon and touches neither
 * storage nor the database. While request files are off it does nothing.
 * Runs in process from the scheduler; there is no queue worker.
 */
final class RepairUploadsCommand extends MutationCommand
{
    protected $signature = 'svc:requests:repair-uploads
        {--hours=48 : Abandon uploads declared more than this many hours ago (1 to 720)}
        {--limit=500 : The most uploads one run abandons (1 to 5000)}';

    protected $description = 'Abandon request file uploads left unfinished and sweep their staged bytes';

    public function handle(RequestUploadRepair $repair): int
    {
        $apply = $this->applying();
        if (! RequestFilesFeature::enabled()) {
            return $this->report($apply, [], 0, 'Request files are switched off; nothing was considered.');
        }
        $hours = max(1, min(720, (int) $this->option('hours')));
        $limit = max(1, min(5000, (int) $this->option('limit')));
        $before = $repair->cutoff($hours);

        $abandoned = [];
        $after = 0;
        $page = min(200, $limit);
        do {
            $stale = $repair->stale($before, min($page, $limit - count($abandoned)), $after);
            $after = (int) ($stale->last()->id ?? $after);
            foreach ($stale as $file) {
                if (! $apply || $repair->abandon($file)) {
                    $abandoned[] = ['file_id' => $file->public_id, 'state' => $file->state];
                }
            }
        } while ($stale->isNotEmpty() && count($abandoned) < $limit);

        return $this->report($apply, $abandoned, $apply ? $repair->sweep($before) : 0, null);
    }

    /** @param list<array{file_id: string, state: string}> $abandoned */
    private function report(bool $apply, array $abandoned, int $swept, ?string $note): int
    {
        if ($this->option('format') === 'json') {
            $this->json(['dry_run' => ! $apply, 'executed' => $apply, 'note' => $note, 'abandoned' => $abandoned, 'swept' => $swept]);

            return self::SUCCESS;
        }

        $this->components->info(($apply ? 'Upload repair: ' : 'Upload repair preview (re-run with --apply to keep it): ')
            .count($abandoned).' upload(s) abandoned, '.$swept.' staged transfer(s) swept.');
        if ($note !== null) {
            $this->line('  '.$note);
        }
        foreach ($abandoned as $row) {
            $this->line(sprintf('  %s  was %s', $row['file_id'], $row['state']));
        }

        return self::SUCCESS;
    }
}
