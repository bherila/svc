import { PlusIcon, Trash2Icon } from 'lucide-react';
import { useEffect, useRef } from 'react';
import { FormField } from '@/components/form-field';
import { ProposalTotals } from '@/components/proposals/proposal-totals';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { OptionSelect } from '@/components/ui/option-select';
import { draftTotals, newProposalItem } from '@/lib/proposal-items';
import type { ProposalItemErrors, ProposalItemRow } from '@/lib/proposal-items';
import type { ProposalItemOptions } from '@/types/proposals';

/**
 * A proposal's items, each with its own cadence, and what they come to so far.
 *
 * Adding a row moves focus to its description, and removing one moves focus to
 * the row that took its place (or the last one), so a keyboard or screen
 * reader user is never left on a control that has gone. The last row cannot be
 * removed: a proposal without an item is not one.
 */
export function ProposalItemsEditor({
    rows,
    onChange,
    errors,
    options,
    currency,
    disabled = false,
}: {
    rows: ProposalItemRow[];
    onChange: (rows: ProposalItemRow[]) => void;
    errors: ProposalItemErrors;
    options: ProposalItemOptions;
    currency: string;
    disabled?: boolean;
}) {
    const list = useRef<HTMLDivElement>(null);
    /** The row whose first field takes focus once it is drawn. */
    const focusNext = useRef<string | null>(null);
    const full = rows.length >= options.max;
    const totals = draftTotals(rows, options.cadences);

    useEffect(() => {
        const key = focusNext.current;

        if (key !== null) {
            focusNext.current = null;
            list.current
                ?.querySelector<HTMLElement>(`[data-item="${key}"] input`)
                ?.focus();
        }
    }, [rows]);

    const change = (key: string, changed: Partial<ProposalItemRow>) =>
        onChange(
            rows.map((row) => (row.key === key ? { ...row, ...changed } : row)),
        );
    const add = () => {
        // The cadence above is likelier to be wanted again than any default.
        const row = newProposalItem(
            rows.at(-1)?.cadence ?? options.cadences[0].value,
        );
        focusNext.current = row.key;
        onChange([...rows, row]);
    };
    const remove = (index: number) => {
        const rest = rows.filter((_, at) => at !== index);
        focusNext.current = rest[Math.min(index, rest.length - 1)].key;
        onChange(rest);
    };

    return (
        <div ref={list} className="grid min-w-0 grid-cols-1 gap-3">
            {rows.map((row, index) => (
                <fieldset
                    key={row.key}
                    data-item={row.key}
                    className="grid min-w-0 grid-cols-1 gap-3 rounded-lg border border-border p-3"
                >
                    <legend className="px-1 text-xs text-muted-foreground">
                        Item {index + 1}
                    </legend>
                    <FormField
                        label="Description"
                        error={errors[row.key]?.description}
                    >
                        {(id, aria) => (
                            <Input
                                id={id}
                                {...aria}
                                disabled={disabled}
                                value={row.description}
                                onChange={(event) =>
                                    change(row.key, {
                                        description: event.target.value,
                                    })
                                }
                            />
                        )}
                    </FormField>
                    <div className="grid grid-cols-2 items-start gap-3 sm:grid-cols-[7rem_minmax(0,1fr)_minmax(0,1fr)]">
                        <FormField
                            label="Quantity"
                            error={errors[row.key]?.quantity}
                        >
                            {(id, aria) => (
                                <Input
                                    id={id}
                                    {...aria}
                                    inputMode="decimal"
                                    disabled={disabled}
                                    value={row.quantity}
                                    onChange={(event) =>
                                        change(row.key, {
                                            quantity: event.target.value,
                                        })
                                    }
                                />
                            )}
                        </FormField>
                        <FormField
                            label={`Price each (${currency})`}
                            error={errors[row.key]?.unit_amount}
                        >
                            {(id, aria) => (
                                <Input
                                    id={id}
                                    {...aria}
                                    inputMode="decimal"
                                    disabled={disabled}
                                    value={row.price}
                                    onChange={(event) =>
                                        change(row.key, {
                                            price: event.target.value,
                                        })
                                    }
                                />
                            )}
                        </FormField>
                        <FormField
                            label="Billing"
                            className="col-span-2 sm:col-span-1"
                            error={errors[row.key]?.cadence}
                        >
                            {(id, aria) => (
                                <OptionSelect
                                    id={id}
                                    {...aria}
                                    disabled={disabled}
                                    value={row.cadence}
                                    options={options.cadences}
                                    onValueChange={(cadence) =>
                                        change(row.key, { cadence })
                                    }
                                />
                            )}
                        </FormField>
                    </div>
                    {rows.length > 1 && (
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            className="w-fit justify-self-end pointer-coarse:min-h-11"
                            aria-label={`Remove item ${index + 1}`}
                            disabled={disabled}
                            onClick={() => remove(index)}
                        >
                            <Trash2Icon aria-hidden />
                            Remove
                        </Button>
                    )}
                </fieldset>
            ))}
            <div className="flex flex-wrap items-center gap-x-3 gap-y-1">
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    className="pointer-coarse:min-h-11"
                    disabled={disabled || full}
                    onClick={add}
                >
                    <PlusIcon aria-hidden />
                    Add item
                </Button>
                {full && (
                    <p className="text-xs text-muted-foreground">
                        A proposal takes up to {options.max} items.
                    </p>
                )}
            </div>
            <div
                role="status"
                aria-label="Proposal total"
                className="grid min-w-0 grid-cols-1 gap-1 rounded-md bg-muted p-2"
            >
                {totals.length === 0 ? (
                    <p>Enter a price to see what this comes to.</p>
                ) : (
                    <>
                        <p>This proposal comes to</p>
                        <ProposalTotals totals={totals} currency={currency} />
                    </>
                )}
            </div>
        </div>
    );
}
