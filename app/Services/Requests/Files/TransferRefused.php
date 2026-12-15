<?php

namespace App\Services\Requests\Files;

use RuntimeException;

/**
 * Storage refused a transfer or a completion: a body larger than was signed,
 * a part that was never sent, a part whose tag does not match, an upload that
 * was aborted. The message is safe to show to the person or agent uploading.
 */
final class TransferRefused extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 422)
    {
        parent::__construct($message);
    }
}
