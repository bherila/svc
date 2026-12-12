import { useForm } from '@inertiajs/react';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { useInvoiceMutation } from '@/hooks/use-invoice-mutation';
import { formatMoney, toMinorUnits } from '@/lib/money';

type Source = {
    version?: string;
    invoice?: string;
    payment?: string;
    number: string;
    purchased: boolean;
    retainer: boolean;
    expenses: boolean;
    funded: number;
    used: number;
    refunded: number;
    history: {
        number: string;
        amount: number;
        legacy: boolean;
        recorded: string | null;
        revision: number;
    }[];
    available: number;
    reserved: number;
    shortfall: number;
    late: boolean;
    disputed: boolean;
    cancelled: number;
};

export type CreditAccount = {
    currency: string;
    spendable: number;
    deficit: number;
    positions: Source[];
};

function Decision({
    href,
    source,
    action,
    label,
}: {
    href: string;
    source: Pick<Source, 'invoice' | 'payment' | 'version'>;
    action: string;
    label: string;
}) {
    const mutation = useInvoiceMutation();
    const form = useForm({ amount: '', reason: '', credit: '', receipt: '' });

    return (
        <details>
            <summary className="cursor-pointer underline">{label}</summary>
            <form
                className="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2"
                onSubmit={(event) => {
                    event.preventDefault();
                    const amount = toMinorUnits(form.data.amount);

                    if (amount === null || amount <= 0) {
                        form.setError('amount', 'Enter a positive amount.');

                        return;
                    }

                    void mutation.submit(
                        'POST',
                        href,
                        {
                            receipt: form.data.receipt || null,
                            expected_version: source.version,
                            invoice: source.invoice,
                            payment: source.payment,
                            reason: form.data.reason,
                            amount,
                            action,
                        },
                        () => form.reset(),
                    );
                }}
            >
                <label>
                    Amount
                    <Input
                        inputMode="decimal"
                        required
                        value={form.data.amount}
                        onChange={(e) => form.setData('amount', e.target.value)}
                    />
                </label>
                {action === 'recovery' && (
                    <label>
                        Recovery payment ID
                        <Input
                            required
                            value={form.data.receipt}
                            onChange={(e) =>
                                form.setData('receipt', e.target.value)
                            }
                        />
                    </label>
                )}
                <label>
                    Reason
                    <Input
                        maxLength={500}
                        required
                        value={form.data.reason}
                        onChange={(e) => form.setData('reason', e.target.value)}
                    />
                </label>
                <Button
                    type="submit"
                    variant="outline"
                    disabled={mutation.locked}
                >
                    {label}
                </Button>
                {mutation.error && <p role="alert">{mutation.error}</p>}
                {mutation.locked && !mutation.busy && (
                    <Button
                        type="button"
                        variant="outline"
                        onClick={mutation.retry}
                    >
                        Check original request
                    </Button>
                )}
                {Object.values(form.errors).map((message) => (
                    <p role="alert" key={message}>
                        {message}
                    </p>
                ))}
            </form>
        </details>
    );
}

export function CreditAccounts({
    accounts,
    href,
}: {
    accounts: CreditAccount[];
    href: string | null;
}) {
    return accounts.map((account) => {
        const money = (amount: number) => formatMoney(amount, account.currency);
        const unspent = account.positions.reduce(
            (sum, source) => sum + source.available + source.reserved,
            0,
        );

        return (
            <Card key={account.currency} className="wrap-anywhere">
                <CardHeader>
                    <CardTitle>
                        Current account credit · {account.currency}
                    </CardTitle>
                </CardHeader>
                <CardContent className="grid grid-cols-1 gap-3">
                    <p>
                        Unspent {money(unspent)} · Available for eligible
                        invoices {money(account.spendable)}
                    </p>
                    {account.deficit > 0 && (
                        <p role="status">
                            Spending paused. Previously applied funding of{' '}
                            {money(account.deficit)} needs review. Net position{' '}
                            {money(unspent - account.deficit)}.
                        </p>
                    )}
                    {account.positions.map((source, index) => (
                        <section
                            key={
                                source.payment
                                    ? source.payment + String(source.purchased)
                                    : index
                            }
                            className="grid grid-cols-1 gap-2 border-t pt-3"
                        >
                            <h3 className="font-medium">
                                {source.number} ·{' '}
                                {source.purchased
                                    ? 'Prepayment'
                                    : 'Overpayment'}
                            </h3>
                            <p>
                                Service charges
                                {source.retainer ? ', retainers' : ''}
                                {source.expenses ? ', expenses' : ''}
                            </p>
                            <p>
                                Funded {money(source.funded)} · Used{' '}
                                {money(source.used)} · Unreserved{' '}
                                {money(source.available)} · Reserved{' '}
                                {money(source.reserved)}
                            </p>
                            {source.refunded > 0 && source.purchased && (
                                <p>
                                    Returned on this payment{' '}
                                    {money(source.refunded)}
                                </p>
                            )}
                            {source.history.length > 0 && (
                                <details>
                                    <summary>
                                        Invoices using this balance
                                    </summary>
                                    <ul>
                                        {source.history.map((entry, i) => (
                                            <li key={i}>
                                                {entry.number} · revision{' '}
                                                {entry.revision} ·{' '}
                                                {entry.amount < 0
                                                    ? 'Restored'
                                                    : 'Applied'}{' '}
                                                {money(Math.abs(entry.amount))}
                                                {entry.legacy
                                                    ? ' · Reconstructed'
                                                    : ''}
                                                {entry.recorded
                                                    ? ' · Recorded ' +
                                                      entry.recorded +
                                                      ' UTC'
                                                    : ''}
                                            </li>
                                        ))}
                                    </ul>
                                </details>
                            )}
                            {source.late && (
                                <p>
                                    Received after cancellation. Held for refund
                                    review.
                                </p>
                            )}
                            {source.disputed && (
                                <p>
                                    Payment disputed. Funds are unavailable
                                    pending resolution.
                                </p>
                            )}
                            {source.shortfall > 0 && (
                                <p>
                                    {source.disputed
                                        ? 'At risk'
                                        : 'Funding shortfall'}{' '}
                                    {money(source.shortfall)}
                                </p>
                            )}
                            {href &&
                                (source.purchased || source.shortfall > 0) && (
                                    <>
                                        {source.purchased && (
                                            <p>
                                                Payment {source.payment}.
                                                Preparing a refund reserves
                                                funds. Return money separately
                                                and record the refund against
                                                this payment.
                                            </p>
                                        )}
                                        {source.purchased &&
                                            source.available > 0 &&
                                            account.deficit === 0 && (
                                                <Decision
                                                    href={href}
                                                    source={source}
                                                    action="reserve"
                                                    label="Prepare refund"
                                                />
                                            )}
                                        {source.reserved > 0 &&
                                            !source.late && (
                                                <Decision
                                                    href={href}
                                                    source={source}
                                                    action="release"
                                                    label="Release reservation"
                                                />
                                            )}
                                        {source.shortfall > 0 &&
                                            !source.disputed && (
                                                <Decision
                                                    href={href}
                                                    source={source}
                                                    action="recovery"
                                                    label="Link recovery payment"
                                                />
                                            )}
                                        {source.shortfall > 0 &&
                                            !source.disputed && (
                                                <Decision
                                                    href={href}
                                                    source={source}
                                                    action="writeoff"
                                                    label="Record writeoff"
                                                />
                                            )}
                                    </>
                                )}
                        </section>
                    ))}
                </CardContent>
            </Card>
        );
    });
}

export type CreditRequest = {
    invoice: string;
    version: string;
    number: string;
    currency: string;
    purchase: boolean;
    draft: boolean;
    requested: number;
    paid: number;
    outstanding: number;
    cancelled: number;
    retainer: boolean;
    expenses: boolean;
    unspent: number;
    eligible: number;
    ambiguous: boolean;
};

export function RequestDetail({
    request,
    href,
}: {
    request: CreditRequest;
    href: string;
}) {
    const mutation = useInvoiceMutation();
    const money = (value: number) => formatMoney(value, request.currency);

    return (
        <Card className="wrap-anywhere">
            <CardHeader>
                <CardTitle>
                    {request.number} ·{' '}
                    {request.purchase
                        ? 'Prepayment request'
                        : 'Draft credit preview'}
                </CardTitle>
            </CardHeader>
            <CardContent className="grid grid-cols-1 gap-3">
                {request.purchase ? (
                    <p>
                        Requested {money(request.requested)} · Paid{' '}
                        {money(request.paid)} · Cancelled{' '}
                        {money(request.cancelled)} · Outstanding{' '}
                        {money(request.outstanding)}
                    </p>
                ) : (
                    <p>
                        Unreserved {money(request.unspent)} · Eligible now{' '}
                        {money(request.eligible)}
                    </p>
                )}
                {request.ambiguous && (
                    <p>
                        We cannot match a discount to its charges. Only
                        unrestricted credit can apply.
                    </p>
                )}
                {request.draft && (
                    <form
                        className="flex flex-wrap items-center gap-4"
                        onSubmit={(e) => {
                            e.preventDefault();
                            const data = new FormData(e.currentTarget);
                            void mutation.submit('POST', href, {
                                invoice: request.invoice,
                                expected_version: request.version,
                                ...(request.purchase
                                    ? {
                                          action: 'terms',
                                          reason: 'Update draft permissions',
                                          can_cover_retainer:
                                              data.has('retainer'),
                                          can_cover_expenses:
                                              data.has('expenses'),
                                      }
                                    : {
                                          action: 'refresh',
                                          reason: 'Refresh draft settlement',
                                      }),
                            });
                        }}
                    >
                        {request.purchase && (
                            <>
                                <label>
                                    <input
                                        type="checkbox"
                                        name="retainer"
                                        disabled={mutation.locked}
                                        defaultChecked={request.retainer}
                                    />{' '}
                                    Cover retainers
                                </label>
                                <label>
                                    <input
                                        type="checkbox"
                                        name="expenses"
                                        disabled={mutation.locked}
                                        defaultChecked={request.expenses}
                                    />{' '}
                                    Cover expenses
                                </label>
                            </>
                        )}
                        <Button
                            type="submit"
                            variant="outline"
                            disabled={mutation.locked}
                        >
                            {request.purchase
                                ? 'Save permissions'
                                : 'Refresh draft credit'}
                        </Button>
                        {mutation.error && <p role="alert">{mutation.error}</p>}
                        {mutation.locked && !mutation.busy && (
                            <Button
                                variant="outline"
                                type="button"
                                onClick={mutation.retry}
                            >
                                Check original request
                            </Button>
                        )}
                    </form>
                )}
                {request.purchase &&
                    !request.draft &&
                    request.outstanding > 0 && (
                        <Decision
                            href={href}
                            source={request}
                            action="cancel"
                            label="Cancel unfunded amount"
                        />
                    )}
            </CardContent>
        </Card>
    );
}
