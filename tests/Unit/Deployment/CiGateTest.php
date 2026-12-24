<?php

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/** Runs the shared CI check against fixed GitHub API answers. */
final class CiGateTest extends TestCase
{
    /** @param array<string, mixed> $fixture */
    private function gate(array $fixture = []): Process
    {
        $source = <<<'JS'
import {pathToFileURL} from 'node:url';
const {verifySource} = await import(pathToFileURL(process.argv[1]));
const fixture = JSON.parse(process.argv[2]);
const request = {repository:'example/application', sha:'a'.repeat(40), gateName:'Run Tests', currentMain:true, ...fixture.request};
const get = async (path) => {
    if (path.endsWith('/git/ref/heads/main')) return {object:{sha: fixture.main ?? request.sha}};
    if (path.includes('/runs?')) {
        if (!path.includes(`/actions/workflows/${request.workflow ?? 'ci.yml'}/runs?`)) throw new Error('Unexpected workflow.');
        return {total_count:fixture.runCount ?? 1, workflow_runs:[{id:42, head_sha:request.sha, head_branch:'main', event:'push', status:'completed', conclusion:'failure', head_repository:{full_name:request.repository}, ...fixture.run}]};
    }
    return {total_count:fixture.jobCount ?? 1, jobs:fixture.jobs ?? [{id:21, name:request.gateName, status:'completed', conclusion:'success', head_sha:request.sha}]};
};
try {await verifySource(request, get); process.stdout.write('verified');}
catch (error) {process.stderr.write(error.message); process.exitCode = 1;}
JS;
        $process = new Process(['node', '--input-type=module', '-e', $source,
            dirname(__DIR__, 3).'/scripts/deploy/ci-gate.mjs', json_encode((object) $fixture, JSON_THROW_ON_ERROR)]);
        $process->run();

        return $process;
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function acceptedSources(): array
    {
        return [
            'failed run with a passing aggregate' => [[]],
            'run still in progress' => [['run' => ['status' => 'in_progress']]],
            'run waiting for a deployment' => [['run' => ['status' => 'waiting']]],
            'another workflow and gate' => [['request' => ['workflow' => 'tests.yml', 'gateName' => 'ci']]],
            'earlier main commit when allowed' => [['request' => ['currentMain' => false], 'main' => str_repeat('c', 40)]],
        ];
    }

    #[DataProvider('acceptedSources')]
    public function test_a_passing_aggregate_job_on_main_is_enough(array $fixture): void
    {
        $result = $this->gate($fixture);

        $this->assertTrue($result->isSuccessful(), $result->getErrorOutput());
        $this->assertSame('verified', $result->getOutput());
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function rejectedSources(): array
    {
        $job = ['id' => 21, 'name' => 'Run Tests', 'status' => 'completed', 'conclusion' => 'success', 'head_sha' => str_repeat('a', 40)];
        $request = 'Invalid pinned application revision or CI gate.';
        $noRun = 'No trusted main push CI run exists';
        $noGate = 'no successful required aggregate CI gate';

        return [
            'short SHA' => [['request' => ['sha' => 'aaaaaaa']], $request],
            'bad repository' => [['request' => ['repository' => 'example']], $request],
            'no gate name' => [['request' => ['gateName' => '']], $request],
            'bad workflow name' => [['request' => ['workflow' => '../ci.yml']], $request],
            'main moved' => [['main' => str_repeat('c', 40)], 'Main advanced after dispatch'],
            'wrong source event' => [['run' => ['event' => 'pull_request']], $noRun],
            'wrong source branch' => [['run' => ['head_branch' => 'feature']], $noRun],
            'fork source' => [['run' => ['head_repository' => ['full_name' => 'another/fork']]], $noRun],
            'wrong source SHA' => [['run' => ['head_sha' => str_repeat('c', 40)]], $noRun],
            'unbounded runs' => [['runCount' => 101], 'incomplete or oversized'],
            'incomplete runs' => [['runCount' => 2], 'incomplete or oversized'],
            'unbounded jobs' => [['jobCount' => 501], 'incomplete, changing or oversized'],
            'incomplete jobs' => [['jobCount' => 2], 'pagination is incomplete'],
            'missing aggregate' => [['jobs' => [['name' => 'Deploy to Production'] + $job]], $noGate],
            'failed aggregate' => [['jobs' => [['conclusion' => 'failure'] + $job]], $noGate],
            'wrong aggregate SHA' => [['jobs' => [['head_sha' => str_repeat('b', 40)] + $job]], $noGate],
        ];
    }

    #[DataProvider('rejectedSources')]
    public function test_untrusted_or_unverified_sources_are_refused(array $fixture, string $reason): void
    {
        $result = $this->gate($fixture);

        $this->assertFalse($result->isSuccessful());
        $this->assertStringContainsString($reason, $result->getErrorOutput());
    }
}
