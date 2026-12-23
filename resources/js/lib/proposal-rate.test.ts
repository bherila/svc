import { describe, expect, it } from 'vitest';
import { hourlyRate, rateFrom, rateText } from '@/lib/proposal-rate';

describe('proposal hourly rate', () => {
    it.each([
        ['150', 15000],
        [' 150.50 ', 15050],
        ['0', 0],
        ['', null],
        ['   ', null],
        ['-1', 'invalid'],
        ['15O', 'invalid'],
        ['1,500', 'invalid'],
        ['1e307', 'invalid'],
    ])('reads %j as %j', (typed, expected) => {
        expect(rateFrom(typed)).toBe(expected);
    });

    it('shows a rate as it is typed, and none as blank', () => {
        expect(rateText(17500)).toBe('175.00');
        expect(rateText(0)).toBe('0.00');
        expect(rateText(null)).toBe('');
        expect(rateFrom(rateText(900000000000))).toBe(900000000000);
        expect(hourlyRate(15000, 'USD')).toBe('$150.00 per hour');
    });
});
