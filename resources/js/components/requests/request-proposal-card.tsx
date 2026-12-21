import { Link } from '@inertiajs/react';
import {
    EngagementAction,
    WITHDRAW_DESCRIPTION,
} from '@/components/agreements/engagement-actions';
import { Badge } from '@/components/ui/badge';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { formatDay } from '@/lib/datetime';
import { statusLabel } from '@/lib/labels';
import { formatMoney } from '@/lib/money';
import type { RequestProposalCard as Proposal } from '@/types/requests';

/**
 * The request's proposal, on either side's request page: what it comes to,
 * how it bills, and where to open it. Every link arrives finished from the
 * server: the team's proposal page, or the page the client reviews and signs
 * it on. A manager can send a draft from here, and withdraw a proposal the
 * client has not answered; accepting and declining happen where every proposal
 * is answered.
 */
export function RequestProposalCard({
    proposal,
    side,
}: {
    proposal: Proposal | null;
    side: 'client' | 'workspace';
}) {
    if (proposal === null) {
        return null;
    }

    const awaitingClient = side === 'client' && proposal.status === 'sent';

    return (
        <Card>
            <CardHeader>
                <CardTitle className="flex flex-wrap items-center gap-2">
                    Proposal
                    <Badge variant={awaitingClient ? 'default' : 'outline'}>
                        {statusLabel(proposal.status)}
                    </Badge>
                </CardTitle>
            </CardHeader>
            <CardContent className="grid grid-cols-1 gap-3 text-sm">
                <p className="font-medium wrap-anywhere">{proposal.title}</p>
                <dl className="grid grid-cols-[auto_minmax(0,1fr)] gap-x-3 gap-y-1">
                    {proposal.billing.map((line) => (
                        <div key={line.label} className="contents">
                            <dt className="text-muted-foreground">
                                {line.label}
                            </dt>
                            <dd className="text-right tabular-nums">
                                {formatMoney(line.amount, proposal.currency)}
                            </dd>
                        </div>
                    ))}
                    {proposal.billing.length !== 1 && (
                        <div className="contents">
                            <dt className="text-muted-foreground">Total</dt>
                            <dd className="text-right font-medium tabular-nums">
                                {formatMoney(
                                    proposal.total_amount,
                                    proposal.currency,
                                )}
                            </dd>
                        </div>
                    )}
                    {proposal.valid_until !== null && (
                        <div className="contents">
                            <dt className="text-muted-foreground">
                                Valid until
                            </dt>
                            <dd className="text-right">
                                {formatDay(proposal.valid_until)}
                            </dd>
                        </div>
                    )}
                </dl>
                {proposal.decline_reason !== null && (
                    <p className="wrap-anywhere whitespace-pre-line">
                        <span className="text-muted-foreground">
                            Declined because:
                        </span>{' '}
                        {proposal.decline_reason}
                    </p>
                )}
                <div className="flex flex-wrap items-center gap-3">
                    {proposal.url !== null && (
                        <Link
                            href={proposal.url}
                            className="w-fit underline underline-offset-4"
                        >
                            {awaitingClient
                                ? 'Review and accept'
                                : 'Open proposal'}
                        </Link>
                    )}
                    {proposal.send !== null && (
                        <EngagementAction
                            href={proposal.send.url}
                            version={proposal.send.version}
                            label="Send proposal"
                            description="The client can then review and accept it from their portal, and this request waits on them."
                        />
                    )}
                    {proposal.withdraw !== null && (
                        <EngagementAction
                            href={proposal.withdraw.href}
                            version={proposal.withdraw.version}
                            label="Withdraw proposal"
                            description={WITHDRAW_DESCRIPTION}
                        />
                    )}
                </div>
            </CardContent>
        </Card>
    );
}
