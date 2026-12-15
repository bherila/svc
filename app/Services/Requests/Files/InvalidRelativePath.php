<?php

namespace App\Services\Requests\Files;

use InvalidArgumentException;

/** A relative path {@see RelativePathNormalizer} refuses, with a stable reason and, in a batch, the entry's index. */
final class InvalidRelativePath extends InvalidArgumentException
{
    public const string EMPTY = 'empty';

    public const string ENCODING = 'encoding';

    public const string CONTROL = 'control';

    public const string DOT_SEGMENT = 'dot_segment';

    public const string SEGMENT_TOO_LONG = 'segment_too_long';

    public const string TOO_LONG = 'too_long';

    public const string DUPLICATE = 'duplicate';

    public const string FILE_FOLDER_CONFLICT = 'file_folder_conflict';

    public function __construct(
        public readonly string $reason,
        string $message,
        public readonly ?int $index = null,
    ) {
        parent::__construct($message);
    }

    public function at(int $index): self
    {
        return new self($this->reason, $this->getMessage(), $index);
    }
}
