<?php

namespace App\Support\Requests;

/**
 * Which side of a request a person acts on: the client company that asked, or
 * the workspace that does the work. Also the answer to "who is it waiting on".
 */
enum RequestSide: string
{
    case Client = 'client';
    case Workspace = 'workspace';
}
