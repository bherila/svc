import { FormField } from '@/components/form-field';
import { Input } from '@/components/ui/input';
import { rateText } from '@/lib/proposal-rate';

/**
 * A new proposal's hourly rate: optional, and prefilled from the client's
 * active retainer when it has one (`retainerRate`, from the server). Text rather
 * than a number input, so a mistyped rate is refused instead of read as blank.
 */
export function ProposalRateField({
    value,
    onChange,
    currency,
    retainerRate,
    error,
    disabled = false,
}: {
    value: string;
    onChange: (value: string) => void;
    currency: string;
    retainerRate: number | null;
    error?: string;
    disabled?: boolean;
}) {
    return (
        <FormField
            label={`Hourly rate (${currency}, optional)`}
            hint={
                retainerRate !== null && value === rateText(retainerRate)
                    ? "What an hour of time on this work costs. This is the client's retainer rate; change it, or clear it for no rate."
                    : 'What an hour of time on this work costs. Leave it blank for no rate.'
            }
            error={error}
        >
            {(id, aria) => (
                <Input
                    id={id}
                    {...aria}
                    inputMode="decimal"
                    disabled={disabled}
                    value={value}
                    onChange={(event) => onChange(event.target.value)}
                />
            )}
        </FormField>
    );
}
