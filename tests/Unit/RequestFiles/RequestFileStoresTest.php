<?php

namespace Tests\Unit\RequestFiles;

use App\Services\Requests\Files\LocalDirectTransferStore;
use App\Services\Requests\Files\RequestFileStores;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use RuntimeException;
use Tests\TestCase;

/** Which store `svc.request_files.store` names. Database-free. */
#[CoversClass(RequestFileStores::class)]
final class RequestFileStoresTest extends TestCase
{
    public function test_local_is_the_default_store(): void
    {
        /** @var array<string, mixed> $settings */
        $settings = config('svc.request_files');
        unset($settings['store']);
        config(['svc.request_files' => $settings]);

        $this->assertInstanceOf(LocalDirectTransferStore::class, RequestFileStores::fromConfig());
    }

    public function test_a_store_this_build_lacks_is_refused_by_name(): void
    {
        config(['svc.request_files.store' => 'garage']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The request files store [garage] is not available in this build.');

        RequestFileStores::fromConfig();
    }

    public function test_a_store_setting_that_is_not_text_is_a_misconfiguration(): void
    {
        // Cast to text, 1 would be refused as a store named "1"; it is a broken setting instead.
        config(['svc.request_files.store' => 1]);

        $this->expectException(InvalidArgumentException::class);

        RequestFileStores::fromConfig();
    }
}
