import { CheckIcon } from 'lucide-react';
import { cn } from '@/lib/utils';
import type { RequestStep } from '@/types/requests';

/**
 * Where a request is on its way from submitted to delivered.
 *
 * The steps arrive from the server, already marked done, current or upcoming;
 * side exits (declined, withdrawn) are not steps, the status badge says them.
 */
export function RequestSteps({ steps }: { steps: RequestStep[] }) {
    if (steps.length === 0) {
        return null;
    }

    return (
        <ol aria-label="Progress" className="flex flex-wrap gap-1.5 text-xs">
            {steps.map((step) => (
                <li
                    key={step.key}
                    aria-current={step.state === 'current' ? 'step' : undefined}
                    data-state={step.state}
                    className={cn(
                        'inline-flex items-center gap-1 rounded-full px-2.5 py-1',
                        step.state === 'done' &&
                            'bg-muted text-muted-foreground',
                        step.state === 'current' &&
                            'bg-primary font-medium text-primary-foreground',
                        step.state === 'upcoming' &&
                            'text-muted-foreground ring-1 ring-border',
                    )}
                >
                    {step.state === 'done' && (
                        <CheckIcon aria-hidden="true" className="size-3" />
                    )}
                    {step.label}
                    {step.state === 'done' && (
                        <span className="sr-only"> (done)</span>
                    )}
                </li>
            ))}
        </ol>
    );
}
