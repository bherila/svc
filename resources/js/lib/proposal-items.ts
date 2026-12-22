import { formatMoney, toMinorUnits } from '@/lib/money';
import type {
    ProposalCadenceTotal,
    ProposalItemOptions,
} from '@/types/proposals';

/** One item as typed. `key` names the row for as long as it is on screen. */
export type ProposalItemRow = {
    key: string;
    description: string;
    quantity: string;
    price: string;
    cadence: string;
};

/** The fields the API names in a refusal: `items.2.unit_amount`. */
export type ProposalItemField =
    'description' | 'quantity' | 'unit_amount' | 'cadence';

/** What is wrong with each row, by its key, so removing a row moves no message. */
export type ProposalItemErrors = Record<
    string,
    Partial<Record<ProposalItemField, string>>
>;

/** An item as `requests.proposal.draft` takes it. */
export type ProposalItemInput = {
    description: string;
    quantity: number;
    unit_amount: number;
    cadence: string;
};

let rowsMade = 0;

export function newProposalItem(
    cadence: string,
    description = '',
): ProposalItemRow {
    rowsMade += 1;

    return {
        key: `item-${rowsMade}`,
        description,
        quantity: '1',
        price: '',
        cadence,
    };
}

/** A typed quantity in thousandths, which is what is stored, or null when it is not one above zero. */
export function toThousandths(value: string): number | null {
    const typed = value.trim();

    if (!/^(\d+(\.\d{0,3})?|\.\d{1,3})$/.test(typed)) {
        return null;
    }

    const thousandths = Math.round(Number(typed) * 1000);

    return thousandths > 0 ? thousandths : null;
}

function unitAmount(row: ProposalItemRow): number | null {
    const amount = toMinorUnits(row.price);

    return amount === null || amount < 0 ? null : amount;
}

/**
 * The rows as the API takes them, or what to fix in each. Only what the form
 * can tell without the server: every bound is the server's to state.
 */
export function proposalItemsFrom(
    rows: ProposalItemRow[],
):
    | { ok: true; items: ProposalItemInput[] }
    | { ok: false; errors: ProposalItemErrors } {
    const items: ProposalItemInput[] = [];
    const errors: ProposalItemErrors = {};

    for (const row of rows) {
        const description = row.description.trim();
        const thousandths = toThousandths(row.quantity);
        const amount = unitAmount(row);

        if (description === '' || thousandths === null || amount === null) {
            errors[row.key] = {
                ...(description === ''
                    ? { description: 'Say what this item is.' }
                    : {}),
                ...(thousandths === null
                    ? {
                          quantity: 'Enter a number above 0, like 1 or 2.5.',
                      }
                    : {}),
                ...(amount === null
                    ? { unit_amount: 'Enter what this item costs.' }
                    : {}),
            };

            continue;
        }

        items.push({
            description,
            quantity: thousandths / 1000,
            unit_amount: amount,
            cadence: row.cadence,
        });
    }

    return Object.keys(errors).length === 0
        ? { ok: true, items }
        : { ok: false, errors };
}

/**
 * Sort a refusal's `items.N.field` messages onto the rows that were sent, and
 * name the errors that belong to no row's field.
 */
export function proposalItemErrors(
    errors: Record<string, string[]>,
    rows: ProposalItemRow[],
): { rows: ProposalItemErrors; other: string[] } {
    const byRow: ProposalItemErrors = {};
    const other: string[] = [];

    for (const [name, messages] of Object.entries(errors)) {
        const match =
            /^items\.(\d+)\.(description|quantity|unit_amount|cadence)$/.exec(
                name,
            );
        const row = match === null ? undefined : rows[Number(match[1])];

        if (match === null || row === undefined) {
            other.push(name);
        } else {
            byRow[row.key] = {
                ...byRow[row.key],
                [match[2] as ProposalItemField]: messages[0],
            };
        }
    }

    return { rows: byRow, other };
}

/**
 * What the rows come to so far, for each cadence, priced as the server prices
 * the proposal (`ProposalTotals`): each item to the nearest minor unit, half
 * up. A row still missing its price or quantity counts for nothing yet.
 */
export function draftTotals(
    rows: ProposalItemRow[],
    cadences: ProposalItemOptions['cadences'],
): ProposalCadenceTotal[] {
    const amounts = new Map<string, number>();

    for (const row of rows) {
        const thousandths = toThousandths(row.quantity);
        const amount = unitAmount(row);

        if (thousandths !== null && amount !== null) {
            const whole = Math.floor(thousandths / 1000) * amount;
            const part = Math.floor(
                ((thousandths % 1000) * amount + 500) / 1000,
            );
            amounts.set(
                row.cadence,
                (amounts.get(row.cadence) ?? 0) + whole + part,
            );
        }
    }

    return cadences.flatMap((cadence) => {
        const amount = amounts.get(cadence.value);

        return amount === undefined
            ? []
            : [{ cadence: cadence.value, label: cadence.price_label, amount }];
    });
}

/** A proposal's price on one line: "$1,200.00 one-time + $500.00 per month". */
export function proposalPrice(
    totals: ProposalCadenceTotal[],
    currency: string,
): string {
    return totals.length === 0
        ? formatMoney(0, currency)
        : totals
              .map(
                  (total) =>
                      `${formatMoney(total.amount, currency)} ${total.label}`,
              )
              .join(' + ');
}
