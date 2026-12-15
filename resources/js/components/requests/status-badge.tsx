import { Badge } from '@/components/ui/badge';
import type { RequestStatus } from '@/types/requests';

type Variant = 'default' | 'secondary' | 'outline' | 'destructive';

/**
 * How loudly each status reads. Exhaustive over the status union, so a new
 * status fails type-checking here instead of silently taking a fallback look.
 *
 * Filled where the request waits on the client (a reader scanning the list is
 * looking for exactly those), tinted while work is under way, outlined while
 * it sits with the workspace or is over, and destructive when declined.
 */
const VARIANTS: Record<RequestStatus, Variant> = {
    submitted: 'outline',
    needs_info: 'default',
    reviewing: 'outline',
    proposal_sent: 'default',
    approved: 'secondary',
    in_progress: 'secondary',
    delivered: 'secondary',
    closed: 'outline',
    declined: 'destructive',
    withdrawn: 'outline',
};

/** A request's status, in the words the server chose for it. */
export function RequestStatusBadge({
    status,
    label,
    className,
}: {
    status: RequestStatus;
    label: string;
    className?: string;
}) {
    return (
        <Badge
            variant={VARIANTS[status] ?? 'outline'}
            data-status={status}
            className={className}
        >
            {label}
        </Badge>
    );
}
