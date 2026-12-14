<?php

namespace Tests\Unit\RequestFiles;

use App\Services\Requests\Files\InvalidRelativePath;
use App\Services\Requests\Files\RelativePathNormalizer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(RelativePathNormalizer::class)]
#[CoversClass(InvalidRelativePath::class)]
final class RelativePathNormalizerTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function accepted(): array
    {
        return [
            'one name' => ['report.pdf', 'report.pdf'],
            'nested' => ['brand-assets/logos/mark.png', 'brand-assets/logos/mark.png'],
            'backslashes become slashes' => ['brand-assets\\logos\\mark.png', 'brand-assets/logos/mark.png'],
            'mixed separators' => ['a\\b/c.txt', 'a/b/c.txt'],
            'leading slash dropped' => ['/a/b.txt', 'a/b.txt'],
            'several leading slashes dropped' => ['///a/b.txt', 'a/b.txt'],
            'leading backslash dropped' => ['\\a\\b.txt', 'a/b.txt'],
            'repeated separators collapse' => ['a//b///c.txt', 'a/b/c.txt'],
            'decomposed e becomes composed' => ["re\u{0301}sume\u{0301}.pdf", "r\u{00E9}sum\u{00E9}.pdf"],
            'composed stays composed' => ["r\u{00E9}sum\u{00E9}.pdf", "r\u{00E9}sum\u{00E9}.pdf"],
            'hangul jamo compose' => ["\u{1100}\u{1161}.txt", "\u{AC00}.txt"],
            'spaces inside names kept' => ['My Folder/My File.txt', 'My Folder/My File.txt'],
            'leading space in a name kept' => [' a.txt', ' a.txt'],
            'dots inside names kept' => ['..hidden/.env.example', '..hidden/.env.example'],
            'three dots is a name' => ['.../x', '.../x'],
            'emoji kept' => ["\u{1F600}/x.txt", "\u{1F600}/x.txt"],
            'zero width space is not a control' => ["a\u{200B}b.txt", "a\u{200B}b.txt"],
            'windows drive letter is a name' => ['C:/Users/x.txt', 'C:/Users/x.txt'],
            'html is just text' => ['<script>alert(1)</script>.html', '<script>alert(1)</script>.html'],
            'percent is just text' => ['%2e%2e/x', '%2e%2e/x'],
        ];
    }

    #[DataProvider('accepted')]
    public function test_it_normalises_an_acceptable_path(string $raw, string $expected): void
    {
        self::assertSame($expected, RelativePathNormalizer::normalize($raw));
    }

    /** @return array<string, array{string, string}> */
    public static function refused(): array
    {
        return [
            'empty' => ['', InvalidRelativePath::EMPTY],
            'only a slash' => ['/', InvalidRelativePath::EMPTY],
            'only slashes' => ['//\\//', InvalidRelativePath::EMPTY],
            'trailing slash is a folder' => ['a/b/', InvalidRelativePath::EMPTY],
            'trailing backslash is a folder' => ['a\\b\\', InvalidRelativePath::EMPTY],
            'blank segment' => ['a/   /b.txt', InvalidRelativePath::EMPTY],
            'blank name' => ['a/ ', InvalidRelativePath::EMPTY],
            'dot' => ['.', InvalidRelativePath::DOT_SEGMENT],
            'dot dot' => ['..', InvalidRelativePath::DOT_SEGMENT],
            'leading dot segment' => ['./a.txt', InvalidRelativePath::DOT_SEGMENT],
            'inner dot segment' => ['a/./b.txt', InvalidRelativePath::DOT_SEGMENT],
            'traversal' => ['../../etc/passwd', InvalidRelativePath::DOT_SEGMENT],
            'inner traversal' => ['a/../../b.txt', InvalidRelativePath::DOT_SEGMENT],
            'windows traversal' => ['..\\..\\boot.ini', InvalidRelativePath::DOT_SEGMENT],
            'trailing traversal' => ['a/..', InvalidRelativePath::DOT_SEGMENT],
            'nul' => ["a\0b.txt", InvalidRelativePath::CONTROL],
            'newline' => ["a\nb.txt", InvalidRelativePath::CONTROL],
            'carriage return' => ["a\rb.txt", InvalidRelativePath::CONTROL],
            'tab' => ["a\tb.txt", InvalidRelativePath::CONTROL],
            'escape' => ["a\x1Bb.txt", InvalidRelativePath::CONTROL],
            'unit separator' => ["a\x1Fb.txt", InvalidRelativePath::CONTROL],
            'delete' => ["a\x7Fb.txt", InvalidRelativePath::CONTROL],
            'c1 next line' => ["a\u{0085}b.txt", InvalidRelativePath::CONTROL],
            'c1 csi' => ["a\u{009B}b.txt", InvalidRelativePath::CONTROL],
            'right-to-left override' => ["invoice\u{202E}fdp.exe", InvalidRelativePath::CONTROL],
            'left-to-right embedding' => ["a\u{202A}b", InvalidRelativePath::CONTROL],
            'left-to-right mark' => ["a\u{200E}b", InvalidRelativePath::CONTROL],
            'right-to-left mark' => ["a\u{200F}b", InvalidRelativePath::CONTROL],
            'isolate' => ["a\u{2066}b", InvalidRelativePath::CONTROL],
            'pop isolate' => ["a\u{2069}b", InvalidRelativePath::CONTROL],
            'line separator' => ["a\u{2028}b", InvalidRelativePath::CONTROL],
            'paragraph separator' => ["a\u{2029}b", InvalidRelativePath::CONTROL],
            'invalid utf-8' => ["a\xFFb.txt", InvalidRelativePath::ENCODING],
            'overlong slash' => ["a\xC0\xAFb", InvalidRelativePath::ENCODING],
            'lone continuation byte' => ["\x80", InvalidRelativePath::ENCODING],
            'segment of 256 bytes' => [str_repeat('a', 256), InvalidRelativePath::SEGMENT_TOO_LONG],
            'folder of 256 bytes' => [str_repeat('a', 256).'/b.txt', InvalidRelativePath::SEGMENT_TOO_LONG],
            'segment of 128 two-byte characters' => [str_repeat("\u{00E9}", 128), InvalidRelativePath::SEGMENT_TOO_LONG],
            'path of 1025 bytes' => [implode('/', array_fill(0, 4, str_repeat('a', 200))).'/'.str_repeat('b', 221), InvalidRelativePath::TOO_LONG],
        ];
    }

    #[DataProvider('refused')]
    public function test_it_refuses_a_path(string $raw, string $reason): void
    {
        try {
            RelativePathNormalizer::normalize($raw);
        } catch (InvalidRelativePath $invalid) {
            self::assertSame($reason, $invalid->reason);
            self::assertNull($invalid->index);
            self::assertNotSame('', $invalid->getMessage());

            return;
        }

        self::fail('Expected the path to be refused as '.$reason);
    }

    /** @return array<string, array{string, string}> */
    public static function refusalMessages(): array
    {
        return [
            'invalid utf-8 is named as such' => ["a\xFFb.txt", 'The path is not valid UTF-8 text.'],
            'empty' => ['', 'The path is empty.'],
            'only a slash is empty, not a folder' => ['/', 'The path is empty.'],
            'only separators are empty, not a folder' => ['//\\//', 'The path is empty.'],
            'a trailing separator is a folder' => ['a/b/', 'The path must end in a file name, not a folder.'],
        ];
    }

    /** The reason a person reads: an empty path is not told it names a folder. */
    #[DataProvider('refusalMessages')]
    public function test_a_refusal_says_what_is_wrong(string $raw, string $message): void
    {
        try {
            RelativePathNormalizer::normalize($raw);
        } catch (InvalidRelativePath $invalid) {
            self::assertSame($message, $invalid->getMessage());

            return;
        }

        self::fail('Expected the path to be refused.');
    }

    public function test_the_byte_limits_are_inclusive(): void
    {
        self::assertSame(str_repeat('a', 255), RelativePathNormalizer::normalize(str_repeat('a', 255)));
        self::assertSame(str_repeat("\u{00E9}", 127).'a', RelativePathNormalizer::normalize(str_repeat("\u{00E9}", 127).'a'));

        $exactly1024 = implode('/', array_fill(0, 4, str_repeat('a', 200))).'/'.str_repeat('b', 220);
        self::assertSame(1024, strlen($exactly1024));
        self::assertSame($exactly1024, RelativePathNormalizer::normalize($exactly1024));
    }

    public function test_limits_are_measured_after_normalising(): void
    {
        // 300 bytes raw, but leading and repeated separators fall away and leave 255.
        $raw = str_repeat('/', 45).str_repeat('a', 255);
        self::assertSame(str_repeat('a', 255), RelativePathNormalizer::normalize($raw));

        // Decomposed: 128 * 3 bytes raw; composed: 128 * 2 = 256 bytes, still too long.
        $this->expectExceptionObject(new InvalidRelativePath(InvalidRelativePath::SEGMENT_TOO_LONG, 'A folder or file name in the path is longer than 255 bytes.'));
        RelativePathNormalizer::normalize(str_repeat("e\u{0301}", 128));
    }

    public function test_a_batch_is_normalised_in_order(): void
    {
        self::assertSame(
            ['logos/mark.png', 'logos/word.png', 'readme.txt', 'deep/a/b/c.txt'],
            RelativePathNormalizer::normalizeBatch(['logos\\mark.png', '/logos/word.png', 'readme.txt', 'deep//a/b/c.txt']),
        );
    }

    /** @return array<string, array{list<string>, string, int}> */
    public static function refusedBatches(): array
    {
        return [
            'exact duplicate' => [['a.txt', 'b.txt', 'a.txt'], InvalidRelativePath::DUPLICATE, 2],
            'duplicate after normalising' => [['x/a.txt', '/x//a.txt'], InvalidRelativePath::DUPLICATE, 1],
            'duplicate by separator' => [['x\\a.txt', 'x/a.txt'], InvalidRelativePath::DUPLICATE, 1],
            'duplicate ignoring case' => [['Logo.PNG', 'logo.png'], InvalidRelativePath::DUPLICATE, 1],
            'duplicate ignoring case beyond ascii' => [["\u{00C9}t\u{00E9}.txt", "\u{00E9}t\u{00E9}.txt"], InvalidRelativePath::DUPLICATE, 1],
            'duplicate by unicode form' => [["caf\u{00E9}.txt", "cafe\u{0301}.txt"], InvalidRelativePath::DUPLICATE, 1],
            'file then the same name as a folder' => [['assets', 'assets/logo.png'], InvalidRelativePath::FILE_FOLDER_CONFLICT, 1],
            'folder then the same name as a file' => [['assets/logo.png', 'assets'], InvalidRelativePath::FILE_FOLDER_CONFLICT, 1],
            'deep folder then file' => [['a/b/c/d.txt', 'a/b'], InvalidRelativePath::FILE_FOLDER_CONFLICT, 1],
            'file then deep folder' => [['a/b', 'a/b/c/d.txt'], InvalidRelativePath::FILE_FOLDER_CONFLICT, 1],
            'conflict ignoring case' => [['A/b.txt', 'a'], InvalidRelativePath::FILE_FOLDER_CONFLICT, 1],
            'an invalid entry carries its index' => [['ok.txt', 'also/ok.txt', '../escape'], InvalidRelativePath::DOT_SEGMENT, 2],
            'the first entry can be the invalid one' => [["\0"], InvalidRelativePath::CONTROL, 0],
        ];
    }

    /** @param list<string> $paths */
    #[DataProvider('refusedBatches')]
    public function test_a_batch_refuses_the_first_bad_or_colliding_entry(array $paths, string $reason, int $index): void
    {
        try {
            RelativePathNormalizer::normalizeBatch($paths);
        } catch (InvalidRelativePath $invalid) {
            self::assertSame($reason, $invalid->reason);
            self::assertSame($index, $invalid->index);

            return;
        }

        self::fail('Expected the batch to be refused as '.$reason);
    }

    public function test_siblings_and_shared_folders_do_not_collide(): void
    {
        $paths = ['a/b/c.txt', 'a/b/d.txt', 'a/e.txt', 'ab/c.txt', 'a.txt', 'a/b.txt.bak'];

        self::assertSame($paths, RelativePathNormalizer::normalizeBatch($paths));
    }

    public function test_an_empty_batch_is_empty(): void
    {
        self::assertSame([], RelativePathNormalizer::normalizeBatch([]));
    }

    /** @return array<string, array{string, string}> */
    public static function basenames(): array
    {
        return [
            'top level' => ['report.pdf', 'report.pdf'],
            'nested' => ['a/b/report.pdf', 'report.pdf'],
            'unicode' => ["\u{00E9}/\u{00E9}t\u{00E9}.txt", "\u{00E9}t\u{00E9}.txt"],
        ];
    }

    #[DataProvider('basenames')]
    public function test_the_basename_is_the_last_segment(string $path, string $expected): void
    {
        self::assertSame($expected, RelativePathNormalizer::basename($path));
    }
}
