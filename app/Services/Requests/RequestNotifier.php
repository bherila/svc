<?php

namespace App\Services\Requests;

use App\Http\Middleware\EnsureClientRequestsEnabled;
use App\Mail\RequestNoticeMail;
use App\Models\ClientProposal;
use App\Models\ClientRequest;
use App\Models\ClientRequestComment;
use App\Models\ClientRequestParticipant;
use App\Models\User;
use App\Support\Requests\RequestSide;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * Who hears about what on a client request, and in what words
 * (docs/client-requests.md, "Notifications").
 *
 * Every message is sent after the change commits, explicitly through
 * DB::afterCommit, and in the request: nothing here is queued, because nothing
 * in production reads a queue. Who gets it is decided then too, on what was
 * committed. A failure is logged and never undoes the change. Each person gets
 * their own copy, so nobody learns another's address from it.
 *
 * Internal notes are never sent, and no message carries the budget. What a
 * subcontractor is sent does not name the client, and what a client is sent
 * names a subcontractor's person, as the conversation does, not their business.
 */
final class RequestNotifier
{
    /** How much of what somebody wrote an email quotes; the rest is on the page. */
    public const int QUOTE_MAX = 1000;

    public function __construct(private readonly RequestRecipients $recipients) {}

    /** A new request: the team hears, whichever side logged it. */
    public function submitted(ClientRequest $request, RequestActor $actor): void
    {
        $this->afterCommit('submitted', $request, function () use ($request, $actor): void {
            $client = $request->clientCompany->name;
            $this->send($this->recipients->team($request, [$actor->user->id]), new RequestNoticeMail(
                self::subject("New request from {$client}", $request),
                Str::squish($request->title),
                ($actor->side === RequestSide::Client ? "{$actor->name()} at {$client} sent this request" : "{$actor->name()} logged this request for {$client}")
                    .", {$request->reference()}. Kind: {$request->kind->label()}. Priority: {$request->priority->label()}.",
                self::quote($request->body),
                self::teamUrl($request),
            ));
        });
    }

    /** A message everyone reads. The other side hears, and the team also hears a subcontractor. */
    public function commented(ClientRequest $request, RequestActor $actor, ClientRequestComment $comment, bool $asks): void
    {
        if ($comment->is_internal) {
            return;
        }

        $this->afterCommit('commented', $request, function () use ($request, $actor, $comment, $asks): void {
            $quote = self::quote($comment->body);
            $told = [$actor->user->id];
            if ($actor->side === RequestSide::Client || $actor->participant !== null) {
                $from = $actor->participant === null ? $request->clientCompany->name : $actor->participant->name;
                $team = $this->recipients->team($request, $told);
                $this->send($team, new RequestNoticeMail(
                    self::subject("New reply from {$from}", $request),
                    Str::squish($request->title),
                    "{$actor->name()} at {$from} wrote on {$request->reference()}:",
                    $quote,
                    self::teamUrl($request),
                ));
                // A subcontractor's reply goes to both sides; somebody on both gets the team's copy.
                array_push($told, ...array_column($team, 'id'));
            }
            if ($actor->side === RequestSide::Workspace) {
                $this->send($this->recipients->followers($request, $told), new RequestNoticeMail(
                    self::subject($asks ? "{$request->workspace->name} has a question" : 'New reply', $request),
                    Str::squish($request->title),
                    $asks
                        ? "{$actor->name()} needs an answer before {$request->reference()} can go on:"
                        : "{$actor->name()} wrote on {$request->reference()}:",
                    $quote,
                    self::clientUrl($request),
                ));
            }
        });
    }

    /** The request's proposal went out: the contacts following it who may read it hear. Its price is for the page. */
    public function proposalSent(ClientRequest $request, ClientProposal $proposal, ?User $sender): void
    {
        $this->afterCommit('proposal_sent', $request, function () use ($request, $proposal, $sender): void {
            $this->send($this->recipients->proposalReaders($request, $proposal, $sender === null ? [] : [$sender->id]), new RequestNoticeMail(
                self::subject("{$request->workspace->name} sent a proposal", $request),
                Str::squish($request->title),
                "{$request->workspace->name} sent a proposal for {$request->reference()}. Open the request to read it.",
                null,
                self::clientUrl($request),
            ));
        });
    }

    /** The request was opened to a subcontractor. */
    public function granted(ClientRequest $request, ClientRequestParticipant $grant, User $actor): void
    {
        $this->afterCommit('granted', $request, function () use ($request, $grant, $actor): void {
            $participant = $grant->participation->participantWorkspace;
            $project = $grant->participation->project;
            $this->send($this->recipients->granted($request, $grant, $participant, [$actor->id]), new RequestNoticeMail(
                self::subject("{$request->workspace->name} opened a request to you", $request),
                Str::squish($request->title),
                "{$request->workspace->name} opened {$request->reference()} on {$project->name} to "
                    .($grant->user_id === null ? $participant->name : 'you').'. You can read its conversation and files, reply and add files.',
                null,
                route('shared-projects.requests.show', [$participant, $project->public_id, $request->public_id]),
            ));
        });
    }

    /** `REQ-0147` closes the subject, so a request's messages can be found together. */
    private static function subject(string $what, ClientRequest $request): string
    {
        return Str::squish("{$what}: {$request->title} ({$request->reference()})");
    }

    private static function quote(string $text): string
    {
        return Str::limit($text, self::QUOTE_MAX, '…');
    }

    private static function teamUrl(ClientRequest $request): string
    {
        return route('requests.show', [$request->workspace, $request->clientCompany, $request->public_id]);
    }

    private static function clientUrl(ClientRequest $request): string
    {
        return route('portal.requests.show', [$request->clientCompany, $request->public_id]);
    }

    /** @param  Closure(): void  $tell */
    private function afterCommit(string $notice, ClientRequest $request, Closure $tell): void
    {
        // A proposal can still be sent for a request nobody can open now.
        if (! EnsureClientRequestsEnabled::enabled()) {
            return;
        }

        DB::afterCommit(static fn () => self::attempt($notice, $request, $tell));
    }

    /** @param  list<User>  $people */
    private function send(array $people, RequestNoticeMail $mail): void
    {
        foreach ($people as $person) {
            try {
                Mail::to($person->email)->send(clone $mail);
            } catch (Throwable $failure) {
                // One address that fails does not cost the others their copy.
                Log::warning('A client request email could not be sent.', ['user' => $person->public_id, 'exception' => $failure::class]);
            }
        }
    }

    /** @param  Closure(): void  $tell */
    private static function attempt(string $notice, ClientRequest $request, Closure $tell): void
    {
        try {
            $tell();
        } catch (Throwable $failure) {
            Log::warning('A client request\'s emails could not be prepared.', ['notice' => $notice, 'request' => $request->public_id, 'exception' => $failure::class]);
        }
    }
}
