<?php

namespace App\Services\Requests\Files;

use App\Models\ClientRequest;
use App\Services\SharedProjects\SharedProjectContext;

/**
 * A request as one caller reached its files: from which side and, for a
 * subcontractor, through which shared project. Built by the controller that
 * found the request, after authorization; the file services check the audience
 * again on every step.
 */
final readonly class RequestFileDoor
{
    public function __construct(
        public ClientRequest $request,
        public RequestFileAudience $audience,
        public ?SharedProjectContext $share = null,
    ) {}
}
