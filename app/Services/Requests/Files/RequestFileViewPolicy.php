<?php

namespace App\Services\Requests\Files;

/**
 * Which request files the browser may show inline, and under what type.
 *
 * The stored media type is what the uploader's browser or agent declared, so it
 * is a claim, not a fact. The policy therefore never echoes it: an inline file
 * is served under a type from a short allowlist that a browser renders as data
 * (a raster image, a PDF, audio, MP4 or WebM video), and every text type -
 * HTML, CSV, Markdown and the rest - is forced to `text/plain; charset=utf-8`.
 * With `X-Content-Type-Options: nosniff` a file that lies about its type shows
 * as a broken image or as its own source, never as a page. SVG is not an image
 * here: it is a document that can run script. Everything else downloads as
 * `application/octet-stream`.
 *
 * Database-free: every method is a pure function of a media type string.
 */
final class RequestFileViewPolicy
{
    public const string TEXT_CONTENT_TYPE = 'text/plain; charset=utf-8';

    /** `audio/<subtype>`, where the subtype is an RFC 6838 restricted name. */
    public const string AUDIO_TYPE_PATTERN = '#\Aaudio/[a-z0-9][a-z0-9!\#$&^_.+-]{0,126}\z#';

    private const array IMAGE_TYPES = ['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'image/avif'];

    private const array VIDEO_TYPES = ['video/mp4', 'video/webm'];

    private const string PDF_TYPE = 'application/pdf';

    /**
     * The fixed (non-audio) content types an inline delivery may carry.
     *
     * @return list<string>
     */
    public static function inlineContentTypes(): array
    {
        return [...self::IMAGE_TYPES, ...self::VIDEO_TYPES, self::PDF_TYPE, self::TEXT_CONTENT_TYPE];
    }

    /** How the viewer may show this type inline, or null when it may only be downloaded. */
    public static function preview(?string $mediaType): ?RequestFilePreview
    {
        $type = self::baseType($mediaType);

        return match (true) {
            in_array($type, self::IMAGE_TYPES, true) => RequestFilePreview::Image,
            $type === self::PDF_TYPE => RequestFilePreview::Pdf,
            in_array($type, self::VIDEO_TYPES, true) => RequestFilePreview::Video,
            preg_match(self::AUDIO_TYPE_PATTERN, $type) === 1 => RequestFilePreview::Audio,
            preg_match('#\Atext/[a-z0-9][a-z0-9!\#$&^_.+-]{0,126}\z#', $type) === 1 => RequestFilePreview::Text,
            default => null,
        };
    }

    /** How a view of this type is served: inline under a forced type, or as an opaque attachment. */
    public static function delivery(?string $mediaType): RequestFileDelivery
    {
        $type = self::baseType($mediaType);

        return match (self::preview($mediaType)) {
            RequestFilePreview::Text => RequestFileDelivery::inline(self::TEXT_CONTENT_TYPE),
            RequestFilePreview::Image, RequestFilePreview::Pdf, RequestFilePreview::Video, RequestFilePreview::Audio => RequestFileDelivery::inline($type),
            null => RequestFileDelivery::attachment(),
        };
    }

    /** The media type alone: no parameters, no padding, lower case; '' when there is none. */
    public static function baseType(?string $mediaType): string
    {
        return strtolower(trim(explode(';', (string) $mediaType)[0]));
    }
}
