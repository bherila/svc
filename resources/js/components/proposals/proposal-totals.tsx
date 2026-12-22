import { formatMoney } from '@/lib/money';
import { cn } from '@/lib/utils';
import type { ProposalCadenceTotal } from '@/types/proposals';

/**
 * What a proposal comes to. One cadence reads as a phrase, "$500.00 per
 * month"; several read as a list with an amount each. There is no sum of them:
 * a one-time fee and a monthly fee are not one price.
 */
export function ProposalTotals({
    totals,
    currency,
    className,
}: {
    totals: ProposalCadenceTotal[];
    currency: string;
    className?: string;
}) {
    if (totals.length === 0) {
        return (
            <span className="font-medium tabular-nums">
                {formatMoney(0, currency)}
            </span>
        );
    }

    if (totals.length === 1) {
        return <CadenceTotal total={totals[0]} currency={currency} />;
    }

    return (
        <ul className={cn('grid min-w-0 grid-cols-1 gap-1', className)}>
            {totals.map((total) => (
                <li key={total.cadence}>
                    <CadenceTotal total={total} currency={currency} />
                </li>
            ))}
        </ul>
    );
}

function CadenceTotal({
    total,
    currency,
}: {
    total: ProposalCadenceTotal;
    currency: string;
}) {
    return (
        <span className="wrap-anywhere">
            <span className="font-medium tabular-nums">
                {formatMoney(total.amount, currency)}
            </span>{' '}
            {total.label}
        </span>
    );
}
