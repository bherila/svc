<?php

namespace App\Services\Requests\Files;

/** One file as the uploader declares it, before a byte moves. The path is raw until the batch is normalised. */
final readonly class DeclaredFile
{
    public function __construct(
        public string $relativePath,
        public int $bytes,
        public string $mediaType,
        public ?string $sha256 = null,
    ) {}

    /** The declared type, reduced to a lower-case RFC 6838 name, or `application/octet-stream`. */
    public static function cleanMediaType(?string $mediaType): string
    {
        $type = RequestFileViewPolicy::baseType($mediaType);

        return preg_match('#\A[a-z0-9][a-z0-9!\#$&^_.+-]{0,126}/[a-z0-9][a-z0-9!\#$&^_.+-]{0,126}\z#', $type) === 1
            ? $type
            : RequestFileDelivery::OPAQUE_TYPE;
    }
}
