<?php

namespace Tests\Unit\Billing;

use App\Support\Billing\PaymentMethods\SavedMethodType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SavedMethodTypeTest extends TestCase
{
    public function test_cards_and_us_bank_accounts_are_the_only_saved_types(): void
    {
        $this->assertSame(['card', 'us_bank_account'], SavedMethodType::values());
    }

    /** @param array<string, mixed> $method */
    #[DataProvider('methods')]
    public function test_only_a_named_type_outside_the_list_is_refused(array $method, bool $refused): void
    {
        $this->assertSame($refused, SavedMethodType::refuses($method));
    }

    /** @return array<string, array{0: array<string, mixed>, 1: bool}> */
    public static function methods(): array
    {
        return [
            'card' => [['type' => 'card'], false],
            'US bank account' => [['type' => 'us_bank_account'], false],
            'Link' => [['type' => 'link'], true],
            'SEPA debit' => [['type' => 'sepa_debit'], true],
            'a type unknown today' => [['type' => 'synthetic_new'], true],
            'no type' => [['id' => 'pm_1'], false],
            'empty type' => [['type' => ''], false],
            'unreadable type' => [['type' => ['card']], false],
        ];
    }
}
