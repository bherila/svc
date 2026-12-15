<?php

namespace App\Services\Requests;

use App\Models\ClientProject;
use App\Support\Requests\RequestBudgetBand;
use App\Support\Requests\RequestKind;
use App\Support\Requests\RequestPriority;
use Carbon\CarbonImmutable;

/**
 * What a request asks for: the fields a client fills in and an operator may
 * edit. Validated and resolved before it is built - the project is one the
 * actor may already reach, in the request's company.
 */
final readonly class RequestDetails
{
    public function __construct(
        public RequestKind $kind,
        public string $title,
        public string $body,
        public RequestPriority $priority,
        public ?ClientProject $project,
        public ?CarbonImmutable $neededBy,
        public ?RequestBudgetBand $budgetBand,
    ) {}

    /**
     * The column values these details write.
     *
     * @return array{kind: string, title: string, body: string, priority: string, client_project_id: int|null, needed_by: string|null, budget_band: string|null}
     */
    public function attributes(): array
    {
        return [
            'kind' => $this->kind->value,
            'title' => $this->title,
            'body' => $this->body,
            'priority' => $this->priority->value,
            'client_project_id' => $this->project?->id,
            'needed_by' => $this->neededBy?->toDateString(),
            'budget_band' => $this->budgetBand?->value,
        ];
    }
}
