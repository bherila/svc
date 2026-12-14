<?php

namespace App\Services\Requests;

use App\Models\User;
use App\Support\Requests\RequestSide;

/**
 * Who is acting on a request, and from which side. Built by the controller of
 * the route family the person came through, after authorization: an operator
 * route acts for the workspace and a portal route for the client, whatever
 * else the same person may hold.
 */
final readonly class RequestActor
{
    public function __construct(
        public User $user,
        public RequestSide $side,
    ) {}

    public static function workspace(User $user): self
    {
        return new self($user, RequestSide::Workspace);
    }

    public static function client(User $user): self
    {
        return new self($user, RequestSide::Client);
    }

    public function name(): string
    {
        return $this->user->name;
    }
}
