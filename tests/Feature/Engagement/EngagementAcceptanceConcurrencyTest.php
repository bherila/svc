<?php

namespace Tests\Feature\Engagement;

use App\Models\ClientAgreement;
use App\Models\ClientProject;
use App\Models\ClientProjectMembership;
use App\Models\ClientProposal;
use App\Services\Engagement\ProposalWorkflow;
use App\Services\Requests\RequestActor;
use App\Services\Requests\RequestWorkflow;
use App\Support\Engagement\AgreementsChanged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Concerns\BuildsClientRequests;
use Tests\Concerns\UsesAProbeDatabase;
use Tests\TestCase;

/**
 * Accepting a client request's new engagement while something else commits, in
 * separate processes (#800).
 *
 * The first worker accepts and is held; the second acts meanwhile; then the
 * first is let go. Held at its new project, the first has every acceptance
 * lock, so a second acceptance waits and finds the proposal accepted. Held
 * inside a caller's transaction that has already read - the agent API's
 * executor - its snapshot predates whatever the second commits, so the
 * project's name and the author's membership are decided from locking reads or
 * they are decided wrongly.
 */
final class EngagementAcceptanceConcurrencyTest extends TestCase
{
    use BuildsClientRequests;
    use UsesAProbeDatabase;

    private const string TITLE = 'Synthetic raced engagement';

    /** How long the second worker is given to finish while the first is held. */
    private const float SECOND_SECONDS = 3.0;

    /** @return iterable<string, array{string, string, list<string>, bool, class-string|null}> */
    public static function races(): iterable
    {
        yield 'a second acceptance waits for the first' => ['project', 'accept', [self::TITLE], true, null];
        // Refused, retryably, before it writes anything (#718).
        yield 'an acceptance whose snapshot predates another' => ['snapshot', 'accept', [self::TITLE], true, AgreementsChanged::class];
        yield 'a project of the same name made by hand' => ['snapshot', 'create', [self::TITLE, self::TITLE.' (2)'], true, null];
        // The snapshot sees neither the project nor the request on it.
        yield 'the request put on a new project' => ['snapshot', 'move', ['Synthetic moved'], false, null];
        yield 'the author removed from the workspace' => ['snapshot', 'remove', [self::TITLE], false, null];
    }

    /**
     * @param  list<string>  $names  the projects there must be beyond the client's first
     * @param  class-string|null  $refusal  what the held acceptance is refused with, if anything
     */
    #[DataProvider('races')]
    public function test_a_raced_acceptance_creates_exactly_one_project(string $hold, string $act, array $names, bool $authorHolds, ?string $refusal): void
    {
        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Snapshot timing across sessions is exercised in the MariaDB lane.');
        }

        $this->bootProbeDatabase('engagement_race');
        Artisan::call('migrate', ['--database' => 'engagement_race', '--force' => true]);
        $original = DB::getDefaultConnection();
        DB::setDefaultConnection('engagement_race');
        Schema::clearResolvedInstance('db.schema');
        $processes = [];
        $barrier = sys_get_temp_dir().'/svc-engagement-race-'.Str::lower(Str::random(16));
        $paths = ['paused' => $barrier.'-paused', 'release' => $barrier.'-release'];
        try {
            [$workspace, $owner, $company, $existing] = $this->requestWorld('race');
            $author = $this->requestMember($workspace, null, suffix: 'race-author');
            $request = $this->submitRequest($company, $owner, client: false);
            $proposals = app(ProposalWorkflow::class);
            $proposal = app(RequestWorkflow::class)->draftProposal($request, RequestActor::workspace($author), $request->lock_version,
                fn (): ClientProposal => $proposals->create($workspace, $company, null, $author, [
                    'title' => self::TITLE, 'currency' => 'USD',
                    'items' => [['description' => 'Synthetic build', 'quantity' => 1, 'unit_amount' => 1000, 'cadence' => 'one_time']],
                ]));
            $proposals->send($proposal, $author);

            $facts = ['workspace' => $workspace->id, 'owner' => $owner->id, 'author' => $author->id, 'company' => $company->id, 'proposal' => $proposal->id, 'name' => self::TITLE];
            $first = $this->worker($facts + ['act' => 'accept', 'hold' => $hold] + $paths);
            $second = $this->worker($facts + ['act' => $act, 'hold' => null, 'paused' => null, 'release' => null]);
            $processes = [$first, $second];
            $first->start();
            $this->awaitFile($first, $paths['paused']);
            $second->start();
            $deadline = microtime(true) + self::SECOND_SECONDS;
            while ($second->isRunning() && microtime(true) < $deadline) {
                usleep(10_000);
            }
            $this->assertSame($hold === 'project', $second->isRunning(), 'The second worker waits only for a held acceptance. '.$second->getOutput());
            $this->assertTrue(touch($paths['release']), 'Could not release the held acceptance.');
            $first->wait();
            $second->wait();
            $results = [$this->workerResult($first), $this->workerResult($second)];
            $context = json_encode($results, JSON_THROW_ON_ERROR);

            DB::purge('engagement_race');
            $this->assertSame([$refusal, null], array_column($results, 'refusal'), $context);
            $created = ClientProject::query()->where('client_company_id', $company->id)->whereKeyNot($existing->id)->orderBy('id')->get();
            $this->assertSame($names, $created->pluck('name')->all(), $context);
            $project = $created->last();
            $this->assertSame($project?->id, ClientAgreement::query()->sole()->client_project_id);
            $this->assertSame($project?->id, $request->refresh()->client_project_id);
            $this->assertSame($authorHolds ? [[$project?->id, $author->id]] : [], ClientProjectMembership::query()->get()
                ->map(static fn (ClientProjectMembership $held): array => [$held->client_project_id, $held->user_id])->all());
        } finally {
            foreach ($processes as $process) {
                $process->stop(0);
            }
            foreach ($paths as $path) {
                @unlink($path);
            }
            DB::setDefaultConnection($original);
            Schema::clearResolvedInstance('db.schema');
        }
    }

    /** @param array<string, mixed> $input */
    private function worker(array $input): Process
    {
        return new Process(
            [PHP_BINARY, base_path('tests/Fixtures/Engagement/engagement-acceptance-race-worker.php'),
                base64_encode(json_encode(['connection' => config('database.connections.'.DB::getDefaultConnection())] + $input, JSON_THROW_ON_ERROR))],
            base_path(),
            ['APP_ENV' => 'testing', 'LOG_CHANNEL' => 'null', 'MAIL_MAILER' => 'array'],
            null,
            60,
        );
    }

    private function awaitFile(Process $process, string $path): void
    {
        $deadline = microtime(true) + 15;
        while (! is_file($path) && $process->isRunning() && microtime(true) < $deadline) {
            usleep(10_000);
        }

        $this->assertFileExists($path, $process->getOutput().$process->getErrorOutput());
    }

    /** @return array<string, mixed> */
    private function workerResult(Process $process): array
    {
        $this->assertTrue($process->isSuccessful(), $process->getOutput().$process->getErrorOutput());
        $lines = explode("\n", trim($process->getOutput()));

        return json_decode(end($lines), true, flags: JSON_THROW_ON_ERROR);
    }
}
