import { describe, expect, it } from 'vitest';
import {
    draftTotals,
    newProposalItem,
    proposalItemErrors,
    proposalItemsFrom,
    proposalPrice,
    toThousandths,
} from '@/lib/proposal-items';
import type { ProposalItemRow } from '@/lib/proposal-items';
import { itemOptions, mixedTotals } from '@/test/proposal-fixtures';

const { cadences } = itemOptions();

function row(overrides: Partial<ProposalItemRow> = {}): ProposalItemRow {
    return {
        ...newProposalItem('one_time', 'Synthetic work'),
        price: '10',
        ...overrides,
    };
}

describe('proposal items', () => {
    it('reads a quantity as it is stored, to three places', () => {
        expect(
            ['1', ' 2.5 ', '0.125', '.5', '3.', '1.050'].map(toThousandths),
        ).toEqual([1000, 2500, 125, 500, 3000, 1050]);
        expect(
            ['', '0', '0.000', '-1', '1.2345', '1e3', 'two', '.', '1,000'].map(
                toThousandths,
            ),
        ).toEqual(Array(9).fill(null));
    });

    it('totals each cadence apart, in the order the server lists them', () => {
        expect(
            draftTotals(
                [
                    row({ price: '500', cadence: 'monthly' }),
                    row({ price: '1200' }),
                    row({ price: '25', quantity: '2', cadence: 'monthly' }),
                    row({ price: '3', cadence: 'annual' }),
                ],
                cadences,
            ),
        ).toEqual([
            { cadence: 'one_time', label: 'one-time', amount: 120000 },
            { cadence: 'monthly', label: 'per month', amount: 55000 },
            { cadence: 'annual', label: 'per year', amount: 300 },
        ]);
    });

    it('rounds each item half up, as the server does, and skips what is unfinished', () => {
        const amount = (quantity: string, price: string) =>
            draftTotals([row({ quantity, price })], cadences)[0]?.amount;

        // The same cases as ProposalTotalsTest.
        expect(amount('1.125', '25')).toBe(2813);
        expect(amount('0.5', '0.01')).toBe(1);
        expect(amount('0.499', '0.01')).toBe(0);
        expect(amount('10000', '9000000000')).toBe(9_000_000_000_000_000);
        expect(amount('1', '')).toBeUndefined();
        expect(amount('0', '10')).toBeUndefined();
        expect(amount('1', '-1')).toBeUndefined();
        expect(amount('1', '0')).toBe(0);
    });

    it('sends minor units, or says what to fix in each row', () => {
        expect(
            proposalItemsFrom([
                row({ description: ' Setup ', quantity: '1.5', price: '0' }),
            ]),
        ).toEqual({
            ok: true,
            items: [
                {
                    description: 'Setup',
                    quantity: 1.5,
                    unit_amount: 0,
                    cadence: 'one_time',
                },
            ],
        });
        const good = row();
        const bad = row({ description: ' ', quantity: '0', price: 'x' });
        const result = proposalItemsFrom([good, bad]);
        expect(result).toEqual({
            ok: false,
            errors: {
                [bad.key]: {
                    description: 'Say what this item is.',
                    quantity: 'Enter a number above 0, like 1 or 2.5.',
                    unit_amount: 'Enter what this item costs.',
                },
            },
        });
    });

    it("sorts a refusal onto its rows and names what is no row's", () => {
        const rows = [row(), row()];
        expect(
            proposalItemErrors(
                {
                    'items.1.quantity': ['Too many.'],
                    'items.1.cadence': ['Unknown.'],
                    'items.7.quantity': ['No such row.'],
                    items: ['Too many items.'],
                    valid_until: ['Too late.'],
                },
                rows,
            ),
        ).toEqual({
            rows: {
                [rows[1].key]: { quantity: 'Too many.', cadence: 'Unknown.' },
            },
            other: ['items.7.quantity', 'items', 'valid_until'],
        });
    });

    it('writes a price on one line without adding cadences together', () => {
        expect(proposalPrice(mixedTotals(), 'USD')).toBe(
            '$12,000.00 one-time + $550.00 per month',
        );
        expect(proposalPrice(mixedTotals().slice(1), 'USD')).toBe(
            '$550.00 per month',
        );
        expect(proposalPrice([], 'USD')).toBe('$0.00');
    });
});
