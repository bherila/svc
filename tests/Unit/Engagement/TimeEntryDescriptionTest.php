<?php

namespace Tests\Unit\Engagement;

use App\Models\ClientTimeEntry;
use App\Support\AgentApi\Presenters\AgentTimeEntryPresenter;
use App\Support\Billing\InvoiceDeferredWorkSnapshot;
use App\Support\Billing\InvoiceLineDetail;
use App\Support\Engagement\TimeEntryDescription;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class TimeEntryDescriptionTest extends TestCase
{
    public static function wording(): iterable
    {
        yield 'inherited' => [true, null, 'Synthetic work'];
        yield 'blank inherits' => [true, '', 'Synthetic work'];
        yield 'whitespace inherits' => [true, " \t\n", 'Synthetic work'];
        yield 'explicit override' => [true, '  Client wording  ', 'Client wording'];
        yield 'private inherited' => [false, null, null];
        yield 'private override' => [false, 'Client wording', null];
        yield 'zero is wording' => [true, '0', '0'];
    }

    /** The visibility decision and explicit override must agree on every client surface. */
    #[DataProvider('wording')]
    public function test_client_wording_is_consistent_across_presenters_and_invoice_snapshots(bool $visible, ?string $override, ?string $expected): void
    {
        $entry = new ClientTimeEntry([
            'worked_on' => '2026-10-01', 'minutes' => 30, 'status' => 'approved',
            'description' => 'Synthetic work', 'client_visible_description' => $override,
            'is_visible_to_client' => $visible, 'client_project_id' => 7,
        ]);
        $entry->id = 1;

        self::assertSame($expected, TimeEntryDescription::forClient('Synthetic work', $override, $visible));
        self::assertSame($expected, $entry->clientDescription());
        self::assertSame($expected, AgentTimeEntryPresenter::summary($entry, useClientDescription: true)['description']);
        self::assertSame('Synthetic work', AgentTimeEntryPresenter::summary($entry)['description']);
        self::assertSame($expected ?? InvoiceLineDetail::CLIENT_GENERIC_LABEL, InvoiceLineDetail::clientWording($entry));
        self::assertSame($expected, InvoiceDeferredWorkSnapshot::fromEntries([$entry])?->toArray()['entries'][0]['description']);
    }

    public function test_inheritance_tracks_work_edits_and_an_override_can_be_cleared(): void
    {
        $entry = new ClientTimeEntry(['description' => 'First wording', 'is_visible_to_client' => true]);
        self::assertSame('First wording', $entry->clientDescription());
        $entry->description = 'Revised wording';
        self::assertSame('Revised wording', $entry->clientDescription());
        $entry->client_visible_description = 'Explicit override';
        self::assertSame('Explicit override', $entry->clientDescription());
        $entry->client_visible_description = null;
        self::assertSame('Revised wording', $entry->clientDescription());
        $entry->is_visible_to_client = false;
        self::assertNull($entry->clientDescription());
    }
}
