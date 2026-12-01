<?php

namespace Tests\Feature\Search;

use App\Services\Search\SearchColumn;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class TimeDescriptionSearchTest extends TestCase
{
    public static function wording(): iterable
    {
        yield 'inherited' => [true, null, 'Internal phrase', true];
        yield 'blank inherits' => [true, '', 'Internal phrase', true];
        yield 'whitespace inherits' => [true, " \t\n\r", 'Internal phrase', true];
        yield 'explicit override hides internal matches' => [true, 'Public phrase', 'Internal phrase', false];
        yield 'explicit override is searchable' => [true, 'Public phrase', 'Public phrase', true];
        yield 'private inherited is not searchable' => [false, null, 'Internal phrase', false];
        yield 'private override is not searchable' => [false, 'Public phrase', 'Public phrase', false];
    }

    /** Exercise the same SQL on each CI database engine without persistent fixtures. */
    #[DataProvider('wording')]
    public function test_search_matches_only_the_effective_client_wording(bool $visible, ?string $override, string $needle, bool $expected): void
    {
        $row = DB::query()->selectRaw('? AS description, ? AS client_visible_description, ? AS is_visible_to_client', [
            'Internal phrase', $override, $visible ? 1 : 0,
        ]);
        $found = DB::query()->fromSub($row, 'synthetic_time')
            ->where('is_visible_to_client', true)
            ->whereRaw(SearchColumn::ClientVisibleDescription->likeSql(), ['%'.$needle.'%'])
            ->exists();

        self::assertSame($expected, $found);
    }
}
