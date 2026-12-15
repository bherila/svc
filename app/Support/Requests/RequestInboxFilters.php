<?php

namespace App\Support\Requests;

use Closure;
use Illuminate\Support\Facades\Validator;

/**
 * The operator inbox's filters (`?client=&kind=&assignee=&priority=`), beside
 * its tabs. A value that fails its rule is dropped, as an unknown `tab` is, so
 * a hand-edited or stale link lists everything rather than failing.
 *
 * Everything the page needs to change a filter arrives as a finished URL: each
 * option carries the address of the list with that option chosen, the tab and
 * the other filters kept, and the page cursor dropped. The browser never builds
 * a query string. Database-free; the choices a viewer has (which clients, which
 * people) are read by `RequestInboxFilterOptions`, and handed in.
 */
final readonly class RequestInboxFilters
{
    /** The `assignee` value for requests nobody holds. */
    public const string UNASSIGNED = 'unassigned';

    private const string UUID = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';

    public function __construct(
        /** A client's public id; workspace inbox only. */
        public ?string $client = null,
        public ?RequestKind $kind = null,
        /** A workspace membership's public id, or {@see UNASSIGNED}. */
        public ?string $assignee = null,
        public ?RequestPriority $priority = null,
    ) {}

    /**
     * Every key is one bounded scalar: an id of fixed shape or an enum.
     *
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            'client' => ['nullable', 'string', 'uuid'],
            'kind' => ['nullable', 'string', 'in:'.implode(',', RequestKind::values())],
            'assignee' => ['nullable', 'string', 'max:36', 'regex:/^(?:'.self::UNASSIGNED.'|'.self::UUID.')$/'],
            'priority' => ['nullable', 'string', 'in:'.implode(',', RequestPriority::values())],
        ];
    }

    /** @param array<array-key, mixed> $query */
    public static function fromQuery(array $query): self
    {
        $valid = Validator::make($query, self::rules())->valid();
        $text = static fn (string $key): ?string => isset($valid[$key]) && is_string($valid[$key]) && $valid[$key] !== '' ? $valid[$key] : null;
        $kind = $text('kind');
        $priority = $text('priority');
        $assignee = $text('assignee');
        $client = $text('client');

        return new self(
            client: $client === null ? null : strtolower($client),
            kind: $kind === null ? null : RequestKind::tryFrom($kind),
            assignee: $assignee === null ? null : strtolower($assignee),
            priority: $priority === null ? null : RequestPriority::tryFrom($priority),
        );
    }

    public function active(): bool
    {
        return $this->query() !== [];
    }

    /**
     * The filters as query parameters, in a fixed order, empty ones left out.
     *
     * @return array<string, string>
     */
    public function query(): array
    {
        return array_filter([
            'client' => $this->client,
            'kind' => $this->kind?->value,
            'assignee' => $this->assignee,
            'priority' => $this->priority?->value,
        ], static fn (?string $value): bool => $value !== null);
    }

    /** A copy with one filter set; null or '' clears it. */
    public function with(string $key, ?string $value): self
    {
        $value = $value === '' ? null : $value;

        return new self(
            client: $key === 'client' ? $value : $this->client,
            kind: $key === 'kind' ? ($value === null ? null : RequestKind::from($value)) : $this->kind,
            assignee: $key === 'assignee' ? $value : $this->assignee,
            priority: $key === 'priority' ? ($value === null ? null : RequestPriority::from($value)) : $this->priority,
        );
    }

    /**
     * A tab's address: the default tab is the bare list, as before filters.
     *
     * @return array<string, string>
     */
    public function tabQuery(OperatorRequestTab $tab): array
    {
        return [...($tab === OperatorRequestTab::DEFAULT ? [] : ['tab' => $tab->value]), ...$this->query()];
    }

    /**
     * The next page's address: the tab, the filters, then the cursor.
     *
     * @return array<string, string|int>
     */
    public function pageQuery(OperatorRequestTab $tab, int $cursor): array
    {
        return ['tab' => $tab->value, ...$this->query(), 'cursor' => $cursor];
    }

    /**
     * Which kind of nothing an empty list is, once filters are on: "none yet"
     * would tell an operator with requests that they have none, so a filter
     * that matches nothing says so instead.
     *
     * @param  'none_yet'|'none_in_tab'|null  $empty
     * @return 'none_yet'|'none_in_tab'|'none_matching'|null
     */
    public function emptyKind(?string $empty): ?string
    {
        return $empty === 'none_yet' && $this->active() ? 'none_matching' : $empty;
    }

    /**
     * The filter controls, each option a finished URL.
     *
     * @param  Closure(array<string, string>): string  $url  the list's address for a query
     * @param  list<array{value: string, label: string}>|null  $clients  null where the list is one client's
     * @param  list<array{value: string, label: string}>  $assignees
     * @return array{fields: list<array{key: string, label: string, value: string, options: list<array{value: string, label: string, url: string}>}>, clear_url: string|null}
     */
    public function present(OperatorRequestTab $tab, Closure $url, ?array $clients, array $assignees): array
    {
        $fields = [];
        if ($clients !== null) {
            $fields[] = $this->field($tab, $url, 'client', 'Client', [['value' => '', 'label' => 'All clients'], ...$clients]);
        }
        $fields[] = $this->field($tab, $url, 'kind', 'Type', [
            ['value' => '', 'label' => 'Any type'],
            ...array_map(static fn (RequestKind $kind): array => ['value' => $kind->value, 'label' => $kind->label()], RequestKind::cases()),
        ]);
        $fields[] = $this->field($tab, $url, 'assignee', 'Assignee', [
            ['value' => '', 'label' => 'Anyone'],
            ['value' => self::UNASSIGNED, 'label' => 'Unassigned'],
            ...$assignees,
        ]);
        $fields[] = $this->field($tab, $url, 'priority', 'Priority', [
            ['value' => '', 'label' => 'Any priority'],
            ...array_map(static fn (RequestPriority $priority): array => ['value' => $priority->value, 'label' => $priority->label()], RequestPriority::cases()),
        ]);

        return [
            'fields' => $fields,
            'clear_url' => $this->active() ? $url((new self)->tabQuery($tab)) : null,
        ];
    }

    /**
     * @param  Closure(array<string, string>): string  $url
     * @param  list<array{value: string, label: string}>  $options
     * @return array{key: string, label: string, value: string, options: list<array{value: string, label: string, url: string}>}
     */
    private function field(OperatorRequestTab $tab, Closure $url, string $key, string $label, array $options): array
    {
        return [
            'key' => $key,
            'label' => $label,
            'value' => $this->query()[$key] ?? '',
            'options' => array_map(fn (array $option): array => [
                'value' => $option['value'],
                'label' => $option['label'],
                'url' => $url($this->with($key, $option['value'])->tabQuery($tab)),
            ], $options),
        ];
    }
}
