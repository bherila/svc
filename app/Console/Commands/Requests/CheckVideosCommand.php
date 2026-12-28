<?php

namespace App\Console\Commands\Requests;

use App\Console\Commands\MutationCommand;
use App\Services\Requests\Files\Videos\RequestVideoFeature;
use App\Services\Requests\Files\Videos\RequestVideos;
use Throwable;

/**
 * Asks the transcoder's bucket about request videos whose streaming rendition
 * is not known yet, least recently asked first, and records what it finds.
 * Previews by default: without --apply it lists what it would ask about and
 * touches neither storage nor the database. While video is off it does nothing.
 * Runs in process from the scheduler; there is no queue worker.
 */
final class CheckVideosCommand extends MutationCommand
{
    protected $signature = 'svc:requests:check-videos
        {--limit=200 : The most videos one run asks about (1 to 1000)}';

    protected $description = 'Find request videos whose streaming rendition has been made';

    public function handle(): int
    {
        $apply = $this->applying();
        if (! RequestVideoFeature::enabled()) {
            return $this->report($apply, [], 'Streaming video is switched off; nothing was considered.');
        }
        // Not injected: with video off there is no output bucket to build it from.
        $videos = app(RequestVideos::class);
        $rows = [];
        foreach ($videos->waiting(max(1, min(1000, /** @infection-ignore-all Equivalent: `waiting()` takes an int and converts it all the same. */ (int) $this->option('limit')))) as $file) {
            try {
                $rows[] = ['file_id' => $file->public_id, 'state' => $apply ? $videos->check($file)->value : 'waiting'];
            } catch (Throwable $fault) {
                // Storage is not answering, so the rest would only fail the same way: the next run asks again.
                report($fault);

                return $this->report($apply, $rows, 'Storage could not be read; the rest is left for the next run.', self::FAILURE);
            }
        }

        return $this->report($apply, $rows, null);
    }

    /** @param list<array{file_id: string, state: string}> $rows */
    private function report(bool $apply, array $rows, ?string $note, int $status = self::SUCCESS): int
    {
        if ($this->option('format') === 'json') {
            $this->json(['dry_run' => ! $apply, 'executed' => $apply, 'note' => $note, 'videos' => $rows]);

            return $status;
        }
        $this->components->info(($apply ? 'Video check: ' : 'Video check preview (re-run with --apply to ask storage): ').count($rows).' video(s).');
        if ($note !== null) {
            $this->line('  '.$note);
        }
        foreach ($rows as $row) {
            $this->line(sprintf('  %s  %s', $row['file_id'], $row['state']));
        }

        return $status;
    }
}
