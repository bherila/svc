import { Head, useForm } from '@inertiajs/react';
import {
    EngagementAction,
    WITHDRAW_DESCRIPTION,
} from '@/components/agreements/engagement-actions';
import AttachmentSharingPanel from '@/components/files/attachment-sharing-panel';
import { ProposalTotals } from '@/components/proposals/proposal-totals';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import WorkspaceShell from '@/layouts/workspace-shell';
import { formatDay, formatTimestamp } from '@/lib/datetime';
import { statusLabel } from '@/lib/labels';
import { SHELL_CONTAINER } from '@/lib/layout';
import { formatMoney } from '@/lib/money';
import { hourlyRate } from '@/lib/proposal-rate';
import { cn } from '@/lib/utils';
import type { AttachmentPanel } from '@/types/files';
import type { ProposalCadenceTotal } from '@/types/proposals';

/**
 * One proposal, and - for the client it was sent to - the decision on it.
 *
 * Acceptance used to sit inline on the portal's home screen, among cards for
 * every project, invoice and agreement the client had. Signing your name is a
 * decision, and a decision offered beside ten other things is one taken without
 * reading it. It gets its own page here, reached from a single line on Home
 * saying something is waiting.
 *
 * The same page serves the operator, who reads it, cannot answer it, and as a
 * manager may withdraw it while it is unanswered. What appears is decided on
 * the server and carried as `accept_href`, `decline` and `withdraw`: the action
 * behind each authorizes independently, because a form nobody rendered is not
 * an authorization check.
 */

/** The longest reason a decline carries (proposals.decline's rule). */
const DECLINE_REASON_MAX = 1000;

type ProposalItem = {
    id: string;
    description: string;
    quantity: string;
    unit_amount: number;
    cadence: string | null;
};

export default function ClientProposalDetail({
    attachment_panel = null,
    proposal,
    items,
    accept_href: acceptHref,
    decline,
    withdraw,
}: {
    attachment_panel?: AttachmentPanel | null;
    company: { id: string; name: string };
    home_href: string;
    proposal: {
        id: string;
        title: string;
        summary: string | null;
        terms: string | null;
        status: string;
        currency: string;
        /** What an hour of time on this work costs; null when it states no rate. */
        hourly_rate_amount: number | null;
        valid_until: string | null;
        sent_at: string | null;
        accepted_at: string | null;
        declined_at: string | null;
        decline_reason: string | null;
        withdrawn_at: string | null;
        /** What it comes to for each cadence; never one sum of them. */
        totals_by_cadence: ProposalCadenceTotal[];
    };
    items: ProposalItem[];
    accept_href: string | null;
    decline: { href: string; version: string } | null;
    withdraw: { href: string; version: string } | null;
}) {
    const form = useForm({ signer_name: '', signer_title: '' });
    const engagementError = (form.errors as Record<string, string | undefined>)
        .engagement;

    return (
        <WorkspaceShell activeModule="home">
            <Head title={proposal.title} />

            <main
                className={cn(SHELL_CONTAINER, 'grid grid-cols-1 gap-6 py-8')}
            >
                <header className="grid grid-cols-1 gap-1">
                    <div className="flex flex-wrap items-center gap-3">
                        <h1 className="min-w-0 text-2xl font-semibold tracking-tight wrap-anywhere">
                            {proposal.title}
                        </h1>
                        <Badge variant="outline">
                            {statusLabel(proposal.status)}
                        </Badge>
                    </div>
                </header>

                {proposal.summary !== null && (
                    <p className="text-sm wrap-anywhere whitespace-pre-line">
                        {proposal.summary}
                    </p>
                )}

                <section>
                    <h2 className="text-sm font-medium tracking-wide text-muted-foreground uppercase">
                        What is proposed
                    </h2>
                    <div className="mt-3 overflow-x-auto">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead className="min-w-64">
                                        Description
                                    </TableHead>
                                    <TableHead>Cadence</TableHead>
                                    <TableHead>Quantity</TableHead>
                                    <TableHead>Unit</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {items.map((item) => (
                                    <TableRow key={item.id}>
                                        <TableCell className="max-w-0 wrap-anywhere whitespace-normal">
                                            {item.description}
                                        </TableCell>
                                        <TableCell>
                                            {statusLabel(
                                                item.cadence ?? 'one_time',
                                            )}
                                        </TableCell>
                                        <TableCell className="tabular-nums">
                                            {item.quantity}
                                        </TableCell>
                                        <TableCell className="tabular-nums">
                                            {formatMoney(
                                                item.unit_amount,
                                                proposal.currency,
                                            )}
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    </div>
                    <div className="mt-3 grid grid-cols-1 gap-1 text-sm">
                        {proposal.totals_by_cadence.length > 1 ? (
                            <>
                                <h3 className="font-medium">Price</h3>
                                <ProposalTotals
                                    totals={proposal.totals_by_cadence}
                                    currency={proposal.currency}
                                />
                            </>
                        ) : (
                            <p>
                                Total{' '}
                                <ProposalTotals
                                    totals={proposal.totals_by_cadence}
                                    currency={proposal.currency}
                                />
                            </p>
                        )}
                        {proposal.hourly_rate_amount !== null && (
                            <p>
                                Time billed by the hour{' '}
                                <span className="font-medium tabular-nums">
                                    {hourlyRate(
                                        proposal.hourly_rate_amount,
                                        proposal.currency,
                                    )}
                                </span>
                            </p>
                        )}
                        {proposal.valid_until !== null && (
                            <p className="text-muted-foreground">
                                Valid until {proposal.valid_until}
                            </p>
                        )}
                    </div>
                </section>

                {proposal.terms !== null && (
                    <section>
                        <h2 className="text-sm font-medium tracking-wide text-muted-foreground uppercase">
                            Terms
                        </h2>
                        <p className="mt-3 text-sm wrap-anywhere whitespace-pre-line">
                            {proposal.terms}
                        </p>
                    </section>
                )}

                {acceptHref !== null && (
                    <Card className="ring-border">
                        <CardContent>
                            <section>
                                <h2 className="font-medium">
                                    Accept this proposal
                                </h2>
                                <form
                                    className="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-[1fr_1fr_auto] sm:items-end"
                                    onSubmit={(event) => {
                                        event.preventDefault();
                                        form.post(acceptHref);
                                    }}
                                >
                                    {engagementError !== undefined && (
                                        <p
                                            role="alert"
                                            className="text-sm text-destructive sm:col-span-3"
                                        >
                                            {engagementError}
                                        </p>
                                    )}
                                    <div className="grid grid-cols-1 gap-2">
                                        <Label htmlFor="signer-name">
                                            Your name
                                        </Label>
                                        <Input
                                            id="signer-name"
                                            value={form.data.signer_name}
                                            onChange={(event) =>
                                                form.setData(
                                                    'signer_name',
                                                    event.target.value,
                                                )
                                            }
                                        />
                                        {form.errors.signer_name !==
                                            undefined && (
                                            <p className="text-sm text-destructive">
                                                {form.errors.signer_name}
                                            </p>
                                        )}
                                    </div>
                                    <div className="grid grid-cols-1 gap-2">
                                        <Label htmlFor="signer-title">
                                            Your title
                                        </Label>
                                        <Input
                                            id="signer-title"
                                            value={form.data.signer_title}
                                            onChange={(event) =>
                                                form.setData(
                                                    'signer_title',
                                                    event.target.value,
                                                )
                                            }
                                        />
                                        {form.errors.signer_title !==
                                            undefined && (
                                            <p className="text-sm text-destructive">
                                                {form.errors.signer_title}
                                            </p>
                                        )}
                                    </div>
                                    <Button
                                        type="submit"
                                        disabled={form.processing}
                                    >
                                        Accept
                                    </Button>
                                </form>
                                {decline !== null && (
                                    <div className="mt-4 flex flex-wrap items-center gap-3 border-t border-border pt-4 text-sm">
                                        <p className="text-muted-foreground">
                                            Not going ahead with it?
                                        </p>
                                        <EngagementAction
                                            href={decline.href}
                                            version={decline.version}
                                            label="Decline proposal"
                                            description="You will not be able to accept it afterwards. They can send you another one."
                                            reason={{
                                                label: 'Reason (optional; they will read it)',
                                                maxLength: DECLINE_REASON_MAX,
                                            }}
                                        />
                                    </div>
                                )}
                            </section>
                        </CardContent>
                    </Card>
                )}

                {proposal.accepted_at !== null && (
                    <p className="text-sm text-muted-foreground">
                        Accepted {formatTimestamp(proposal.accepted_at)}.
                    </p>
                )}
                {proposal.declined_at !== null && (
                    <div className="grid grid-cols-1 gap-1 text-sm">
                        <p className="text-muted-foreground">
                            Declined {formatTimestamp(proposal.declined_at)}.
                        </p>
                        {proposal.decline_reason !== null && (
                            <p className="wrap-anywhere whitespace-pre-line">
                                Reason: {proposal.decline_reason}
                            </p>
                        )}
                    </div>
                )}
                {proposal.withdrawn_at !== null && (
                    <p className="text-sm text-muted-foreground">
                        Withdrawn {formatTimestamp(proposal.withdrawn_at)}.
                    </p>
                )}
                {proposal.status === 'expired' &&
                    proposal.valid_until !== null && (
                        <p className="text-sm text-muted-foreground">
                            This proposal was open until{' '}
                            {formatDay(proposal.valid_until)} and can no longer
                            be accepted.
                        </p>
                    )}
                {withdraw !== null && (
                    <div>
                        <EngagementAction
                            href={withdraw.href}
                            version={withdraw.version}
                            label="Withdraw proposal"
                            description={WITHDRAW_DESCRIPTION}
                        />
                    </div>
                )}
                {attachment_panel && (
                    <AttachmentSharingPanel
                        key={proposal.id}
                        panel={attachment_panel}
                    />
                )}
            </main>
        </WorkspaceShell>
    );
}
