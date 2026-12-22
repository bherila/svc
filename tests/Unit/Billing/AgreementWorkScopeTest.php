<?php

namespace Tests\Unit\Billing;

use App\Models\ClientAgreement;
use App\Models\ClientTimeEntry;
use App\Support\Billing\AgreementWorkScope;
use App\Support\Billing\WorkWindow;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * One scope's answer, asked of a loaded row and of a query: they must agree on
 * every row, on a `date` and on a `datetime` column (#819).
 */
#[CoversClass(AgreementWorkScope::class)]
#[CoversClass(ClientTimeEntry::class)]
#[CoversClass(WorkWindow::class)]
final class AgreementWorkScopeTest extends TestCase
{
    /** @return iterable<string, array{AgreementWorkScope, list<int>}> the scope and the rows it bills */
    public static function scopes(): iterable
    {
        $february = new WorkWindow('2026-02-01', '2026-03-01');
        $before = new WorkWindow(null, '2026-02-01');
        $after = new WorkWindow('2026-03-01', null);

        // Rows: project 5 on 31 Jan, 1 Feb, 28 Feb, 1 Mar (1-4), project 6 on
        // 1 Feb (5), no project on 1 Feb (6).
        yield 'company-wide, nothing divided' => [new AgreementWorkScope(null), [1, 2, 3, 4, 5, 6]];
        yield 'a project, nothing divided' => [new AgreementWorkScope(5), [1, 2, 3, 4]];
        yield 'a project\'s own days' => [new AgreementWorkScope(5, [5 => [$february]]), [2, 3]];
        yield 'company-wide around them' => [new AgreementWorkScope(null, [5 => [$before, $after]]), [1, 4, 5, 6]];
        yield 'a project with every day its own' => [new AgreementWorkScope(5, [5 => [new WorkWindow(null, null)]]), [1, 2, 3, 4]];
        yield 'company-wide with no day of the project' => [new AgreementWorkScope(null, [5 => []]), [5, 6]];
        yield 'a project with no day of its own' => [new AgreementWorkScope(5, [5 => []]), []];
        yield 'company-wide beside two projects' => [new AgreementWorkScope(null, [5 => [$after], 6 => [$february]]), [4, 5, 6]];
        yield 'company-wide keeps what it charged' => [new AgreementWorkScope(null, [5 => [$before, $after]], [2]), [1, 2, 4, 5, 6]];
        yield 'company-wide leaves what the project charged' => [new AgreementWorkScope(null, [5 => [$before, $after]], [], [1]), [4, 5, 6]];
        yield 'a project keeps and leaves' => [new AgreementWorkScope(5, [5 => [$february]], [1], [3]), [1, 2]];
        yield 'a project never takes another project\'s row, charged or not' => [new AgreementWorkScope(5, [5 => [$february]], [5, 6]), [2, 3]];
        yield 'a project with no day of its own keeps what it charged' => [new AgreementWorkScope(5, [5 => []], [4]), [4]];
    }

    /** @param  list<int>  $billed */
    #[DataProvider('scopes')]
    public function test_the_query_and_the_loaded_row_agree(AgreementWorkScope $scope, array $billed): void
    {
        $rows = $this->rows();
        $inMemory = array_values(array_filter(array_keys($rows), static fn (int $id): bool => $scope->bills($rows[$id][0], $rows[$id][1], $id)));
        $this->assertSame($billed, $inMemory);

        foreach (['worked_on', 'completed_at'] as $day) {
            $this->assertSame($billed, $scope->constrain(DB::table('synthetic_work'), 'project', $day, 'id')->orderBy('id')->pluck('id')->all(), $day);
        }
        // Beside the caller's own conditions, not instead of them.
        $this->assertSame(
            array_values(array_intersect($billed, [2, 4, 5])),
            $scope->constrain(DB::table('synthetic_work')->whereIn('id', [2, 4, 5]), 'project', 'worked_on', 'id')->orderBy('id')->pluck('id')->all(),
        );
    }

    public function test_work_with_no_charge_history_follows_the_days_alone(): void
    {
        $scope = new AgreementWorkScope(5, [5 => [new WorkWindow('2026-02-01', '2026-03-01')]], [1], [3]);

        $this->assertFalse($scope->bills(5, '2026-01-31'));
        $this->assertTrue($scope->bills(5, '2026-02-28'));
        $this->rows();
        $this->assertSame([2, 3], $scope->constrain(DB::table('synthetic_work'), 'project', 'worked_on')->orderBy('id')->pluck('id')->all());
    }

    /**
     * With no charged time to except, or no id to except it by, the days are
     * the whole condition, stated once.
     */
    public function test_the_statement_names_charged_time_only_where_there_is_some(): void
    {
        $days = [5 => [new WorkWindow('2026-02-01', '2026-03-01')]];
        $sql = static fn (AgreementWorkScope $scope, ?string $entry): string => $scope->constrain(DB::table('synthetic_work'), 'project', 'worked_on', $entry)->toRawSql();
        $plain = 'select * from "synthetic_work" where "project" = 5 and (("worked_on" >= \'2026-02-01\' and "worked_on" < \'2026-03-01\'))';

        $this->assertSame($plain, str_replace('`', '"', $sql(new AgreementWorkScope(5, $days), 'id')));
        $this->assertSame($plain, str_replace('`', '"', $sql(new AgreementWorkScope(5, $days, [1], [3]), null)));
        $this->assertStringContainsString('"id" in (1)', str_replace('`', '"', $sql(new AgreementWorkScope(5, $days, [1]), 'id')));
        $this->assertStringContainsString('"id" not in (3)', str_replace('`', '"', $sql(new AgreementWorkScope(5, $days, [], [3]), 'id')));
    }

    /** At issue the scope comes from locked agreements, and must not be read again. */
    public function test_time_is_read_in_the_scope_its_caller_gives(): void
    {
        $agreement = (new ClientAgreement)->forceFill(['workspace_id' => 1, 'client_company_id' => 1, 'client_project_id' => null]);
        $given = new AgreementWorkScope(5);
        $plain = ClientTimeEntry::query();

        DB::enableQueryLog();
        $scoped = (new ClientTimeEntry)->scopeForAgreementScope(clone $plain, $agreement, $given);
        $this->assertSame($given->constrain(clone $plain, 'client_project_id', 'worked_on', 'id')->toRawSql(), $scoped->toRawSql());
        $this->assertSame([], DB::getQueryLog());
    }

    public function test_a_scope_says_whether_any_of_its_work_is_divided(): void
    {
        $this->assertFalse((new AgreementWorkScope(null))->isDivided());
        $this->assertFalse((new AgreementWorkScope(5))->isDivided());
        $this->assertTrue((new AgreementWorkScope(5, [5 => []]))->isDivided());
    }

    /** Most clients: the statement is the one it always was, which the snapshot-read ratchet pins. */
    public function test_an_undivided_client_reads_exactly_the_statement_it_always_did(): void
    {
        $plain = ClientTimeEntry::query()->where('workspace_id', 1);
        $this->assertSame($plain->toSql(), (new AgreementWorkScope(null))->constrain((clone $plain), 'client_project_id', 'worked_on', 'id')->toSql());
        $this->assertSame(
            (clone $plain)->where('client_project_id', 5)->toSql(),
            (new AgreementWorkScope(5))->constrain((clone $plain), 'client_project_id', 'worked_on', 'id')->toSql(),
        );
    }

    /** @return array<int, array{int|null, string}> */
    private function rows(): array
    {
        $rows = [
            1 => [5, '2026-01-31'], 2 => [5, '2026-02-01'], 3 => [5, '2026-02-28'],
            4 => [5, '2026-03-01'], 5 => [6, '2026-02-01'], 6 => [null, '2026-02-01'],
        ];
        Schema::dropIfExists('synthetic_work');
        Schema::create('synthetic_work', function (Blueprint $table): void {
            $table->temporary();
            $table->integer('id')->primary();
            $table->integer('project')->nullable();
            $table->date('worked_on');
            $table->dateTime('completed_at');
        });
        foreach ($rows as $id => [$project, $day]) {
            // The last second of its day: a bound compared inclusively, or
            // against the next midnight, would move it.
            DB::table('synthetic_work')->insert(['id' => $id, 'project' => $project, 'worked_on' => $day, 'completed_at' => $day.' 23:59:59']);
        }

        return $rows;
    }
}
