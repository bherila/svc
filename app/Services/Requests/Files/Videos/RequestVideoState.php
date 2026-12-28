<?php

namespace App\Services\Requests\Files\Videos;

/** Where a video's streaming rendition stands. The value is what the browser is sent. */
enum RequestVideoState: string
{
    /** The transcoder has not finished with it, or has not reached it. */
    case Processing = 'processing';

    case Ready = 'ready';

    /** The transcoder could not make one. It may try again, so this can still change. */
    case Failed = 'failed';
}
