<?php

namespace Tests\Feature\Billing;

use App\Casts\DateOnly;
use App\Models\ClientAgreement;
use App\Models\ClientCompany;
use App\Models\ClientInvoice;
use App\Models\ClientProject;
use App\Models\ClientTask;
use App\Models\ClientTimeEntry;
use App\Models\User;
use App\Models\Workspace;
use App\Services\AgentApi\TimeEntryMutationService;
use App\Support\AgentApi\AgentApiVersion;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionClassConstant;
use Tests\TestCase;

/**
 * Work on the last day of a period belongs to that period on every driver (#354).
 *
 * `immutable_date` wrote `2026-01-31 00:00:00`. MariaDB's `DATE` column drops
 * the time; SQLite keeps the text, so `<= '2026-01-31'` excluded the entry and
 * a month-end billing bug could pass the local suite. The property has two
 * halves, and each has a test here: the column stores a bare date, and every
 * range bound on it in `app/` is a date string rather than a Carbon, which the
 * query builder formats with a time.
 */
final class DateColumnBoundaryTest extends TestCase
{
    use RefreshDatabase;

    private Workspace $workspace;

    private ClientCompany $company;

    private ClientProject $project;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->workspace = Workspace::query()->create(['name' => 'Month end', 'slug' => 'month-end']);
        $this->company = ClientCompany::query()->create([
            'workspace_id' => $this->workspace->id, 'name' => 'Month End Client', 'slug' => 'month-end-client',
        ]);
        $this->project = ClientProject::query()->create([
            'workspace_id' => $this->workspace->id, 'client_company_id' => $this->company->id, 'name' => 'Month End Project',
        ]);
        $this->user = User::factory()->create();
    }

    public function test_worked_on_is_stored_as_a_bare_date_whatever_it_was_given(): void
    {
        $fromString = $this->entry('2026-01-31');
        $fromCarbon = $this->entry(Carbon::parse('2026-02-28 00:00:00'));
        $fromDateTimeString = $this->entry('2026-03-31 17:45:00');

        $this->assertSame('2026-01-31', $this->stored($fromString));
        $this->assertSame('2026-02-28', $this->stored($fromCarbon));
        $this->assertSame('2026-03-31', $this->stored($fromDateTimeString));

        $read = $fromString->fresh()?->worked_on;
        $this->assertInstanceOf(CarbonImmutable::class, $read);
        $this->assertSame('2026-01-31 00:00:00', $read->toDateTimeString());
    }

    public function test_the_first_and_last_day_of_a_month_are_inside_its_date_string_range(): void
    {
        $this->entry('2025-12-31');
        $first = $this->entry('2026-01-01');
        $last = $this->entry('2026-01-31');
        $this->entry('2026-02-01');

        $between = ClientTimeEntry::query()
            ->whereBetween('worked_on', ['2026-01-01', '2026-01-31'])
            ->pluck('id')->sort()->values()->all();
        $bounded = ClientTimeEntry::query()
            ->where('worked_on', '>=', '2026-01-01')
            ->where('worked_on', '<=', '2026-01-31')
            ->pluck('id')->sort()->values()->all();

        $this->assertSame([$first->id, $last->id], $between);
        $this->assertSame([$first->id, $last->id], $bounded);
    }

    /** Serialised exactly as `immutable_date` was, so no payload changes. */
    public function test_it_serialises_as_immutable_date_did(): void
    {
        $entry = $this->entry('2026-01-31');

        $this->assertSame(
            CarbonImmutable::parse('2026-01-31')->startOfDay()->toJSON(),
            $entry->fresh()?->toArray()['worked_on'],
        );
    }

    /** Input is converted as `immutable_date` converted it, then kept to the date. */
    public function test_the_stored_form_accepts_what_immutable_date_accepted(): void
    {

        $this->assertSame('2025-01-31', DateOnly::toStored(CarbonImmutable::parse('2025-01-31')->getTimestamp()));
        $this->assertSame('2025-01-31', DateOnly::toStored('2025-01-31'));
        $this->assertSame('2025-01-31', DateOnly::toStored('2025-01-31 23:59:59'));
        $this->assertSame('2025-01-31', DateOnly::toStored(new DateTimeImmutable('2025-01-31 08:00:00')));
        $this->assertNull(DateOnly::toStored(null));
    }

    /** A builder update skips casts, so the mutation path writes the stored form itself. */
    public function test_the_agent_update_path_stores_a_bare_date(): void
    {
        $entry = $this->entry('2026-01-10');
        $entry->forceFill(['status' => 'draft'])->save();
        $this->workspace->memberships()->create(['user_id' => $this->user->id, 'role' => 'owner']);

        app(TimeEntryMutationService::class)->update($this->workspace, $entry, $this->user, [
            'expected_version' => AgentApiVersion::for($entry),
            'worked_on' => Carbon::parse('2026-01-31 00:00:00'),
        ]);

        $this->assertSame('2026-01-31', $this->stored($entry));
    }

    /** Rows written on SQLite before the cast lose their meaningless midnight. */
    public function test_the_migration_strips_the_time_from_rows_written_before_the_cast(): void
    {
        $entry = $this->entry('2026-01-31');
        DB::table('client_time_entries')->where('id', $entry->id)->update(['worked_on' => '2026-01-31 00:00:00']);
        // Only SQLite keeps the time; MariaDB's DATE drops it on write, so
        // there the migration has nothing to do and the row is already bare.
        if (DB::connection()->getDriverName() === 'sqlite') {
            $this->assertSame('2026-01-31 00:00:00', $this->stored($entry));
        }

        (require database_path('migrations/2026_09_29_010000_store_time_entry_dates_without_a_time.php'))->up();

        $this->assertSame('2026-01-31', $this->stored($entry));
    }

    /**
     * #362: the other calendar dates behave as `worked_on` now does. An
     * agreement starting on a day is found by a `<=` that day, and an invoice
     * period ending on the last day of a month is inside that month's range.
     */
    public function test_the_other_calendar_dates_are_stored_bare_and_found_at_their_boundary(): void
    {
        $agreement = ClientAgreement::query()->create([
            'workspace_id' => $this->workspace->id, 'client_company_id' => $this->company->id, 'title' => 'Boundary',
            'status' => 'active', 'currency' => 'USD', 'billing_cadence' => 'monthly',
            'starts_on' => CarbonImmutable::parse('2026-01-31 00:00:00'),
        ]);
        $invoice = ClientInvoice::query()->create([
            'workspace_id' => $this->workspace->id, 'client_company_id' => $this->company->id, 'invoice_number' => 'BND-1',
            'currency' => 'USD', 'status' => 'draft', 'subtotal_amount' => 0, 'tax_amount' => 0, 'total_amount' => 0,
            'service_period_start' => '2026-01-01', 'service_period_end' => Carbon::parse('2026-01-31'),
        ]);

        $this->assertSame('2026-01-31', DB::table('client_agreements')->where('id', $agreement->id)->value('starts_on'));
        $this->assertSame('2026-01-31', DB::table('client_invoices')->where('id', $invoice->id)->value('service_period_end'));
        $this->assertTrue(ClientAgreement::query()->whereKey($agreement->id)->where('starts_on', '<=', '2026-01-31')->exists());
        $this->assertTrue(ClientInvoice::query()->whereKey($invoice->id)->whereBetween('service_period_end', ['2026-01-01', '2026-01-31'])->exists());
    }

    public function test_task_planning_dates_are_born_bare_and_keep_inclusive_month_boundaries(): void
    {
        $task = ClientTask::query()->create(['workspace_id' => $this->workspace->id, 'client_project_id' => $this->project->id,
            'title' => 'Synthetic month-boundary task', 'starts_on' => CarbonImmutable::parse('2026-01-01 09:00:00'), 'due_on' => Carbon::parse('2026-01-31 17:45:00')]);
        foreach (['starts_on' => '2026-01-01', 'due_on' => '2026-01-31'] as $column => $date) {
            $this->assertSame('date', Schema::getColumnType('client_tasks', $column));
            $this->assertSame($date, DB::table('client_tasks')->where('workspace_id', $this->workspace->id)->where('id', $task->id)->value($column));
            $this->assertTrue(ClientTask::query()->where('workspace_id', $this->workspace->id)->whereKey($task->id)->whereBetween($column, ['2026-01-01', '2026-01-31'])->exists());
        }
    }

    /** The migration strips the midnight from every calendar-date column SQLite stored. */
    public function test_the_migration_strips_the_time_from_every_calendar_date(): void
    {
        $invoice = ClientInvoice::query()->create([
            'workspace_id' => $this->workspace->id, 'client_company_id' => $this->company->id, 'invoice_number' => 'BND-2',
            'currency' => 'USD', 'status' => 'draft', 'subtotal_amount' => 0, 'tax_amount' => 0, 'total_amount' => 0,
            'cycle_start' => '2026-01-01', 'cycle_end' => '2026-01-31',
        ]);
        DB::table('client_invoices')->where('id', $invoice->id)->update(['cycle_start' => '2026-01-01 00:00:00', 'cycle_end' => '2026-01-31 00:00:00']);
        if (DB::connection()->getDriverName() === 'sqlite') {
            $this->assertSame('2026-01-31 00:00:00', DB::table('client_invoices')->where('id', $invoice->id)->value('cycle_end'));
        }

        (require database_path('migrations/2026_09_30_000000_store_every_calendar_date_without_a_time.php'))->up();

        $row = DB::table('client_invoices')->where('id', $invoice->id)->first(['cycle_start', 'cycle_end']);
        $this->assertSame(['2026-01-01', '2026-01-31'], [$row?->cycle_start, $row?->cycle_end]);
    }

    /**
     * Every calendar-date column is cast with `DateOnly` (#362).
     *
     * A `date` or `immutable_date` cast writes a time that SQLite keeps, so a
     * new column cast that way would bring #354 back for that column alone.
     */
    public function test_no_model_casts_a_calendar_date_with_a_time_writing_cast(): void
    {
        foreach (self::models() as $model) {
            foreach ($model->getCasts() as $attribute => $cast) {
                $this->assertDoesNotMatchRegularExpression('/^(immutable_)?date(:|$)/', $cast, $model::class.'::'.$attribute.' must be cast with DateOnly');
            }
        }

        $this->assertContains('worked_on', self::dateOnlyColumns());
        $this->assertContains('service_period_end', self::dateOnlyColumns());
    }

    /**
     * Calendar-date columns created after the strip migration, each cast with
     * `DateOnly` from its first write, so none ever held a time to strip. The
     * strip migration runs before they exist and cannot name them. Keyed by
     * table, each column mapped to the migration that creates it.
     *
     * @var array<string, array<string, string>>
     */
    private const BORN_DATE_ONLY = [
        'client_tasks' => [
            'starts_on' => '2026_10_22_180000_add_task_planning_dates',
            'due_on' => '2026_10_22_180000_add_task_planning_dates',
        ],
        'client_invoices' => ['scheduled_issue_date' => '2026_10_12_120000_add_scheduled_issue_date_to_client_invoices'],
        'square_invoice_snapshots' => [
            'due_on' => '2026_10_12_210000_create_square_mirror',
            'sale_or_service_date' => '2026_10_12_210000_create_square_mirror',
        ],
        'invoice_reminder_logs' => ['due_on' => '2026_10_14_120000_create_invoice_reminder_logs'],
        'client_invoice_payments' => ['provider_payout_arrival_date' => '2026_10_20_000000_add_settlement_facts_to_client_invoice_payments'],
        'processor_payouts' => ['arrival_date' => '2026_10_20_000100_create_processor_payouts'],
        'processor_movements' => ['occurred_on' => '2026_10_21_210000_create_processor_movements'],
        'service_package_enrollments' => ['auto_invoice_period_start' => '2026_11_15_090000_add_automatic_invoicing_to_service_package_enrollments'],
        'agreement_cancellation_requests' => [
            'requested_end_on' => '2026_11_16_090000_add_cancellation_to_client_agreements',
            'decided_end_on' => '2026_11_16_090000_add_cancellation_to_client_agreements',
        ],
        'agreement_scheduled_terminations' => [
            'ends_on' => '2026_11_16_090000_add_cancellation_to_client_agreements',
            'previous_ends_on' => '2026_11_16_090000_add_cancellation_to_client_agreements',
        ],
        'service_package_migrations' => ['effective_on' => '2026_11_17_090000_create_service_package_migrations'],
        'service_package_migration_targets' => ['effective_on' => '2026_11_17_090000_create_service_package_migrations'],
        'client_requests' => ['needed_by' => '2026_12_15_000000_create_client_requests'],
    ];

    /**
     * The strip migration covers exactly the calendar-date columns: a column
     * later moved to `DateOnly` and left out of it would keep its midnight
     * suffix on SQLite. `worked_on` has its own migration from #354, and
     * {@see self::BORN_DATE_ONLY} lists the columns that postdate it.
     */
    public function test_the_strip_migration_covers_every_calendar_date_column(): void
    {
        foreach (self::BORN_DATE_ONLY as $columns) {
            foreach ($columns as $migration) {
                // Only a column whose own migration runs after the strip
                // migration can have been DateOnly from its first write.
                $this->assertFileExists(database_path("migrations/{$migration}.php"));
                $this->assertGreaterThan('2026_09_30_000000', $migration);
            }
        }

        $migration = require database_path('migrations/2026_09_30_000000_store_every_calendar_date_without_a_time.php');
        /** @var array<string, list<string>> $stripped */
        $stripped = (new ReflectionClassConstant($migration, 'COLUMNS'))->getValue();

        $cast = [];
        foreach (self::models() as $model) {
            foreach ($model->getCasts() as $attribute => $castType) {
                if ($castType === DateOnly::class && $model->getTable() !== 'client_time_entries' && ! isset(self::BORN_DATE_ONLY[$model->getTable()][$attribute])) {
                    $cast[$model->getTable()][] = $attribute;
                }
            }
        }

        ksort($cast);
        ksort($stripped);
        $this->assertEquals(array_map(fn (array $columns): array => array_values(array_unique($columns)), $cast), $stripped);
    }

    /**
     * Every range bound on a `DateOnly` column in `app/` is a date string.
     *
     * A Carbon bound is formatted as `Y-m-d H:i:s`, and against a bare stored
     * date SQLite answers `'2026-01-01' >= '2026-01-01 00:00:00'` false - the
     * first day of the period drops out instead of the last. So each bound, on
     * its own, must end in `toDateString()`, be a date literal, or be a variable
     * named below that is already known to hold a date string. `whereDate`
     * formats its own bound and is not a range bound here.
     *
     * Calls are read whole, across lines, with the column aliased or not.
     */
    public function test_every_date_column_range_bound_in_the_application_is_a_date_string(): void
    {
        $reviewedStringBounds = [
            // AccountingQuery::from validates both readonly bounds with date_format:Y-m-d.
            'app/Services/Accounting/AccountingReadRepository.php' => ['$query->from', '$query->to'],
            'app/Services/Accounting/CashIncomeRepository.php' => ['$query->from', '$query->to'],
            // Built by `toDateString()` in `currentCycle()`.
            'app/Http/Controllers/ClientDirectoryController.php' => ['$window[\'start\']', '$window[\'end\']'],
            // Split from the replay's invoice key, whose period is built from
            // `toDateString()` or '?' in `key()`; '?' and '' are skipped.
            'app/Console/Commands/Billing/ReplayInvoicesCommand.php' => ['$periodStart', '$periodEnd'],
            // bounds() returns `Y-m-01` and `date('Y-m-t')` for a validated `Y-m` month.
            'app/Support/Revenue/ServiceMonth.php' => ['$first', '$last'],
            // TimeRollup::earliest() returns the earlier of two `toDateString()` values.
            'app/Queries/MyWorkQuery.php' => ['$rollup->earliest()'],
            // ApprovalPeriod::start() and end() are `toDateString()` of the month's bounds.
            'app/Services/Approval/ClientApprovals.php' => ['$period?->start()', '$period?->end()'],
            'app/Services/Submission/SubmissionService.php' => ['$period?->start()', '$period?->end()'],
            // The same ApprovalPeriod bounds, read for the month's own page and timesheet.
            'app/Queries/Submission/ApprovedTimesheet.php' => ['$period->start()', '$period->end()'],
            'app/Queries/Submission/SubmissionsOverview.php' => ['$period->start()', '$period->end()'],
            // `$upTo?->toDateString()`, taken before the query.
            'app/Services/Billing/DeferredBillingAllocator.php' => ['$upToDate'],
            // filters() validates both bounds with date_format:Y-m-d.
            'app/Services/Square/Mirror/SquareMirrorReadService.php' => ['$filters[\'due_from\']', '$filters[\'due_to\']'],
            // FinancePayoutQuery and FinanceProcessorMovementQuery::fromInput()
            // validate these readonly string bounds with date_format:Y-m-d.
            'app/Services/Finance/FinanceReconciliationOperations.php' => [
                '(string) $query->arrivalFrom', '(string) $query->arrivalTo',
                '$query->occurredFrom', '$query->occurredTo',
            ],
        ];

        $columns = implode('|', array_map(static fn (string $column): string => preg_quote($column, '/'), self::dateOnlyColumns()));
        $sites = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path()));
        foreach ($iterator as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $relative = 'app/'.ltrim(substr($file->getPathname(), strlen(app_path())), '/');
            $source = (string) file_get_contents($file->getPathname());
            preg_match_all("/->(\\w+)\\(\\s*['\"](?:\\w+\\.)?(?:{$columns})['\"]\\s*,/", $source, $calls, PREG_OFFSET_CAPTURE);
            foreach ($calls[0] as $index => [$call, $offset]) {
                $method = $calls[1][$index][0];
                if (! in_array($method, ['where', 'orWhere', 'whereNot', 'orWhereNot', 'whereBetween', 'orWhereBetween', 'whereNotBetween', 'whereIn', 'whereNotIn', 'firstWhere'], true)) {
                    continue;
                }
                $site = $relative.':'.(substr_count(substr($source, 0, $offset), "\n") + 1);
                $sites[] = $site;
                $arguments = self::topLevelArguments(substr($source, $offset + strlen($call)));
                $bounds = str_starts_with(trim((string) end($arguments)), '[')
                    ? self::topLevelArguments(substr(trim((string) end($arguments)), 1, -1).')')
                    : [end($arguments)];
                foreach ($bounds as $bound) {
                    $bound = trim((string) $bound);
                    $safe = str_ends_with($bound, 'toDateString()')
                        || preg_match("/^'\\d{4}-\\d{2}-\\d{2}'$/", $bound) === 1
                        || in_array($bound, $reviewedStringBounds[$relative] ?? [], true);
                    $this->assertTrue($safe, "{$site} bounds a calendar date with something not known to be a date string: {$bound}");
                }
            }
        }

        // The scan found the sites it is meant to guard; an empty scan passes vacuously.
        $this->assertGreaterThanOrEqual(30, count($sites), implode("\n", $sites));
    }

    /** @return list<Model> */
    private static function models(): array
    {
        $models = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path('Models')));
        foreach ($files as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $class = 'App\\Models\\'.str_replace('/', '\\', substr($file->getPathname(), strlen(app_path('Models')) + 1, -4));
            if (class_exists($class) && is_subclass_of($class, Model::class) && ! (new ReflectionClass($class))->isAbstract()) {
                $models[] = new $class;
            }
        }

        return $models;
    }

    /** @return list<string> */
    private static function dateOnlyColumns(): array
    {
        $columns = [];
        foreach (self::models() as $model) {
            foreach ($model->getCasts() as $attribute => $cast) {
                if ($cast === DateOnly::class) {
                    $columns[] = $attribute;
                }
            }
        }

        return array_values(array_unique($columns));
    }

    /**
     * The comma-separated arguments of a call, read from just inside its
     * opening parenthesis to the parenthesis that closes it.
     *
     * @return list<string>
     */
    private static function topLevelArguments(string $rest): array
    {
        $arguments = [];
        $current = '';
        $depth = 0;
        $quote = null;
        foreach (str_split($rest) as $character) {
            if ($quote !== null) {
                $current .= $character;
                $quote = $character === $quote ? null : $quote;

                continue;
            }
            if ($character === "'" || $character === '"') {
                $quote = $character;
            } elseif (in_array($character, ['(', '['], true)) {
                $depth++;
            } elseif (in_array($character, [')', ']'], true)) {
                if ($depth === 0) {
                    $arguments[] = $current;

                    return $arguments;
                }
                $depth--;
            } elseif ($character === ',' && $depth === 0) {
                $arguments[] = $current;
                $current = '';

                continue;
            }
            $current .= $character;
        }

        return $arguments;
    }

    private function entry(string|Carbon $workedOn): ClientTimeEntry
    {
        return ClientTimeEntry::query()->create([
            'workspace_id' => $this->workspace->id,
            'client_company_id' => $this->company->id,
            'client_project_id' => $this->project->id,
            'user_id' => $this->user->id,
            'worked_on' => $workedOn,
            'minutes' => 60,
            'description' => 'Month-end work',
            'is_billable' => true,
            'is_deferred' => false,
            'status' => 'approved',
            'currency' => 'USD',
        ]);
    }

    private function stored(ClientTimeEntry $entry): string
    {
        return (string) DB::table('client_time_entries')->where('id', $entry->id)->value('worked_on');
    }
}
