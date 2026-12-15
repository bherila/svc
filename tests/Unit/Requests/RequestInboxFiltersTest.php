<?php

namespace Tests\Unit\Requests;

use App\Support\Requests\OperatorRequestTab;
use App\Support\Requests\RequestInboxFilters;
use App\Support\Requests\RequestKind;
use App\Support\Requests\RequestPriority;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\TestCase;

/**
 * The operator inbox's filters as data: what a query string is read as, the
 * addresses each tab, page and option is sent as, and which kind of nothing an
 * empty filtered list is. Database-free (the validator needs only the container).
 */
#[CoversClass(RequestInboxFilters::class)]
final class RequestInboxFiltersTest extends TestCase
{
    private const string CLIENT = '0193f0a0-0000-7000-8000-00000000c001';

    private const string OTHER_CLIENT = '0193f0a0-0000-7000-8000-00000000c002';

    private const string MEMBER = '0193f0a0-0000-7000-8000-00000000a001';

    public function test_a_query_is_read_into_filters_and_back_in_a_fixed_order(): void
    {
        $filters = RequestInboxFilters::fromQuery([
            'priority' => 'urgent', 'assignee' => strtoupper(self::MEMBER), 'kind' => 'support', 'client' => strtoupper(self::CLIENT), 'tab' => 'closed',
        ]);

        $this->assertSame(self::CLIENT, $filters->client);
        $this->assertSame(RequestKind::Support, $filters->kind);
        $this->assertSame(self::MEMBER, $filters->assignee);
        $this->assertSame(RequestPriority::Urgent, $filters->priority);
        $this->assertSame(['client' => self::CLIENT, 'kind' => 'support', 'assignee' => self::MEMBER, 'priority' => 'urgent'], $filters->query());
        $this->assertTrue($filters->active());
        $this->assertSame('unassigned', RequestInboxFilters::fromQuery(['assignee' => 'unassigned'])->assignee);
    }

    public function test_a_value_that_fails_its_rule_is_dropped_and_the_rest_kept(): void
    {
        foreach ([
            ['kind' => 'everything'],
            ['kind' => ['feature']],
            ['kind' => ''],
            ['priority' => 'URGENT'],
            ['client' => 'not-a-uuid'],
            ['client' => self::CLIENT.'0'],
            ['assignee' => 'UNASSIGNED'],
            ['assignee' => 'unassigned-'.self::MEMBER],
            ['assignee' => 'x'.self::MEMBER],
            ['assignee' => self::MEMBER.'x'],
            ['assignee' => 12],
        ] as $query) {
            $filters = RequestInboxFilters::fromQuery($query);
            $this->assertSame([], $filters->query(), (string) json_encode($query));
            $this->assertFalse($filters->active());
        }

        $kept = RequestInboxFilters::fromQuery(['kind' => 'everything', 'priority' => 'low']);
        $this->assertSame(['priority' => 'low'], $kept->query());
    }

    public function test_the_rules_bound_every_key_to_an_id_shape_or_an_enum(): void
    {
        $rules = RequestInboxFilters::rules();

        $this->assertSame(['client', 'kind', 'assignee', 'priority'], array_keys($rules));
        $this->assertSame(['nullable', 'string', 'uuid'], $rules['client']);
        $this->assertSame(['nullable', 'string', 'in:proposal,feature,change,implementation,support,question'], $rules['kind']);
        $this->assertSame(['nullable', 'string', 'in:low,normal,urgent'], $rules['priority']);
        $this->assertSame(['nullable', 'string', 'max:36', 'regex:/^(?:unassigned|[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12})$/'], $rules['assignee']);
    }

    public function test_with_sets_or_clears_one_filter_and_leaves_the_others(): void
    {
        $filters = new RequestInboxFilters(self::CLIENT, RequestKind::Feature, RequestInboxFilters::UNASSIGNED, RequestPriority::Low);

        $this->assertSame(['client' => self::CLIENT, 'kind' => 'change', 'assignee' => 'unassigned', 'priority' => 'low'], $filters->with('kind', 'change')->query());
        $this->assertSame(['client' => self::CLIENT, 'kind' => 'feature', 'assignee' => 'unassigned', 'priority' => 'urgent'], $filters->with('priority', 'urgent')->query());
        $this->assertSame(['kind' => 'feature', 'assignee' => 'unassigned', 'priority' => 'low'], $filters->with('client', '')->query());
        $this->assertSame(['client' => self::CLIENT, 'kind' => 'feature', 'priority' => 'low'], $filters->with('assignee', null)->query());
        $this->assertSame(['client' => self::CLIENT, 'assignee' => 'unassigned', 'priority' => 'low'], $filters->with('kind', null)->query());
        $this->assertSame(['client' => self::CLIENT, 'kind' => 'feature', 'assignee' => 'unassigned'], $filters->with('priority', '')->query());
        $this->assertSame(['client' => 'other', 'kind' => 'feature', 'assignee' => 'unassigned', 'priority' => 'low'], $filters->with('client', 'other')->query());
        $this->assertSame(['client' => self::CLIENT, 'kind' => 'feature', 'assignee' => self::MEMBER, 'priority' => 'low'], $filters->with('assignee', self::MEMBER)->query());
    }

    public function test_tabs_and_pages_carry_the_filters(): void
    {
        $none = new RequestInboxFilters;
        $kind = new RequestInboxFilters(kind: RequestKind::Change);

        // Unfiltered, the default tab is the bare list, as before filters.
        $this->assertSame([], $none->tabQuery(OperatorRequestTab::NeedsUs));
        $this->assertSame(['tab' => 'closed'], $none->tabQuery(OperatorRequestTab::Closed));
        $this->assertSame(['kind' => 'change'], $kind->tabQuery(OperatorRequestTab::NeedsUs));
        $this->assertSame(['tab' => 'all', 'kind' => 'change'], $kind->tabQuery(OperatorRequestTab::All));
        $this->assertSame(['tab' => 'needs_us', 'cursor' => 3], $none->pageQuery(OperatorRequestTab::NeedsUs, 3));
        $this->assertSame(['tab' => 'closed', 'kind' => 'change', 'cursor' => 9], $kind->pageQuery(OperatorRequestTab::Closed, 9));
    }

    public function test_an_empty_filtered_list_says_nothing_matches_rather_than_none_yet(): void
    {
        $none = new RequestInboxFilters;
        $on = new RequestInboxFilters(priority: RequestPriority::Urgent);

        $this->assertSame('none_yet', $none->emptyKind('none_yet'));
        $this->assertSame('none_matching', $on->emptyKind('none_yet'));
        $this->assertSame('none_in_tab', $on->emptyKind('none_in_tab'));
        $this->assertNull($on->emptyKind(null));
        $this->assertNull($none->emptyKind(null));
    }

    public function test_every_option_is_the_list_with_that_option_chosen(): void
    {
        $filters = new RequestInboxFilters(kind: RequestKind::Feature);
        $url = static fn (array $query): string => '/list'.($query === [] ? '' : '?'.http_build_query($query));

        $panel = $filters->present(OperatorRequestTab::Closed, $url, [
            ['value' => self::CLIENT, 'label' => 'Synthetic Robotics'],
            ['value' => self::OTHER_CLIENT, 'label' => 'Example Studio'],
        ], [['value' => self::MEMBER, 'label' => 'Sam Operator']]);

        $this->assertSame(['client', 'kind', 'assignee', 'priority'], array_column($panel['fields'], 'key'));
        $this->assertSame(['Client', 'Type', 'Assignee', 'Priority'], array_column($panel['fields'], 'label'));
        $this->assertSame(['', 'feature', '', ''], array_column($panel['fields'], 'value'));
        $this->assertSame('/list?tab=closed', $panel['clear_url']);

        [$client, $kind, $assignee, $priority] = $panel['fields'];
        $this->assertSame([
            ['value' => '', 'label' => 'All clients', 'url' => '/list?tab=closed&kind=feature'],
            ['value' => self::CLIENT, 'label' => 'Synthetic Robotics', 'url' => '/list?tab=closed&client='.self::CLIENT.'&kind=feature'],
            ['value' => self::OTHER_CLIENT, 'label' => 'Example Studio', 'url' => '/list?tab=closed&client='.self::OTHER_CLIENT.'&kind=feature'],
        ], $client['options']);
        $this->assertSame(['', ...RequestKind::values()], array_column($kind['options'], 'value'));
        $this->assertSame(['Any type', 'Proposal', 'New feature'], array_slice(array_column($kind['options'], 'label'), 0, 3));
        $this->assertSame('/list?tab=closed', $kind['options'][0]['url']);
        $this->assertSame('/list?tab=closed&kind=support', $kind['options'][5]['url']);
        $this->assertSame([
            ['value' => '', 'label' => 'Anyone', 'url' => '/list?tab=closed&kind=feature'],
            ['value' => 'unassigned', 'label' => 'Unassigned', 'url' => '/list?tab=closed&kind=feature&assignee=unassigned'],
            ['value' => self::MEMBER, 'label' => 'Sam Operator', 'url' => '/list?tab=closed&kind=feature&assignee='.self::MEMBER],
        ], $assignee['options']);
        $this->assertSame(['Any priority', 'Low', 'Normal', 'Urgent'], array_column($priority['options'], 'label'));
        $this->assertSame('/list?tab=closed&kind=feature&priority=urgent', $priority['options'][3]['url']);
    }

    public function test_one_clients_list_has_no_client_filter_and_nothing_to_clear_when_unfiltered(): void
    {
        $panel = (new RequestInboxFilters)->present(OperatorRequestTab::NeedsUs, static fn (array $query): string => '/list?'.http_build_query($query), null, []);

        $this->assertSame(['kind', 'assignee', 'priority'], array_column($panel['fields'], 'key'));
        $this->assertNull($panel['clear_url']);
        $this->assertSame(['', 'unassigned'], array_column($panel['fields'][1]['options'], 'value'));
    }
}
