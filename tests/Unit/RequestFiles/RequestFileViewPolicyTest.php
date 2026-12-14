<?php

namespace Tests\Unit\RequestFiles;

use App\Services\Requests\Files\RequestFileDelivery;
use App\Services\Requests\Files\RequestFilePreview;
use App\Services\Requests\Files\RequestFileViewPolicy;
use ErrorException;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(RequestFileViewPolicy::class)]
#[CoversClass(RequestFileDelivery::class)]
final class RequestFileViewPolicyTest extends TestCase
{
    /** @return array<string, array{string|null, RequestFilePreview|null, string, string}> */
    public static function types(): array
    {
        $text = RequestFileViewPolicy::TEXT_CONTENT_TYPE;
        $opaque = RequestFileDelivery::OPAQUE_TYPE;

        return [
            // Raster images are shown as themselves.
            'png' => ['image/png', RequestFilePreview::Image, 'inline', 'image/png'],
            'jpeg' => ['image/jpeg', RequestFilePreview::Image, 'inline', 'image/jpeg'],
            'gif' => ['image/gif', RequestFilePreview::Image, 'inline', 'image/gif'],
            'webp' => ['image/webp', RequestFilePreview::Image, 'inline', 'image/webp'],
            'avif' => ['image/avif', RequestFilePreview::Image, 'inline', 'image/avif'],
            'upper case and parameters' => [' IMAGE/PNG; name=x ', RequestFilePreview::Image, 'inline', 'image/png'],
            // SVG is a document that runs script, not an image.
            'svg' => ['image/svg+xml', null, 'attachment', $opaque],
            'svg upper case' => ['IMAGE/SVG+XML', null, 'attachment', $opaque],
            'other images download' => ['image/tiff', null, 'attachment', $opaque],
            'heic downloads' => ['image/heic', null, 'attachment', $opaque],
            'icon downloads' => ['image/x-icon', null, 'attachment', $opaque],
            'bmp downloads' => ['image/bmp', null, 'attachment', $opaque],
            'pdf' => ['application/pdf', RequestFilePreview::Pdf, 'inline', 'application/pdf'],
            'mp4' => ['video/mp4', RequestFilePreview::Video, 'inline', 'video/mp4'],
            'webm' => ['video/webm', RequestFilePreview::Video, 'inline', 'video/webm'],
            'quicktime downloads' => ['video/quicktime', null, 'attachment', $opaque],
            'ogg video downloads' => ['video/ogg', null, 'attachment', $opaque],
            'mpeg audio' => ['audio/mpeg', RequestFilePreview::Audio, 'inline', 'audio/mpeg'],
            'wav' => ['audio/wav', RequestFilePreview::Audio, 'inline', 'audio/wav'],
            'x- audio' => ['audio/x-m4a', RequestFilePreview::Audio, 'inline', 'audio/x-m4a'],
            'vendor audio' => ['audio/vnd.wave', RequestFilePreview::Audio, 'inline', 'audio/vnd.wave'],
            'audio without a subtype' => ['audio/', null, 'attachment', $opaque],
            'audio with a space' => ['audio/mp eg', null, 'attachment', $opaque],
            'audio with a slash' => ['audio/x/y', null, 'attachment', $opaque],
            // Every text type is shown as plain text, never rendered.
            'plain text' => ['text/plain', RequestFilePreview::Text, 'inline', $text],
            'html is shown as source' => ['text/html', RequestFilePreview::Text, 'inline', $text],
            'html with charset' => ['text/html; charset=iso-8859-1', RequestFilePreview::Text, 'inline', $text],
            'csv' => ['text/csv', RequestFilePreview::Text, 'inline', $text],
            'markdown' => ['text/markdown', RequestFilePreview::Text, 'inline', $text],
            'css' => ['text/css', RequestFilePreview::Text, 'inline', $text],
            'text javascript' => ['text/javascript', RequestFilePreview::Text, 'inline', $text],
            'text xml' => ['text/xml', RequestFilePreview::Text, 'inline', $text],
            'text without a subtype' => ['text/', null, 'attachment', $opaque],
            // Everything else downloads as opaque bytes.
            'xhtml' => ['application/xhtml+xml', null, 'attachment', $opaque],
            'application xml' => ['application/xml', null, 'attachment', $opaque],
            'application javascript' => ['application/javascript', null, 'attachment', $opaque],
            'json' => ['application/json', null, 'attachment', $opaque],
            'zip' => ['application/zip', null, 'attachment', $opaque],
            'octet stream' => ['application/octet-stream', null, 'attachment', $opaque],
            'word' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', null, 'attachment', $opaque],
            'flash' => ['application/x-shockwave-flash', null, 'attachment', $opaque],
            'pdf lookalike' => ['application/pdfx', null, 'attachment', $opaque],
            'png lookalike' => ['image/pngx', null, 'attachment', $opaque],
            'multipart' => ['multipart/form-data', null, 'attachment', $opaque],
            'empty' => ['', null, 'attachment', $opaque],
            'null' => [null, null, 'attachment', $opaque],
            'only parameters' => ['; charset=utf-8', null, 'attachment', $opaque],
            'garbage' => ['not a type', null, 'attachment', $opaque],
        ];
    }

    #[DataProvider('types')]
    public function test_each_type_has_one_preview_and_one_delivery(?string $mediaType, ?RequestFilePreview $preview, string $disposition, string $contentType): void
    {
        self::assertSame($preview, RequestFileViewPolicy::preview($mediaType));

        $delivery = RequestFileViewPolicy::delivery($mediaType);
        self::assertSame($disposition, $delivery->disposition);
        self::assertSame($contentType, $delivery->contentType);
        self::assertSame($disposition === 'inline', $delivery->isInline());
    }

    public function test_an_attachment_is_always_opaque(): void
    {
        $delivery = RequestFileDelivery::attachment();

        self::assertSame('attachment', $delivery->disposition);
        self::assertSame('application/octet-stream', $delivery->contentType);
        self::assertFalse($delivery->isInline());
    }

    /** @return array<string, array{string}> */
    public static function forbiddenInline(): array
    {
        return [
            'html' => ['text/html'],
            'svg' => ['image/svg+xml'],
            'plain text without the charset' => ['text/plain'],
            'octet stream' => ['application/octet-stream'],
            'audio with a newline' => ["audio/mpeg\r\nSet-Cookie: x=y"],
            'audio upper case' => ['AUDIO/MPEG'],
        ];
    }

    #[DataProvider('forbiddenInline')]
    public function test_no_caller_can_make_an_inline_delivery_the_policy_would_not(string $contentType): void
    {
        $this->expectException(LogicException::class);

        RequestFileDelivery::inline($contentType);
    }

    public function test_a_signed_delivery_is_rebuilt_only_within_the_policy(): void
    {
        self::assertEquals(RequestFileDelivery::inline('image/png'), RequestFileDelivery::fromSigned('inline', 'image/png'));
        self::assertEquals(RequestFileDelivery::attachment(), RequestFileDelivery::fromSigned('attachment', 'text/html'));
        self::assertEquals(RequestFileDelivery::attachment(), RequestFileDelivery::fromSigned('anything', 'image/png'));

        $this->expectException(LogicException::class);
        RequestFileDelivery::fromSigned('inline', 'text/html');
    }

    /** @return array<string, array{string, string, string}> */
    public static function dispositions(): array
    {
        return [
            'plain name' => ['attachment', 'report.pdf', 'attachment; filename=report.pdf'],
            'name with a space is quoted' => ['inline', 'my report.pdf', 'inline; filename="my report.pdf"'],
            'unicode gets an ascii fallback and a utf-8 name' => ['attachment', "r\u{00E9}sum\u{00E9}.pdf", "attachment; filename=r_sum_.pdf; filename*=utf-8''r%C3%A9sum%C3%A9.pdf"],
            'quotes are replaced in the fallback' => ['attachment', 'a"b.txt', "attachment; filename=a_b.txt; filename*=utf-8''a%22b.txt"],
            'percent is replaced in the fallback' => ['attachment', '100%.txt', "attachment; filename=100_.txt; filename*=utf-8''100%25.txt"],
            'a path keeps only its last segment' => ['attachment', 'a/b/c.txt', 'attachment; filename=c.txt'],
            'a windows path keeps only its last segment' => ['attachment', 'a\\b\\c.txt', 'attachment; filename=c.txt'],
            'header injection is flattened' => ['attachment', "a\r\nSet-Cookie: x=y.txt", 'attachment; filename="a Set-Cookie: x=y.txt"'],
            'direction override removed' => ['attachment', "evil\u{202E}fdp.exe", 'attachment; filename=evilfdp.exe'],
            'surrounding spaces are trimmed' => ['attachment', '  report.pdf  ', 'attachment; filename=report.pdf'],
            'spaces left by a removed control are trimmed' => ['attachment', "\u{202E} report.pdf\t", 'attachment; filename=report.pdf'],
            'empty becomes download' => ['attachment', '', 'attachment; filename=download'],
            'dot dot becomes download' => ['attachment', '..', 'attachment; filename=download'],
            'all non-ascii falls back to download' => ['inline', "\u{6587}\u{4EF6}", "inline; filename=download; filename*=utf-8''%E6%96%87%E4%BB%B6"],
        ];
    }

    #[DataProvider('dispositions')]
    public function test_the_content_disposition_names_the_file_safely(string $disposition, string $name, string $expected): void
    {
        $delivery = $disposition === 'inline' ? RequestFileDelivery::inline('image/png') : RequestFileDelivery::attachment();

        self::assertSame($expected, $delivery->contentDisposition($name));
    }

    public function test_a_clean_name_is_capped_at_255_characters(): void
    {
        self::assertSame(str_repeat("\u{00E9}", 255), RequestFileDelivery::cleanName(str_repeat("\u{00E9}", 300)));
        self::assertSame(str_repeat('a', 255), RequestFileDelivery::cleanName(str_repeat('a', 255)));
    }

    /** @return array<string, array{string|null, string}> */
    public static function baseTypes(): array
    {
        return [
            'parameters and padding dropped, lower cased' => [' Text/HTML ; charset=utf-8', 'text/html'],
            'empty' => ['', ''],
            'none' => [null, ''],
        ];
    }

    /** Read from outside the policy too (DeclaredFile), and a missing type is '' without a PHP notice. */
    #[DataProvider('baseTypes')]
    public function test_the_base_type_is_the_bare_lower_case_media_type(?string $mediaType, string $expected): void
    {
        set_error_handler(static function (int $level, string $message): never {
            throw new ErrorException($message, 0, $level);
        });
        try {
            self::assertSame($expected, RequestFileViewPolicy::baseType($mediaType));
        } finally {
            restore_error_handler();
        }
    }
}
