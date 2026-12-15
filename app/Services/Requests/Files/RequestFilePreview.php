<?php

namespace App\Services\Requests\Files;

/**
 * How the web viewer may show a file inline, as decided by
 * {@see RequestFileViewPolicy}. The value is sent to the browser as the file's
 * `preview`; a file with no preview offers Download only.
 */
enum RequestFilePreview: string
{
    case Image = 'image';
    case Pdf = 'pdf';
    case Video = 'video';
    case Audio = 'audio';
    case Text = 'text';
}
