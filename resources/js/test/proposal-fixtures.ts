import type {
    ProposalCadenceTotal,
    ProposalItemOptions,
} from '@/types/proposals';

/** What the server sends the draft form (`RequestProposals::itemOptions()`). */
export function itemOptions(
    overrides: Partial<ProposalItemOptions> = {},
): ProposalItemOptions {
    return {
        max: 100,
        cadences: [
            {
                value: 'one_time',
                label: 'Fixed fee, once',
                price_label: 'one-time',
            },
            { value: 'monthly', label: 'Monthly', price_label: 'per month' },
            {
                value: 'quarterly',
                label: 'Quarterly',
                price_label: 'per quarter',
            },
            {
                value: 'semi_annual',
                label: 'Every six months',
                price_label: 'every six months',
            },
            { value: 'annual', label: 'Yearly', price_label: 'per year' },
        ],
        ...overrides,
    };
}

/** A one-time fee beside a monthly one: $12,000.00 and $550.00, never $12,550.00. */
export function mixedTotals(): ProposalCadenceTotal[] {
    return [
        { cadence: 'one_time', label: 'one-time', amount: 1200000 },
        { cadence: 'monthly', label: 'per month', amount: 55000 },
    ];
}
