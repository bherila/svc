<?php

namespace Tests\Unit\Engagement;

use App\Models\ClientProposal;
use App\Models\ClientProposalItem;
use App\Services\AgentApi\Operations\ClientRequestOperations;
use App\Services\Requests\RequestProposals;
use App\Support\Billing\ChargeCadence;
use App\Support\Engagement\ProposalTotals;
use ErrorException;
use Illuminate\Database\Eloquent\Collection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A proposal's price: one amount per cadence, and never their sum for a reader. */
#[CoversClass(ProposalTotals::class)]
#[CoversClass(ChargeCadence::class)]
final class ProposalTotalsTest extends TestCase
{
    public function test_each_cadence_is_totalled_apart_with_the_one_time_amount_first(): void
    {
        $totals = ProposalTotals::of([
            $this->item('1', 50000, 'monthly'),
            $this->item('1', 300, 'annual'),
            $this->item('1.5', 1000, 'one_time'),
            $this->item('1', 400, 'semi_annual'),
            $this->item('2', 2500, 'monthly'),
            $this->item('1', 700, 'one_time'),
            $this->item('3', 200, 'quarterly'),
        ]);

        $this->assertSame([
            ['cadence' => 'one_time', 'label' => 'one-time', 'amount' => 2200],
            ['cadence' => 'monthly', 'label' => 'per month', 'amount' => 55000],
            ['cadence' => 'quarterly', 'label' => 'per quarter', 'amount' => 600],
            ['cadence' => 'semi_annual', 'label' => 'every six months', 'amount' => 400],
            ['cadence' => 'annual', 'label' => 'per year', 'amount' => 300],
        ], $totals->toArray());
        // What the API's older field goes on carrying.
        $this->assertSame(58500, $totals->combined());
    }

    public function test_a_cadence_without_items_has_no_row_and_a_free_one_does(): void
    {
        $this->assertSame([['cadence' => 'monthly', 'label' => 'per month', 'amount' => 50000]], ProposalTotals::of([$this->item('1', 50000, 'monthly')])->toArray());
        $this->assertSame([['cadence' => 'one_time', 'label' => 'one-time', 'amount' => 0]], ProposalTotals::of([$this->item('1', 0, 'one_time')])->toArray());
        $this->assertSame([], ProposalTotals::of([])->toArray());
        $this->assertSame(0, ProposalTotals::of([])->combined());
    }

    #[DataProvider('amounts')]
    public function test_an_item_is_priced_to_the_nearest_minor_unit_half_up(string $quantity, int $unitAmount, int $expected): void
    {
        $this->assertSame($expected, ProposalTotals::of([$this->item($quantity, $unitAmount, 'one_time')])->combined());
    }

    /** @return iterable<string, array{string, int, int}> */
    public static function amounts(): iterable
    {
        yield 'a fraction rounded up' => ['1.125', 2500, 2813];
        yield 'exactly half' => ['0.5', 1, 1];
        yield 'just under half' => ['0.499', 1, 0];
        yield 'just over half' => ['0.501', 1, 1];
        yield 'whole units only' => ['3', 333, 999];
        yield 'the smallest quantity' => ['0.001', 1000, 1];
        yield 'one short of a whole unit' => ['1.999', 1000, 1999];
        // The most a validated item can be, and past where one product of thousandths would overflow.
        yield 'the largest item' => ['10000', 900000000000, 9000000000000000];
        yield 'a legacy quantity past the rule' => ['20000.5', 900000000000, 18000450000000000];
    }

    /** Items are rounded one by one, so the per-cadence amounts always add up to the combined one. */
    public function test_items_are_rounded_before_they_are_added(): void
    {
        $totals = ProposalTotals::of([$this->item('0.5', 1, 'monthly'), $this->item('0.5', 1, 'monthly'), $this->item('0.5', 1, 'annual')]);
        $this->assertSame([2, 1], array_column($totals->toArray(), 'amount'));
        $this->assertSame(3, $totals->combined());
    }

    public function test_an_item_with_no_known_cadence_is_a_one_time_charge_read_without_a_deprecation(): void
    {
        $items = [$this->item('2', 1500, 'monthly')->forceFill(['cadence' => null]), $this->item('1', 700, 'not-a-cadence')];
        // A null handed to the enum lookup is a deprecation, not a value: fail on it.
        set_error_handler(static function (int $level, string $message): never {
            throw new ErrorException($message, 0, $level);
        });
        try {
            $this->assertSame([['cadence' => 'one_time', 'label' => 'one-time', 'amount' => 3700]], ProposalTotals::of($items)->toArray());
        } finally {
            restore_error_handler();
        }
    }

    public function test_a_proposal_totals_its_loaded_items(): void
    {
        $proposal = (new ClientProposal)->setRelation('items', new Collection([$this->item('1', 100, 'one_time'), $this->item('1', 50, 'monthly')]));
        $this->assertSame([100, 50], array_column($proposal->totals()->toArray(), 'amount'));
    }

    /** The draft form's choices: the server's words and its limit, in the order totals are read. */
    public function test_the_draft_form_is_offered_the_rules_own_maximum_and_every_cadence(): void
    {
        $this->assertSame(['max' => 100, 'cadences' => [
            ['value' => 'one_time', 'label' => 'Fixed fee, once', 'price_label' => 'one-time'],
            ['value' => 'monthly', 'label' => 'Monthly', 'price_label' => 'per month'],
            ['value' => 'quarterly', 'label' => 'Quarterly', 'price_label' => 'per quarter'],
            ['value' => 'semi_annual', 'label' => 'Every six months', 'price_label' => 'every six months'],
            ['value' => 'annual', 'label' => 'Yearly', 'price_label' => 'per year'],
        ]], RequestProposals::itemOptions());
        $this->assertEqualsCanonicalizing(ChargeCadence::cases(), ChargeCadence::inReadingOrder());
    }

    /** Both schemas that carry a proposal's money publish the totals, and say the sum is not a price. */
    public function test_the_contract_publishes_the_totals_beside_a_sum_it_says_is_not_a_price(): void
    {
        $schemas = json_decode((string) file_get_contents(dirname(__DIR__, 3).'/public/openapi/svc-agent-v1.json'), true, flags: JSON_THROW_ON_ERROR)['components']['schemas'];
        $totals = ['type' => 'array', 'maxItems' => 5, 'description' => ProposalTotals::DESCRIPTION, 'items' => ['$ref' => '#/components/schemas/ProposalCadenceTotal']];
        $combined = ['type' => 'integer', 'minimum' => 0, 'description' => ProposalTotals::COMBINED_DESCRIPTION];
        foreach (['Proposal' => $schemas['Proposal'], 'ClientRequestProposal' => ClientRequestOperations::schema('ClientRequestProposal')] as $name => $schema) {
            $this->assertSame($totals, $schema['properties']['totals_by_cadence'], $name);
            $this->assertSame($combined, $schema['properties']['total_amount'], $name);
            $this->assertContains('totals_by_cadence', $schema['required'], $name);
            $this->assertContains('total_amount', $schema['required'], $name);
        }
        $this->assertStringStartsWith('Not a price:', ProposalTotals::COMBINED_DESCRIPTION);
        $this->assertStringContainsString('Read totals_by_cadence instead.', ProposalTotals::COMBINED_DESCRIPTION);

        $row = $schemas['ProposalCadenceTotal'];
        $this->assertFalse($row['additionalProperties']);
        $sample = ProposalTotals::of([$this->item('1', 1, 'monthly')])->toArray()[0];
        $this->assertSame(array_keys($sample), $row['required']);
        $this->assertSame(array_keys($sample), array_keys($row['properties']));
        $this->assertSame(array_column(ChargeCadence::inReadingOrder(), 'value'), $row['properties']['cadence']['enum']);
        foreach (ChargeCadence::cases() as $cadence) {
            $this->assertStringContainsString($cadence->priceLabel(), $row['properties']['label']['description']);
        }
    }

    private function item(string $quantity, int $unitAmount, string $cadence): ClientProposalItem
    {
        return (new ClientProposalItem)->forceFill(['description' => 'Synthetic item', 'quantity' => $quantity, 'unit_amount' => $unitAmount, 'cadence' => $cadence]);
    }
}
