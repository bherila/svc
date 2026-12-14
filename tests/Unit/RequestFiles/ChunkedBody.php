<?php

namespace Tests\Unit\RequestFiles;

use Closure;
use RuntimeException;

/**
 * An upload body that arrives in the chunks a test chooses, one per read, and
 * runs a callback before each read: a way to see what the store has on disk
 * while a body is still arriving, and to cut a body where a test wants it cut.
 *
 * A userspace stream: `fread()` returns at most one `stream_read()` per call.
 */
final class ChunkedBody
{
    private const string SCHEME = 'svc-test-chunked';

    /** @var resource|null set by PHP for every stream wrapper */
    public $context;

    /** @var array<string, array{chunks: list<string>, beforeRead: Closure|null}> */
    private static array $bodies = [];

    private string $name = '';

    private int $position = 0;

    /**
     * @param  list<string>  $chunks
     * @return resource
     */
    public static function open(array $chunks, ?Closure $beforeRead = null)
    {
        if (! in_array(self::SCHEME, stream_get_wrappers(), true)) {
            stream_wrapper_register(self::SCHEME, self::class);
        }
        $name = bin2hex(random_bytes(8));
        self::$bodies[$name] = ['chunks' => $chunks, 'beforeRead' => $beforeRead];
        $stream = fopen(self::SCHEME.'://'.$name, 'rb');
        if (! is_resource($stream)) {
            throw new RuntimeException('The test body could not be opened.');
        }

        return $stream;
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        $this->name = substr($path, strlen(self::SCHEME.'://'));

        return isset(self::$bodies[$this->name]);
    }

    public function stream_read(int $count): string
    {
        $body = self::$bodies[$this->name];
        if ($body['beforeRead'] !== null) {
            ($body['beforeRead'])();
        }

        return $body['chunks'][$this->position++] ?? '';
    }

    public function stream_eof(): bool
    {
        return $this->position >= count(self::$bodies[$this->name]['chunks']);
    }

    public function stream_close(): void
    {
        unset(self::$bodies[$this->name]);
    }
}
