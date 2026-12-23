import { formatMoney, toMinorUnits } from '@/lib/money';

export const RATE_NOT_AN_AMOUNT =
    'Enter an amount like 150 or 150.50, or clear it for no rate.';

/** A rate in minor units as the field shows it: "150.00", or blank for none. */
export function rateText(rate: number | null): string {
    return rate === null ? '' : (rate / 100).toFixed(2);
}

/** A typed rate in minor units, null for a blank one (no rate), or 'invalid'. */
export function rateFrom(value: string): number | null | 'invalid' {
    if (value.trim() === '') {
        return null;
    }

    const amount = toMinorUnits(value);

    return amount === null || amount < 0 ? 'invalid' : amount;
}

/** "$150.00 per hour". */
export function hourlyRate(rate: number, currency: string): string {
    return `${formatMoney(rate, currency)} per hour`;
}
