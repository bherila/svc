<?php

namespace Tests\Feature\Billing;

use App\Models\ClientAgreement;
use App\Models\ClientBillingSchedule;
use App\Models\ClientCompany;
use App\Models\ClientInvoice;
use App\Models\ClientInvoiceLine;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Billing\UnbilledRecurringItemAudit;
use App\Services\Engagement\ProposalWorkflow;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\TestCase;

/**
 * An accepted proposal that mixes cadences is invoiced (#820), and the
 * agreements written before it was are named for an operator.
 */
#[CoversClass(UnbilledRecurringItemAudit::class)]
final class MixedCadenceProposalBillingTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_item_of_a_mixed_proposal_is_drafted_on_its_own_cadence(): void
    {
        $this->travelTo('2026-01-01 12:00:00');
        $agreement = $this->accepted(['one_time' => 1200000, 'monthly' => 50000, 'quarterly' => 70000]);
        $this->assertSame('monthly', $agreement->billing_cadence);

        foreach (['2026-01-01', '2026-02-01', '2026-03-01', '2026-04-01'] as $day) {
            $this->travelTo($day.' 12:00:00');
            $this->assertSame(0, Artisan::call('svc:billing:generate-cadence-drafts', ['--apply' => true]));
        }

        $billed = ClientInvoice::query()->with('lines')->orderBy('cycle_start')->get()->mapWithKeys(static fn (ClientInvoice $invoice): array => [
            (string) $invoice->cycle_start?->toDateString() => $invoice->lines->where('total_amount', '>', 0)
                ->mapWithKeys(static fn (ClientInvoiceLine $line): array => [$line->description => $line->total_amount])->sortKeys()->all(),
        ])->all();
        $this->assertSame([
            '2026-01-01' => ['Synthetic monthly item' => 50000, 'Synthetic one_time item' => 1200000, 'Synthetic quarterly item' => 70000],
            '2026-02-01' => ['Synthetic monthly item' => 50000],
            '2026-03-01' => ['Synthetic monthly item' => 50000],
            '2026-04-01' => ['Synthetic monthly item' => 50000, 'Synthetic quarterly item' => 70000],
        ], $billed);
        $this->assertSame(['draft'], ClientInvoice::query()->distinct()->pluck('status')->all());
    }

    public function test_a_proposal_that_never_recurs_still_makes_a_one_time_agreement(): void
    {
        $this->travelTo('2026-01-01 12:00:00');
        $agreement = $this->accepted(['one_time' => 1200000]);

        $this->assertSame('one_time', $agreement->billing_cadence);
        $this->assertSame(['count' => 0, 'agreements' => [], 'truncated' => false], $this->audit($agreement->workspace));
    }

    public function test_the_audit_names_only_agreements_whose_recurring_items_nothing_invoices(): void
    {
        $this->travelTo('2026-01-15 12:00:00');
        $agreement = $this->accepted(['one_time' => 1200000, 'monthly' => 50000, 'quarterly' => 70000]);
        $workspace = $agreement->workspace;
        $this->assertSame(0, $this->audit($workspace)['count']);

        // As acceptance used to write it.
        $agreement->forceFill(['billing_cadence' => 'one_time'])->save();
        $found = ['count' => 1, 'agreements' => [['agreement_id' => $agreement->public_id, 'recurring_item_count' => 2]], 'truncated' => false];
        $this->assertSame($found, $this->audit($workspace));

        // Another workspace neither sees it nor adds its own.
        $foreign = $this->accepted(['one_time' => 100, 'annual' => 900]);
        $foreign->forceFill(['billing_cadence' => 'one_time'])->save();
        $this->assertSame($found, $this->audit($workspace));
        $this->assertSame([$foreign->public_id], array_column($this->audit($foreign->workspace)['agreements'], 'agreement_id'));

        // A blank cadence bills monthly, and an agreement that has ended owes no more.
        foreach ([['billing_cadence' => ''], ['ends_on' => '2026-01-14'], ['status' => 'terminated']] as $facts) {
            $before = $agreement->only(array_keys($facts));
            $agreement->forceFill($facts)->save();
            $this->assertSame(0, $this->audit($workspace)['count'], (string) json_encode($facts));
            $agreement->forceFill($before)->save();
        }
        $agreement->forceFill(['ends_on' => '2026-01-15'])->save();
        $this->assertSame($found, $this->audit($workspace));

        // Items stopped or finished are not owed; one still running is.
        $agreement->recurringItems()->where('cadence', 'monthly')->update(['is_active' => false]);
        $this->assertSame(1, $this->audit($workspace)['agreements'][0]['recurring_item_count']);
        $agreement->recurringItems()->where('cadence', 'quarterly')->update(['expires_on' => '2026-01-15']);
        $this->assertSame(1, $this->audit($workspace)['count']);
        $agreement->recurringItems()->where('cadence', 'quarterly')->update(['expires_on' => '2026-01-14']);
        $this->assertSame(0, $this->audit($workspace)['count']);
        $agreement->recurringItems()->update(['expires_on' => null, 'is_active' => true]);

        // A schedule invoices its own agreement.
        $schedule = ClientBillingSchedule::query()->create(['workspace_id' => $workspace->id, 'client_company_id' => $agreement->client_company_id, 'client_agreement_id' => $agreement->id,
            'currency' => 'USD', 'cadence' => 'monthly', 'next_run_on' => '2026-02-01', 'is_active' => true, 'line_template' => []]);
        $this->assertSame(0, $this->audit($workspace)['count']);
        $schedule->forceFill(['is_active' => false])->save();
        $this->assertSame($found, $this->audit($workspace));
    }

    public function test_the_audit_lists_a_hundred_and_says_there_are_more(): void
    {
        $this->travelTo('2026-01-15 12:00:00');
        $agreement = $this->accepted(['one_time' => 100, 'monthly' => 200]);
        $agreement->forceFill(['billing_cadence' => 'one_time'])->save();
        $item = $agreement->recurringItems()->where('cadence', 'monthly')->sole();
        for ($copy = 0; $copy < 100; $copy++) {
            $another = $agreement->replicate(['public_id', 'source_proposal_id']);
            $another->save();
            $another->recurringItems()->save($item->replicate(['public_id']));
        }

        $report = $this->audit($agreement->workspace);
        $this->assertSame([101, 100, true], [$report['count'], count($report['agreements']), $report['truncated']]);
    }

    /** @param array<string, int> $items unit amounts by cadence */
    private function accepted(array $items): ClientAgreement
    {
        $owner = User::factory()->create();
        $workspace = Workspace::query()->create(['name' => 'Synthetic Mixed', 'slug' => 'synthetic-mixed-'.uniqid()]);
        $workspace->memberships()->create(['user_id' => $owner->id, 'role' => 'owner']);
        $company = ClientCompany::query()->create(['workspace_id' => $workspace->id, 'name' => 'Synthetic Client', 'slug' => 'synthetic-client', 'billing_email' => 'billing@synthetic.example.test']);
        $workflow = app(ProposalWorkflow::class);
        $proposal = $workflow->create($workspace, $company, null, $owner, ['title' => 'Synthetic mixed engagement', 'currency' => 'USD',
            'items' => array_map(static fn (string $cadence, int $amount): array => ['description' => "Synthetic {$cadence} item", 'quantity' => 1, 'unit_amount' => $amount, 'cadence' => $cadence], array_keys($items), $items)]);
        $workflow->send($proposal, $owner);
        $workflow->accept($proposal, null, 'Dana Synthetic Signer', null);

        return ClientAgreement::query()->where('source_proposal_id', $proposal->id)->sole();
    }

    /** @return array{count: int, agreements: list<array{agreement_id: string, recurring_item_count: int}>, truncated: bool} */
    private function audit(Workspace $workspace): array
    {
        return app(UnbilledRecurringItemAudit::class)->report($workspace, CarbonImmutable::today());
    }
}
