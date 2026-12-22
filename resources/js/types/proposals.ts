/**
 * What a proposal comes to for one billing cadence, as the server totals it
 * (`ProposalTotals`). The label follows the amount: "$500.00 per month".
 * Amounts of different cadences are never added together for a reader.
 */
export interface ProposalCadenceTotal {
    cadence: string; // stored enum: one_time | monthly | quarterly | semi_annual | annual; print the label
    label: string;
    amount: number; // minor units
}
/** What a proposal's items may be, from the rule that accepts them. */
export interface ProposalItemOptions {
    max: number; // the most items one proposal takes
    cadences: { value: string; label: string; price_label: string }[]; // in the order totals are read; price_label is a total's label
}
