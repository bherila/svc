<?php

namespace Tests\Unit\Engagement;

use App\Models\ClientAgreement;
use App\Support\Engagement\RetainerRate;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The hourly rate a new proposal starts with is the client's retainer's (#819). Database-free. */
#[CoversClass(RetainerRate::class)]
final class RetainerRateTest extends TestCase
{
    /** @return iterable<string, array{list<array<string, mixed>>, int|null, int|null}> */
    public static function clients(): iterable
    {
        $wide = ['retainer_minutes' => 600, 'hourly_rate_amount' => 17500];
        $own = [...$wide, 'client_project_id' => 7, 'hourly_rate_amount' => 12500];
        yield 'no agreement' => [[], null, null];
        yield 'a company-wide retainer' => [[$wide], null, 17500];
        yield 'which also covers a project' => [[$wide], 7, 17500];
        yield 'the project has its own' => [[$wide, $own], 7, 12500];
        yield 'in whichever order they arrive' => [[$own, $wide], 7, 12500];
        yield 'a new engagement takes no project\'s' => [[$own, $wide], null, 17500];
        yield 'nor another project' => [[$own], 8, null];
        yield 'an hourly agreement on the project does not hide the company\'s retainer' => [[$wide, [...$own, 'retainer_minutes' => null]], 7, 17500];
        yield 'an hourly agreement is no retainer' => [[['hourly_rate_amount' => 15000]], null, null];
        yield 'nor one that grants nothing' => [[[...$wide, 'retainer_minutes' => 0]], null, null];
        yield 'nor hours sold once' => [[[...$wide, 'billing_cadence' => 'one_time']], null, null];
        yield 'hours stated for the period' => [[['billing_cadence' => 'quarterly', 'period_retainer_minutes' => 1, 'hourly_rate_amount' => 9000]], null, 9000];
        yield 'the retainer states no rate' => [[[...$wide, 'hourly_rate_amount' => null]], null, null];
        yield 'nor does the project\'s own, which is the one it is on' => [[$wide, [...$own, 'hourly_rate_amount' => null]], 7, null];
        yield 'an hour at no charge is a rate' => [[[...$wide, 'hourly_rate_amount' => 0]], null, 0];
        yield 'another currency' => [[[...$wide, 'currency' => 'EUR']], null, null];
        yield 'the same currency, written otherwise' => [[[...$wide, 'currency' => 'usd']], null, 17500];
    }

    /** @param  list<array<string, mixed>>  $agreements */
    #[DataProvider('clients')]
    public function test_a_proposal_starts_from_the_retainer_its_work_is_on(array $agreements, ?int $projectId, ?int $expected): void
    {
        $active = [];
        foreach ($agreements as $index => $terms) {
            $active[] = (new ClientAgreement)->forceFill([
                'id' => $index + 1, 'status' => 'active', 'starts_on' => '2026-01-01', 'billing_cadence' => 'monthly', 'currency' => 'USD', ...$terms,
            ]);
        }

        $this->assertSame($expected, RetainerRate::from($active, $projectId, 'USD'));
        $this->assertSame($expected, RetainerRate::from($active, $projectId, 'usd'));
    }

    public function test_a_caller_who_may_not_read_agreements_gets_no_rate_by_leaving_it_out(): void
    {
        $this->assertSame(['title' => 'Synthetic'], RetainerRate::forCaller(['title' => 'Synthetic'], true));
        $this->assertSame(['title' => 'Synthetic', 'hourly_rate_amount' => null], RetainerRate::forCaller(['title' => 'Synthetic'], false));
        $this->assertSame(['hourly_rate_amount' => 20000], RetainerRate::forCaller(['hourly_rate_amount' => 20000], false));
    }
}
