import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { useInvoiceMutation } from '@/hooks/use-invoice-mutation';
import { toMinorUnits } from '@/lib/money';

export function PurchaseForm({
    href,
    clientId,
}: {
    href: string;
    clientId: string;
}) {
    const mutation = useInvoiceMutation();
    const [error, setError] = useState('');

    return (
        <Card>
            <CardHeader>
                <CardTitle>Request a prepayment</CardTitle>
            </CardHeader>
            <CardContent>
                <p className="mb-4 text-sm">
                    Payments fund future invoices. They do not reserve hours or
                    guarantee rates.
                </p>
                <form
                    onSubmit={async (event) => {
                        event.preventDefault();
                        const form = event.currentTarget;
                        const data = new FormData(form);
                        const raw = data.get('amount');
                        const amount =
                            typeof raw === 'string' ? toMinorUnits(raw) : null;

                        if (amount === null || amount <= 0) {
                            setError('Enter a positive amount.');

                            return;
                        }

                        setError('');
                        await mutation.submit(
                            'POST',
                            href,
                            {
                                company_id: clientId,
                                currency: data.get('currency'),
                                credit_purchase: {
                                    amount,
                                    can_cover_retainer: data.has('retainer'),
                                    can_cover_expenses: data.has('expenses'),
                                },
                            },
                            () => form.reset(),
                        );
                    }}
                >
                    <fieldset
                        disabled={mutation.locked}
                        className="grid grid-cols-1 items-end gap-4 sm:grid-cols-2 lg:grid-cols-4"
                    >
                        <label>
                            Amount
                            <Input name="amount" inputMode="decimal" required />
                        </label>
                        <label>
                            Currency
                            <Input
                                name="currency"
                                defaultValue="USD"
                                pattern="[A-Z]{3}"
                                required
                            />
                        </label>
                        <label>
                            <input
                                type="checkbox"
                                name="retainer"
                                defaultChecked
                            />{' '}
                            Cover retainers
                        </label>
                        <label>
                            <input
                                type="checkbox"
                                name="expenses"
                                defaultChecked
                            />{' '}
                            Cover expenses
                        </label>
                    </fieldset>
                    {(mutation.error || error) && (
                        <p role="alert">{mutation.error || error}</p>
                    )}
                    {mutation.locked && !mutation.busy && (
                        <Button
                            variant="outline"
                            type="button"
                            onClick={mutation.retry}
                        >
                            Check original request
                        </Button>
                    )}
                    <Button
                        variant="outline"
                        type="submit"
                        className="mt-4"
                        disabled={mutation.locked}
                    >
                        Draft prepayment request
                    </Button>
                </form>
            </CardContent>
        </Card>
    );
}
