<?php

declare(strict_types=1);

namespace App\Support\Billing\PaymentMethods;

/**
 * The Stripe payment method types SVC saves and autopay charges, and no other:
 * one list for what a SetupIntent may offer, what is recorded and what is charged.
 * A type is added here only when an off-session charge against it is understood.
 */
enum SavedMethodType: string
{
    /** A card, including one paid through Apple Pay, Google Pay or Link's card integration. */
    case Card = 'card';
    case UsBankAccount = 'us_bank_account';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /**
     * Whether a retrieved Stripe payment method names a type SVC does not save.
     * An object that names no type at all says nothing, so it is not one.
     *
     * @param  array<string, mixed>  $method
     */
    public static function refuses(array $method): bool
    {
        $type = $method['type'] ?? null;

        return is_string($type) && $type !== '' && self::tryFrom($type) === null;
    }
}
