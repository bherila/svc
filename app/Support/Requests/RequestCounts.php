<?php

namespace App\Support\Requests;

/**
 * Requests per status in one viewer's scope, read once with a grouped count
 * and classified here without the database: tab counts, the operator's
 * headline counts and which kind of nothing an empty list is.
 */
final class RequestCounts
{
    /** @param array<string, int> $byStatus status value => rows */
    public function __construct(private readonly array $byStatus) {}

    public function of(RequestStatus $status): int
    {
        return $this->byStatus[$status->value] ?? 0;
    }

    /** @param list<RequestStatus> $statuses */
    public function sum(array $statuses): int
    {
        return array_sum(array_map(fn (RequestStatus $status): int => $this->of($status), $statuses));
    }

    public function total(): int
    {
        return $this->sum(RequestStatus::cases());
    }

    /**
     * @return array{submitted: int, waiting_on_us: int, waiting_on_client: int, in_progress: int}
     */
    public function operatorHeadline(): array
    {
        return [
            'submitted' => $this->of(RequestStatus::Submitted),
            'waiting_on_us' => $this->sum(RequestStatus::waitingOnSide(RequestSide::Workspace)),
            'waiting_on_client' => $this->sum(RequestStatus::waitingOnSide(RequestSide::Client)),
            'in_progress' => $this->of(RequestStatus::InProgress),
        ];
    }

    /**
     * "None yet" invites a first request; "none in this tab" says the others
     * are elsewhere. Null when there is something to show.
     *
     * @return 'none_yet'|'none_in_tab'|null
     */
    public function emptyKind(bool $pageIsEmpty): ?string
    {
        if (! $pageIsEmpty) {
            return null;
        }

        return $this->total() === 0 ? 'none_yet' : 'none_in_tab';
    }
}
