<?php

namespace App\Services\Requests\Files;

use InvalidArgumentException;

/**
 * A folder or multi-select, declared in one call: at most 1,000 files,
 * optionally attached to a comment the uploader posted on the request.
 */
final readonly class DeclaredBatch
{
    /** @param list<DeclaredFile> $files */
    public function __construct(
        public ?string $rootName,
        public array $files,
        /** The public id of the comment these files are attached to, if any. */
        public ?string $commentId = null,
    ) {
        if ($files === [] || count($files) > RequestFileLimits::MAX_FILES_PER_DECLARATION) {
            throw new InvalidArgumentException('A declaration carries between 1 and 1,000 files.');
        }
    }

    /**
     * From validated input (see DeclareRequestUploadRequest).
     *
     * @param  array{root_name?: string|null, comment?: string|null, files: list<array{relative_path: string, bytes: int|string, media_type?: string|null, sha256?: string|null}>}  $input
     */
    public static function fromInput(array $input): self
    {
        $root = $input['root_name'] ?? null;

        return new self(
            is_string($root) && trim($root) !== '' ? RequestFileDelivery::cleanName($root) : null,
            array_map(static fn (array $file): DeclaredFile => new DeclaredFile(
                $file['relative_path'],
                // @infection-ignore-all Equivalent: without strict_types DeclaredFile's int parameter coerces every value the `integer` rule admits (an int, or an integer string with optional sign and padding) exactly as the cast does; the cast types the int|string input for static analysis.
                (int) $file['bytes'],
                DeclaredFile::cleanMediaType($file['media_type'] ?? null),
                isset($file['sha256']) ? strtolower($file['sha256']) : null,
            ), $input['files']),
            isset($input['comment']) && $input['comment'] !== '' ? strtolower($input['comment']) : null,
        );
    }

    public function totalBytes(): int
    {
        return array_sum(array_map(static fn (DeclaredFile $file): int => $file->bytes, $this->files));
    }
}
