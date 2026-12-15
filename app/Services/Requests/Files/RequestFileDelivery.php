<?php

namespace App\Services\Requests\Files;

use LogicException;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * How a signed GET serves an object: the Content-Disposition and the forced
 * Content-Type. Made only by {@see RequestFileViewPolicy} (inline) or
 * {@see self::attachment()} (everything else), so no caller can serve a
 * client's bytes inline under a type the policy did not choose.
 */
final readonly class RequestFileDelivery
{
    public const string INLINE = 'inline';

    public const string ATTACHMENT = 'attachment';

    public const string OPAQUE_TYPE = 'application/octet-stream';

    private function __construct(
        public string $disposition,
        public string $contentType,
    ) {}

    public static function attachment(): self
    {
        return new self(self::ATTACHMENT, self::OPAQUE_TYPE);
    }

    /** For {@see RequestFileViewPolicy} only: the type must be one it allows inline. */
    public static function inline(string $contentType): self
    {
        if (! in_array($contentType, RequestFileViewPolicy::inlineContentTypes(), true)
            && ! preg_match(RequestFileViewPolicy::AUDIO_TYPE_PATTERN, $contentType)) {
            throw new LogicException('That content type is not allowed inline.');
        }

        return new self(self::INLINE, $contentType);
    }

    /** Rebuild a delivery from the values a signed URL carried, refusing anything the policy would not make. */
    public static function fromSigned(string $disposition, string $contentType): self
    {
        return $disposition === self::INLINE ? self::inline($contentType) : self::attachment();
    }

    public function isInline(): bool
    {
        return $this->disposition === self::INLINE;
    }

    /**
     * The Content-Disposition header for this delivery and file name, with an
     * ASCII fallback and the UTF-8 name in `filename*` (RFC 6266).
     */
    public function contentDisposition(string $name): string
    {
        $name = self::cleanName($name);

        return HeaderUtils::makeDisposition($this->disposition, $name, self::asciiFallback($name));
    }

    /** One clean segment: no separators, controls or direction overrides; never empty. */
    public static function cleanName(string $name): string
    {
        $name = basename(str_replace(['\\', "\0"], '/', $name));
        $name = preg_replace('/[\r\n]+/', ' ', $name) ?? '';
        $name = preg_replace('/[\x00-\x1F\x7F]|[\x{80}-\x{9F}]|[\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $name) ?? '';
        $name = mb_substr(trim($name), 0, 255);

        return in_array($name, ['', '.', '..'], true) ? 'download' : $name;
    }

    private static function asciiFallback(string $name): string
    {
        $ascii = preg_replace('/[^\x20-\x7E]|[%\/\\\\"]/u', '_', $name) ?? '';

        return preg_match('/[A-Za-z0-9]/', $ascii) === 1 ? $ascii : 'download';
    }
}
