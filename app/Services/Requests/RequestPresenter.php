<?php

namespace App\Services\Requests;

use App\Models\ClientCompany;
use App\Models\ClientProject;
use App\Models\ClientRequest;
use App\Models\ClientRequestComment;
use App\Models\ClientRequestEvent;
use App\Support\AgentApi\AgentApiVersion;
use App\Support\Requests\RequestBudgetBand;
use App\Support\Requests\RequestKind;
use App\Support\Requests\RequestPriority;
use App\Support\Requests\RequestProgress;
use Carbon\CarbonImmutable;

/**
 * Requests as the pages receive them (the contract in
 * `resources/js/types/requests.ts`). Presentation only: rows arrive loaded
 * and already narrowed to what the viewer may see; the one decision made here
 * is which of the viewer's side's transitions to offer, read off the table.
 */
final class RequestPresenter
{
    /**
     * @return array<string, mixed>
     */
    public function summary(ClientRequest $request, ClientCompany $company, RequestViewer $viewer, bool $withClient): array
    {
        $project = $request->relationLoaded('project') ? $request->project : null;
        $waitingOn = $request->status->waitingOn();

        return [
            'id' => $request->public_id,
            'reference' => $request->reference(),
            'title' => $request->title,
            'kind' => $request->kind->value,
            'kind_label' => $request->kind->label(),
            'status' => $request->status->value,
            'status_label' => $request->status->label(),
            'priority' => $request->priority->value,
            'priority_label' => $request->priority->label(),
            'waiting_on' => $waitingOn?->value,
            'waiting_on_label' => RequestProgress::waitingOnLabel($waitingOn, $viewer->side, (string) $company->name, (string) $viewer->workspace->name),
            'client' => $withClient && ! $viewer->isClient()
                ? ['name' => (string) $company->name, 'url' => $viewer->indexUrl($company)]
                : null,
            'project' => $project instanceof ClientProject && (int) $project->workspace_id === (int) $request->workspace_id
                ? ['name' => $project->name, 'url' => $viewer->mayOpenProject($project->id)
                    ? route('clients.project', [$viewer->workspace, $company, $project], absolute: false)
                    : null]
                : null,
            'assignee_name' => $request->relationLoaded('assignee') ? $request->assignee?->name : null,
            'comment_count' => (int) ($request->comment_count ?? 0),
            'submitted_at' => $request->submitted_at->toISOString(),
            'updated_at' => ($request->updated_at ?? $request->submitted_at)->toISOString(),
            'url' => $viewer->detailUrl($company, $request),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function detail(ClientRequest $request, ClientCompany $company, RequestViewer $viewer): array
    {
        return [
            ...$this->summary($request, $company, $viewer, false),
            'body' => $request->body,
            'needed_by' => $request->needed_by?->toDateString(),
            'budget_band' => $request->budget_band?->value,
            'budget_band_label' => $request->budget_band?->label(),
            'requested_by_name' => $request->requested_by_name,
            'decline_reason' => $request->decline_reason,
            'version' => AgentApiVersion::for($request),
            'steps' => RequestProgress::steps($request->status, RequestProgress::reached(
                $request->reviewed_at !== null,
                $request->approved_at !== null,
                $request->started_at !== null,
                $request->delivered_at !== null,
            )),
        ];
    }

    /**
     * The transitions this viewer's side may take now, as finished URLs.
     *
     * @return list<array{key: string, label: string, description: string, url: string, needs_message: bool, message_label: string|null, tone: string}>
     */
    public function actions(ClientRequest $request, ClientCompany $company, RequestViewer $viewer): array
    {
        $url = $viewer->transitionUrl($request);
        $actions = [];

        foreach ($request->status->transitionsFor($viewer->side) as $transition) {
            $actions[] = [
                'key' => $transition->value,
                'label' => $transition->label(),
                'description' => $transition->description(),
                'url' => $url,
                'needs_message' => $transition->requiresMessage(),
                'message_label' => $transition->messageLabel(),
                'tone' => $transition->tone(),
            ];
        }

        return $actions;
    }

    /**
     * Comments and events in one conversation, oldest first. Where a comment
     * and an event share a moment, the event comes first: an `ask` reads as
     * "asked for more information", then the question.
     *
     * An event does not record which project its proposal was for, and one
     * request may have had several, so a teammate held to some projects reads
     * that a proposal was sent or declined without its title or the reason.
     * The proposal card carries both for those who hold its project.
     *
     * @param  iterable<ClientRequestComment>  $comments
     * @param  iterable<ClientRequestEvent>  $events
     * @param  array<string, string>  $workspaces  a subcontractor's business by comment id ({@see RequestCommentAuthors}); the client is never told it
     * @return list<array{id: string, type: 'comment'|'event', author_name: string, author_side: string, author_workspace_name: string|null, body: string|null, summary: string|null, internal: bool, created_at: string}>
     */
    public function timeline(iterable $comments, iterable $events, RequestViewer $viewer, int $limit, array $workspaces = []): array
    {
        $items = [];

        foreach ($events as $event) {
            if ($viewer->isClient() && $event->is_internal) {
                continue;
            }
            $at = $event->created_at ?? CarbonImmutable::createFromTimestamp(0);
            $items[] = [[$at->getTimestamp(), 0, $event->id], [
                'id' => $event->public_id,
                'type' => 'event',
                'author_name' => $event->actor_name,
                'author_side' => $event->actor_side->value,
                'author_workspace_name' => null,
                'body' => null,
                'summary' => $event->type->summary(
                    $event->actor_name,
                    $viewer->viewableProjectIds !== null && $event->type->quotesProposal() ? null : $event->detail,
                    $event->to_status,
                ),
                'internal' => ! $viewer->isClient() && $event->is_internal,
                'created_at' => $at->toISOString(),
            ]];
        }

        foreach ($comments as $comment) {
            if ($viewer->isClient() && $comment->is_internal) {
                continue;
            }
            $at = $comment->created_at ?? CarbonImmutable::createFromTimestamp(0);
            $items[] = [[$at->getTimestamp(), 1, $comment->id], [
                'id' => $comment->public_id,
                'type' => 'comment',
                'author_name' => $comment->author_name,
                'author_side' => $comment->author_side->value,
                'author_workspace_name' => $viewer->isClient() ? null : ($workspaces[$comment->public_id] ?? null),
                'body' => $comment->body,
                'summary' => null,
                'internal' => ! $viewer->isClient() && $comment->is_internal,
                'created_at' => $at->toISOString(),
            ]];
        }

        usort($items, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        return array_map(static fn (array $item): array => $item[1], array_slice($items, -$limit));
    }

    /**
     * The choices a request form offers.
     *
     * @param  iterable<ClientProject>  $projects
     * @return array{kinds: list<array{value: string, label: string, description: string|null}>, priorities: list<array{value: string, label: string, description: string|null}>, budget_bands: list<array{value: string, label: string, description: string|null}>, projects: list<array{value: string, label: string, description: string|null}>, limits: array{title_max: int, body_max: int, message_max: int, needed_by_min: string, needed_by_max: string}}
     */
    public function formOptions(iterable $projects, RequestFormLimits $limits): array
    {
        $projectOptions = [];
        foreach ($projects as $project) {
            $projectOptions[] = ['value' => $project->public_id, 'label' => $project->name, 'description' => null];
        }

        return [
            'kinds' => array_map(static fn (RequestKind $kind): array => ['value' => $kind->value, 'label' => $kind->label(), 'description' => $kind->description()], RequestKind::cases()),
            'priorities' => array_map(static fn (RequestPriority $priority): array => ['value' => $priority->value, 'label' => $priority->label(), 'description' => $priority->description()], RequestPriority::cases()),
            'budget_bands' => array_map(static fn (RequestBudgetBand $band): array => ['value' => $band->value, 'label' => $band->label(), 'description' => null], RequestBudgetBand::cases()),
            'projects' => $projectOptions,
            'limits' => $limits->toArray(),
        ];
    }
}
