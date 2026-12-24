<?php

namespace App\Services\Requests;

use App\Models\User;
use App\Models\Workspace;
use App\Support\Requests\RequestSide;

/**
 * Who is acting on a request, and from which side. Built by the controller of
 * the route family the person came through, after authorization: an operator
 * route acts for the workspace and a portal route for the client, whatever
 * else the same person may hold.
 *
 * A subcontractor works on the workspace's side, and `participant` is the
 * business they come from. All they may do is comment, never internally.
 */
final readonly class RequestActor
{
    public function __construct(
        public User $user,
        public RequestSide $side,
        public ?Workspace $participant = null,
    ) {}

    public static function workspace(User $user): self
    {
        return new self($user, RequestSide::Workspace);
    }

    public static function client(User $user): self
    {
        return new self($user, RequestSide::Client);
    }

    public static function subcontractor(User $user, Workspace $participant): self
    {
        return new self($user, RequestSide::Workspace, $participant);
    }

    public function name(): string
    {
        return $this->user->name;
    }
}
