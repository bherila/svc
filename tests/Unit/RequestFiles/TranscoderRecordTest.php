<?php

namespace Tests\Unit\RequestFiles;

use App\Services\Requests\Files\RequestFileKeys;
use App\Services\Requests\Files\Videos\RequestVideoSources;
use App\Services\Requests\Files\Videos\TranscoderRecord;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** How SVC reads what the transcoder wrote, and which files it is given. */
#[CoversClass(TranscoderRecord::class)]
#[CoversClass(RequestVideoSources::class)]
#[CoversClass(RequestFileKeys::class)]
final class TranscoderRecordTest extends TestCase
{
    private const string WORKSPACE = '0b9a1c3e-1111-4222-8333-444455556666';

    private const string REQUEST = '1c2d3e4f-5555-4666-8777-888899990000';

    private const string KEY = 'workspaces/'.self::WORKSPACE.'/requests/'.self::REQUEST.'/2d3e4f50-6666-4777-8888-99990000aaaa.mov';

    private const string ROOT = 'by-id/sha256:f7c3bcc0/master.m3u8';

    /** @param array<string, mixed> $overrides */
    private function mapping(array $overrides = []): string
    {
        return json_encode([...['sourceKey' => self::KEY, 'sourceEtag' => 'abc', 'sourceSize' => 20, 'hlsRoot' => self::ROOT], ...$overrides], JSON_THROW_ON_ERROR);
    }

    public function test_the_records_are_named_after_the_source(): void
    {
        self::assertSame('mappings/'.self::KEY.'.json', TranscoderRecord::mappingKey(self::KEY));
        self::assertSame('errors/'.self::KEY.'.json', TranscoderRecord::errorKey(self::KEY));
    }

    public function test_a_mapping_for_exactly_this_object_names_its_rendition(): void
    {
        self::assertSame(self::ROOT, TranscoderRecord::root($this->mapping(), self::KEY, 20, 'abc'));
        // Storage quotes an entity tag and the transcoder does not.
        self::assertSame(self::ROOT, TranscoderRecord::root($this->mapping(), self::KEY, 20, '"abc"'));
        self::assertSame(self::ROOT, TranscoderRecord::root($this->mapping(['sourceEtag' => '"abc"']), self::KEY, 20, 'abc'));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function otherObjects(): iterable
    {
        yield 'another key' => [['sourceKey' => 'workspaces/other.mov']];
        yield 'no key' => [['sourceKey' => null]];
        yield 'another size' => [['sourceSize' => 21]];
        yield 'another tag' => [['sourceEtag' => 'abd']];
        yield 'no tag' => [['sourceEtag' => null]];
    }

    /** @param array<string, mixed> $overrides */
    #[DataProvider('otherObjects')]
    public function test_a_record_about_other_bytes_is_ignored(array $overrides): void
    {
        self::assertNull(TranscoderRecord::root($this->mapping($overrides), self::KEY, 20, 'abc'));
        self::assertFalse(TranscoderRecord::failed($this->mapping($overrides), self::KEY, 20, 'abc'));
    }

    public function test_a_file_whose_own_tag_is_unknown_matches_nothing(): void
    {
        self::assertNull(TranscoderRecord::root($this->mapping(), self::KEY, 20, null));
        self::assertFalse(TranscoderRecord::failed($this->mapping(['sourceEtag' => '']), self::KEY, 20, null));
    }

    public function test_an_error_record_for_this_object_says_it_failed(): void
    {
        self::assertTrue(TranscoderRecord::failed($this->mapping(['hlsRoot' => null, 'attempts' => 1]), self::KEY, 20, 'abc'));
        self::assertFalse(TranscoderRecord::failed('not json', self::KEY, 20, 'abc'));
    }

    /** @return iterable<string, array{mixed}> */
    public static function badRoots(): iterable
    {
        yield 'none' => [null];
        yield 'a number' => [7];
        yield 'outside the tree' => ['mappings/sha256:f7/master.m3u8'];
        yield 'a parent folder' => ['by-id/sha256:f7/../master.m3u8'];
        yield 'a dotted id' => ['by-id/sha256:../master.m3u8'];
        yield 'no scheme' => ['by-id/f7c3/master.m3u8'];
        yield 'a capital scheme' => ['by-id/Sha256:f7/master.m3u8'];
        yield 'another file' => ['by-id/sha256:f7/other.m3u8'];
        yield 'a longer name' => ['by-id/sha256:f7/masterXm3u8'];
        yield 'text before' => ['x/by-id/sha256:f7/master.m3u8'];
        yield 'text after' => ["by-id/sha256:f7/master.m3u8\n"];
    }

    #[DataProvider('badRoots')]
    public function test_a_mapping_that_names_no_playlist_is_not_ready(mixed $root): void
    {
        self::assertNull(TranscoderRecord::root($this->mapping(['hlsRoot' => $root]), self::KEY, 20, 'abc'));
    }

    public function test_a_videos_key_ends_in_an_extension_from_its_type_and_nothing_else_does(): void
    {
        self::assertSame('mov', RequestVideoSources::extensionFor('Video/QuickTime; codecs="hvc1"'));
        self::assertSame('mp4', RequestVideoSources::extensionFor('video/mp4'));
        // Every .ts file, TypeScript included, is video/mp2t to a browser.
        foreach (['video/mp2t', 'video/unknown', 'image/png', 'application/octet-stream', '', null] as $other) {
            self::assertNull(RequestVideoSources::extensionFor($other));
        }

        $video = RequestFileKeys::mint(self::WORKSPACE, self::REQUEST, 'mov');
        self::assertMatchesRegularExpression('#/[0-9a-f-]{36}\.mov\z#', $video);
        self::assertTrue(RequestFileKeys::isRequestFileKey($video));
        self::assertTrue(RequestVideoSources::isSource($video));

        $plain = RequestFileKeys::mint(self::WORKSPACE, self::REQUEST);
        self::assertMatchesRegularExpression('#/[0-9a-f-]{36}\z#', $plain);
        self::assertTrue(RequestFileKeys::isRequestFileKey($plain));
        self::assertFalse(RequestVideoSources::isSource($plain));

        foreach (['.html', '.mov.html', '.', 'mov', '.MOV', ".mov\n"] as $suffix) {
            self::assertFalse(RequestFileKeys::isRequestFileKey($plain.$suffix), $suffix);
        }
    }

    public function test_a_key_is_never_minted_with_an_extension_from_anywhere_else(): void
    {
        $this->expectException(InvalidArgumentException::class);
        RequestFileKeys::mint(self::WORKSPACE, self::REQUEST, 'html');
    }
}
