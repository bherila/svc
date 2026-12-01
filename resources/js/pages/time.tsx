import { Head, Link } from '@inertiajs/react';
import {
    CheckIcon,
    MessageSquareWarningIcon,
    PencilIcon,
    PlusIcon,
    Trash2Icon,
    Undo2Icon,
} from 'lucide-react';
import { useMemo, useState } from 'react';
import { SettleDisputeDialog } from '@/components/disputes/settle-dispute-dialog';
import { InvoiceSelectionDialog } from '@/components/time/invoice-selection-dialog';
import { TimeEntryDescription } from '@/components/time/time-entry-description';
import { TimeEntryDialog } from '@/components/time/time-entry-dialog';
import {
    AlertDialog,
    AlertDialogAction,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader } from '@/components/ui/card';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import WorkspaceShell from '@/layouts/workspace-shell';
import { apiRequest } from '@/lib/api';
import { formatShortDay } from '@/lib/datetime';
import { statusLabel } from '@/lib/labels';
import { SHELL_CONTAINER } from '@/lib/layout';
import { refreshPageProps } from '@/lib/refresh-page-props';
import { formatDecimalHours, formatHours } from '@/lib/time';
import { cn } from '@/lib/utils';
import type {
    Capacity,
    Month,
    TimeEntry,
    TimeSheetProps,
} from '@/types/time-sheet';

/** What the row's badge should say, and where it links. */
function stateOf(entry: TimeEntry): {
    label: string;
    variant: 'default' | 'secondary' | 'outline' | 'destructive';
    className?: string;
    href?: string;
} {
    // A client's dispute outranks where the entry is: it is what the operator
    // has to act on (docs/ux-overhaul.md 7b″).
    if (entry.client_review.state === 'disputed') {
        return {
            label: statusLabel(entry.client_review.state),
            variant: 'secondary',
            // The destructive tint fails contrast on a badge; spelled out, as
            // the other states are.
            className:
                'bg-red-100 text-red-900 dark:bg-red-950 dark:text-red-200',
        };
    }

    if (entry.client_review.state === 'written_off') {
        return {
            label: statusLabel(entry.client_review.state),
            variant: 'outline',
        };
    }

    if (entry.invoice !== null) {
        const sent = entry.invoice.status !== 'draft';

        return {
            label: sent ? 'Invoiced' : 'Upcoming',
            variant: 'secondary',
            className: sent
                ? 'bg-emerald-100 text-emerald-900 dark:bg-emerald-950 dark:text-emerald-200'
                : 'bg-sky-100 text-sky-900 dark:bg-sky-950 dark:text-sky-200',
        };
    }

    if (entry.status === 'approved') {
        return { label: 'Approved', variant: 'secondary' };
    }

    return { label: 'Draft', variant: 'outline' };
}

/** Hours with the sign shown, so a deduction reads as one. */
function signedHours(hours: number): string {
    const sign = hours < 0 ? '\u2212' : '';

    return `${sign}${formatDecimalHours(Math.abs(hours))} h`;
}

/**
 * One line of the capacity breakdown: what it is, and how many hours.
 *
 * The figures used to run together in prose - "10.00 h this cycle + 4.00 h
 * carried in", "8.00 h left · 4.00 h rollover" - which reads as a sentence and
 * not as arithmetic. Labelled and right-aligned, the column adds up on the
 * page, which is the only way a reader can check it.
 */
function CapacityLine({
    label,
    value,
    emphasis = 'normal',
}: {
    label: string;
    value: string;
    emphasis?: 'normal' | 'total' | 'over';
}) {
    return (
        <div className="flex items-baseline justify-between gap-3 text-xs">
            <span
                className={cn(
                    'wrap-anywhere',
                    emphasis === 'over'
                        ? 'text-destructive'
                        : emphasis === 'total'
                          ? 'font-medium text-foreground'
                          : 'text-muted-foreground',
                )}
            >
                {label}
            </span>
            <span
                className={cn(
                    'shrink-0 tabular-nums',
                    emphasis === 'over'
                        ? 'text-destructive'
                        : emphasis === 'total'
                          ? 'font-medium text-foreground'
                          : 'text-muted-foreground',
                )}
            >
                {value}
            </span>
        </div>
    );
}

function CapacityStrip({ capacity }: { capacity: Capacity[] }) {
    if (capacity.length === 0) {
        return null;
    }

    return (
        <div className="grid grid-cols-1 gap-2">
            <div className="flex flex-wrap gap-3">
                {capacity.map((row, index) => {
                    const over = row.over_hours > 0;
                    // A cadence anchored mid-month puts two cycles in one
                    // month, so the agreement name does not identify a row -
                    // neither as a key nor to the reader looking at two
                    // strips under the same heading.
                    const shareTheName =
                        capacity.filter(
                            (other) => other.agreement === row.agreement,
                        ).length > 1;
                    const used = row.worked_hours;
                    const available = row.available_hours;
                    const fraction =
                        available > 0
                            ? Math.min(1, used / available)
                            : used > 0
                              ? 1
                              : 0;
                    // The balance is the whole bank, and part of it may be
                    // older hours on their way out - or, on the other side of
                    // zero, debt this cycle did not create. Either way the
                    // reader wants to know which part of the number is not
                    // this cycle's doing.
                    const carriedDebt = Math.max(
                        0,
                        row.carried_deficit_hours - row.over_hours,
                    );
                    // An agreement whose unused hours expire has no carryover
                    // to state a balance of. Calling the closing figure one
                    // put the word directly above the sentence denying it.
                    const carriesForward =
                        row.rollover_months !== null && row.rollover_months > 0;

                    return (
                        <Card
                            key={`${row.agreement}-${row.cycle_start}-${index}`}
                            // Bounded as well as flexible: a labelled figure
                            // and its value on one row are only readable near
                            // each other, and a single agreement on a wide
                            // screen otherwise stretched the pair a thousand
                            // pixels apart.
                            className="max-w-md min-w-64 flex-1 bg-muted/40"
                        >
                            <CardContent>
                                {/*
                                 * Wrapped, not truncated. The title is what tells
                                 * two cards apart, and capping the card's width
                                 * made `truncate` clip it on a page with room to
                                 * spare - with the full value nowhere. Truncation
                                 * is for an identity string in fixed chrome that
                                 * is one click from its full form; this is neither.
                                 */}
                                <p className="text-xs font-medium wrap-anywhere text-muted-foreground">
                                    {row.agreement}
                                    {shareTheName && row.cycle_start !== '' && (
                                        <span className="ml-1 font-normal">
                                            · cycle from{' '}
                                            {formatShortDay(row.cycle_start)}
                                        </span>
                                    )}
                                </p>
                                <p className="mt-1 font-medium tabular-nums">
                                    <span
                                        className={
                                            over
                                                ? 'text-destructive'
                                                : undefined
                                        }
                                    >
                                        {formatDecimalHours(used)}
                                    </span>
                                    <span className="text-muted-foreground">
                                        {' '}
                                        / {formatDecimalHours(available)} h
                                    </span>
                                </p>
                                <div className="mt-2 h-1.5 overflow-hidden rounded-full bg-border">
                                    <div
                                        className={cn(
                                            'h-full rounded-full',
                                            over
                                                ? 'bg-destructive'
                                                : 'bg-emerald-500',
                                        )}
                                        style={{ width: `${fraction * 100}%` }}
                                    />
                                </div>
                                {/*
                                 * Where the availability came from. The ledger has
                                 * computed these since the port and the screen
                                 * showed none of them, so a month living on hours
                                 * carried in read exactly like one with a large
                                 * retainer - and the hours spent repaying an
                                 * earlier overrun were invisible, which left the
                                 * headline figure with no derivation at all.
                                 */}
                                <div className="mt-3 grid grid-cols-1 gap-1">
                                    <CapacityLine
                                        label="Included this cycle"
                                        value={`${formatDecimalHours(row.retainer_hours)} h`}
                                    />
                                    {row.spent_earlier_in_cycle_hours > 0 && (
                                        <CapacityLine
                                            label="Used earlier in this cycle"
                                            value={signedHours(
                                                -row.spent_earlier_in_cycle_hours,
                                            )}
                                        />
                                    )}
                                    {row.deficit_offset_hours > 0 && (
                                        <CapacityLine
                                            label="Repaid earlier overrun"
                                            value={signedHours(
                                                -row.deficit_offset_hours,
                                            )}
                                            emphasis="over"
                                        />
                                    )}
                                    {row.rollover_in_hours > 0 && (
                                        <CapacityLine
                                            label="Carried in"
                                            value={signedHours(
                                                row.rollover_in_hours,
                                            )}
                                        />
                                    )}
                                    <div className="mt-0.5 border-t border-border pt-1">
                                        <CapacityLine
                                            label="Available"
                                            value={`${formatDecimalHours(available)} h`}
                                            emphasis="total"
                                        />
                                    </div>
                                    <CapacityLine
                                        label="Used"
                                        value={signedHours(-used)}
                                        emphasis={over ? 'over' : 'normal'}
                                    />
                                    {/*
                                     * The one figure that says where the agreement
                                     * stands. Unused hours, unspent carry-in and a
                                     * deficit were three separate numbers on this
                                     * card, and no arrangement of them told a
                                     * reader whether the client was ahead of the
                                     * retainer or behind it.
                                     */}
                                    <div className="mt-0.5 border-t border-border pt-1">
                                        <CapacityLine
                                            label={
                                                carriesForward
                                                    ? 'Carryover balance'
                                                    : 'Closing balance'
                                            }
                                            value={signedHours(
                                                row.balance_hours,
                                            )}
                                            emphasis={
                                                row.balance_hours < 0
                                                    ? 'over'
                                                    : 'total'
                                            }
                                        />
                                    </div>
                                </div>
                                {row.balance_hours >= 0 &&
                                    row.remaining_rollover > 0 && (
                                        <p className="mt-1 text-xs text-muted-foreground tabular-nums">
                                            Including{' '}
                                            {formatDecimalHours(
                                                row.remaining_rollover,
                                            )}{' '}
                                            h carried in from earlier cycles.
                                        </p>
                                    )}
                                {row.balance_hours < 0 && carriedDebt > 0 && (
                                    <p className="mt-1 text-xs text-muted-foreground tabular-nums">
                                        Including{' '}
                                        {formatDecimalHours(carriedDebt)} h owed
                                        from earlier cycles.
                                    </p>
                                )}
                                {row.expired_hours > 0 && (
                                    <p className="mt-1 text-xs text-muted-foreground tabular-nums">
                                        <span className="text-destructive">
                                            {formatDecimalHours(
                                                row.expired_hours,
                                            )}{' '}
                                            h
                                        </span>{' '}
                                        expired before this cycle opened.
                                    </p>
                                )}
                                {/*
                                 * What the client actually bought. Hours worked
                                 * over the retainer and carried forward as a
                                 * deficit are unpaid; hours worked over it and
                                 * invoiced are paid. A card reporting only what the
                                 * retainer included and how far the work went past
                                 * it draws the two the same way.
                                 */}
                                {row.billed_hours !== null && (
                                    <div className="mt-2 grid grid-cols-1 gap-1 border-t border-border pt-2">
                                        <CapacityLine
                                            label="Billed"
                                            value={`${formatDecimalHours(row.billed_hours)} h`}
                                        />
                                        {row.billed_overage_hours !== null &&
                                            row.billed_overage_hours !== 0 && (
                                                <CapacityLine
                                                    label={
                                                        row.billed_overage_hours >
                                                        0
                                                            ? 'Overage at the hourly rate'
                                                            : 'Reversed by a correction'
                                                    }
                                                    value={signedHours(
                                                        row.billed_overage_hours,
                                                    )}
                                                />
                                            )}
                                    </div>
                                )}
                                {row.pending_minutes > 0 && (
                                    <p className="mt-2 text-xs text-muted-foreground">
                                        <span className="font-medium text-foreground tabular-nums">
                                            {formatHours(row.pending_minutes)}
                                        </span>{' '}
                                        awaiting approval
                                    </p>
                                )}
                                {/*
                                 * The rule behind the arithmetic above, so the
                                 * numbers can be read rather than only observed.
                                 * Null months is not zero months: it says the
                                 * agreement states no rollover, which reaches the
                                 * same outcome by a different route.
                                 */}
                                <p className="mt-2 text-xs text-muted-foreground">
                                    {row.rollover_months === null
                                        ? 'Unused hours do not carry forward.'
                                        : row.rollover_months === 0
                                          ? 'Unused hours expire at the end of the cycle.'
                                          : `Unused hours carry forward ${row.rollover_months} month${row.rollover_months === 1 ? '' : 's'}.`}
                                </p>
                            </CardContent>
                        </Card>
                    );
                })}
            </div>
        </div>
    );
}

export default function TimeSheet({
    workspace,
    companies,
    months,
    actions,
    log_project_id: logProjectId = null,
    approval_limit: approvalLimit,
    invoice_draft: invoiceDraft,
}: TimeSheetProps) {
    const [dialogEntry, setDialogEntry] = useState<TimeEntry | null>(null);
    const [dialogOpen, setDialogOpen] = useState(logProjectId !== null);
    const [pendingDelete, setPendingDelete] = useState<TimeEntry | null>(null);
    const [selected, setSelected] = useState<string[]>([]);
    const [selectionMode, setSelectionMode] = useState<'approve' | 'invoice'>(
        invoiceDraft?.target ? 'invoice' : 'approve',
    );
    const [invoiceSelection, setInvoiceSelection] = useState<Omit<
        Parameters<typeof InvoiceSelectionDialog>[0],
        'onClose' | 'onSuccess'
    > | null>(null);
    // Approval can fail for a reason the row cannot show - most often a
    // billable entry with no agreement rate to stamp. Without this the row
    // simply stays a draft and the click looks like it did nothing.
    const [notice, setNotice] = useState<string | null>(null);
    const [approving, setApproving] = useState(false);
    const [deleting, setDeleting] = useState(false);
    const [responding, setResponding] = useState<TimeEntry | null>(null);
    const [disputedOnly, setDisputedOnly] = useState(false);

    const disputedCount = useMemo(
        () =>
            months
                .flatMap((month) => month.entries)
                .filter((entry) => entry.client_review.state === 'disputed')
                .length,
        [months],
    );
    const shownMonths = useMemo(
        () =>
            disputedOnly
                ? months
                      .map((month) => ({
                          ...month,
                          entries: month.entries.filter(
                              (entry) =>
                                  entry.client_review.state === 'disputed',
                          ),
                      }))
                      .filter((month) => month.entries.length > 0)
                : months,
        [months, disputedOnly],
    );

    // The route names the client, and the server sends exactly that one. The
    // page used to hold a second picker under the navbar's; two controls for
    // one decision is how a screen ends up showing one client's time under
    // another client's name.
    const company = companies[0];

    const approvable = useMemo(
        () =>
            months
                .flatMap((month) => month.entries)
                .filter((entry) => entry.can_approve),
        [months],
    );

    const selectable =
        selectionMode === 'invoice' && invoiceDraft !== null
            ? months
                  .flatMap((month) => month.entries)
                  .filter((entry) => entry.invoice_terms !== null)
            : approvable;
    const selectedEntries = selectable.filter((entry) =>
        selected.includes(entry.id),
    );

    const openDialog = (entry: TimeEntry | null) => {
        setDialogEntry(entry);
        setDialogOpen(true);
    };

    // Approval carries the version each row was rendered with, so a second
    // click sends versions the first click has already spent: the first
    // request approves, the second comes back 409 and the operator is told
    // their successful approval failed.
    const approve = async (entries: TimeEntry[]) => {
        if (approving) {
            return;
        }

        setApproving(true);
        const result = await apiRequest('POST', actions.approve, {
            entries: entries.map((entry) => ({
                id: entry.id,
                expected_version: entry.version,
            })),
        });

        if (!result.ok) {
            setNotice(result.message);
            setApproving(false);

            return;
        }

        const sent = new Set(entries.map((entry) => entry.id));
        setSelected((current) => current.filter((id) => !sent.has(id)));
        setNotice(null);
        void refreshPageProps({ onFinish: () => setApproving(false) });
    };

    const unapprove = async (entry: TimeEntry) => {
        if (approving || entry.unapprove_url === null) {
            return;
        }

        setApproving(true);
        const result = await apiRequest('POST', entry.unapprove_url, {
            expected_version: entry.version,
        });

        if (!result.ok) {
            setNotice(result.message);
            setApproving(false);

            return;
        }

        setNotice(null);
        void refreshPageProps({ onFinish: () => setApproving(false) });
    };

    const remove = async (entry: TimeEntry) => {
        if (deleting || entry.delete_url === null) {
            return;
        }

        setDeleting(true);
        const result = await apiRequest('DELETE', entry.delete_url, {
            expected_version: entry.version,
        });

        if (!result.ok) {
            setNotice(result.message);
            setDeleting(false);
            setPendingDelete(null);

            return;
        }

        setNotice(null);
        void refreshPageProps({
            onFinish: () => {
                setDeleting(false);
                setPendingDelete(null);
            },
        });
    };

    return (
        <WorkspaceShell activeModule="time">
            <Head title="Time" />
            {invoiceSelection !== null && (
                <InvoiceSelectionDialog
                    {...invoiceSelection}
                    onClose={() => setInvoiceSelection(null)}
                    onSuccess={() => {
                        setInvoiceSelection(null);
                        setSelected([]);
                        setSelectionMode('approve');
                        setNotice(null);
                    }}
                />
            )}

            <main className={cn(SHELL_CONTAINER, 'py-8')}>
                {invoiceDraft?.target && (
                    <div className="mb-6 text-sm wrap-anywhere">
                        Adding time to draft{' '}
                        <Link
                            className="underline"
                            href={invoiceDraft.target.href}
                        >
                            {invoiceDraft.target.number}
                        </Link>
                        . Select up to 100 approved entries in{' '}
                        {invoiceDraft.target.currency}.
                    </div>
                )}

                <header className="flex flex-wrap items-end justify-between gap-4">
                    <h1 className="text-3xl font-semibold tracking-tight">
                        Time
                    </h1>

                    <div className="flex flex-wrap items-center gap-2">
                        {(disputedCount > 0 || disputedOnly) && (
                            <Button
                                variant={disputedOnly ? 'default' : 'outline'}
                                aria-pressed={disputedOnly}
                                onClick={() =>
                                    setDisputedOnly((current) => !current)
                                }
                            >
                                <MessageSquareWarningIcon />
                                Disputed ({disputedCount})
                            </Button>
                        )}
                        {invoiceDraft !== null && (
                            <Button
                                variant="outline"
                                onClick={() => {
                                    setSelectionMode((current) =>
                                        current === 'approve'
                                            ? 'invoice'
                                            : 'approve',
                                    );
                                    setSelected([]);
                                }}
                            >
                                {selectionMode === 'invoice'
                                    ? 'Done selecting invoice time'
                                    : 'Select time to invoice'}
                            </Button>
                        )}
                        {company?.projects.some(
                            (project) => project.can_log_time,
                        ) && (
                            <Button onClick={() => openDialog(null)}>
                                <PlusIcon />
                                Log time
                            </Button>
                        )}
                    </div>
                </header>

                {notice !== null && (
                    <Card className="mt-6 bg-destructive/10 text-sm text-destructive ring-destructive/40">
                        <CardContent
                            role="alert"
                            className="flex items-start justify-between gap-4"
                        >
                            <p>{notice}</p>
                            <Button
                                variant="ghost"
                                size="xs"
                                onClick={() => setNotice(null)}
                            >
                                Dismiss
                            </Button>
                        </CardContent>
                    </Card>
                )}

                {selectionMode === 'invoice' && (
                    <p className="mt-4 text-sm text-muted-foreground">
                        Select approved, unallocated time to draft an invoice.
                        Deferred, unpriced and direct-billed time cannot be
                        selected. Each invoice uses one currency.
                    </p>
                )}

                {selectedEntries.length > 0 && (
                    <Card className="mt-6 bg-muted/40">
                        <CardContent className="flex flex-wrap items-center justify-between gap-3">
                            <p className="text-sm">
                                {selectedEntries.length} selected ·{' '}
                                <span className="tabular-nums">
                                    {formatHours(
                                        selectedEntries.reduce(
                                            (total, entry) =>
                                                total + entry.minutes,
                                            0,
                                        ),
                                    )}
                                </span>
                            </p>
                            <div className="flex gap-2">
                                <Button
                                    variant="outline"
                                    onClick={() => setSelected([])}
                                >
                                    Clear
                                </Button>
                                {selectionMode === 'invoice' ? (
                                    <Button
                                        variant="outline"
                                        onClick={() => {
                                            if (invoiceDraft !== null) {
                                                setInvoiceSelection(
                                                    structuredClone({
                                                        entries:
                                                            selectedEntries,
                                                        url: invoiceDraft.url,
                                                        companyId:
                                                            invoiceDraft.company_id,
                                                        target: invoiceDraft.target,
                                                        timezone:
                                                            workspace.timezone,
                                                    }),
                                                );
                                            }
                                        }}
                                    >
                                        Review draft invoice
                                    </Button>
                                ) : (
                                    <Button
                                        disabled={approving}
                                        onClick={() =>
                                            approve(
                                                selectedEntries.slice(
                                                    0,
                                                    approvalLimit,
                                                ),
                                            )
                                        }
                                    >
                                        <CheckIcon />
                                        {selectedEntries.length > approvalLimit
                                            ? `Approve ${approvalLimit} of ${selectedEntries.length}`
                                            : 'Approve'}
                                    </Button>
                                )}
                            </div>
                        </CardContent>
                    </Card>
                )}

                {company !== undefined && months.length === 0 && (
                    <p className="mt-10 text-muted-foreground">
                        No time logged for {company.name} in the last twelve
                        months.
                    </p>
                )}

                <div className="mt-8 grid grid-cols-1 gap-8">
                    {groupMonths(shownMonths).map((group) =>
                        group.kind === 'quiet' ? (
                            <QuietMonths
                                key={group.key}
                                months={group.months}
                            />
                        ) : (
                            <MonthCard
                                key={group.month.key}
                                month={group.month}
                                selected={selected}
                                selectionMode={selectionMode}
                                onToggle={(id) =>
                                    setSelected((current) =>
                                        current.includes(id)
                                            ? current.filter(
                                                  (value) => value !== id,
                                              )
                                            : [...current, id],
                                    )
                                }
                                onEdit={openDialog}
                                onDelete={setPendingDelete}
                                onApprove={(entry) => approve([entry])}
                                onUnapprove={unapprove}
                                onRespond={setResponding}
                                approving={approving}
                            />
                        ),
                    )}
                </div>
            </main>

            {responding !== null && responding.settle_dispute !== null && (
                <SettleDisputeDialog
                    key={responding.id}
                    open
                    onOpenChange={(open) => {
                        if (!open) {
                            setResponding(null);
                        }
                    }}
                    subject={`${formatShortDay(responding.worked_on)} · ${formatHours(responding.minutes)} · ${responding.client_visible_description?.trim() || responding.description}`}
                    note={responding.client_review.dispute_note}
                    version={responding.version}
                    settle={responding.settle_dispute}
                    onSettled={() => {
                        setResponding(null);
                        void refreshPageProps();
                    }}
                />
            )}

            {company !== undefined && dialogOpen && (
                <TimeEntryDialog
                    key={dialogEntry?.id ?? 'new'}
                    timezone={workspace.timezone}
                    initialProjectId={logProjectId}
                    company={company}
                    entry={dialogEntry}
                    open={dialogOpen}
                    onOpenChange={setDialogOpen}
                />
            )}

            <AlertDialog
                open={pendingDelete !== null}
                onOpenChange={(open: boolean) => {
                    if (!open) {
                        setPendingDelete(null);
                    }
                }}
            >
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogTitle>Delete this entry?</AlertDialogTitle>
                        <AlertDialogDescription>
                            {pendingDelete === null
                                ? ''
                                : `${formatHours(pendingDelete.minutes)} on ${formatShortDay(
                                      pendingDelete.worked_on,
                                  )} — ${pendingDelete.description}`}
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel
                            render={<Button variant="outline">Cancel</Button>}
                        />
                        <AlertDialogAction
                            variant="destructive"
                            disabled={deleting}
                            onClick={() =>
                                pendingDelete !== null && remove(pendingDelete)
                            }
                        >
                            Delete
                        </AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>
        </WorkspaceShell>
    );
}

/**
 * A run of months nobody logged against, as one quiet block.
 *
 * The sheet's window is twelve months, and a client worked for two of them
 * produced ten full cards - each with a heading, a capacity strip and an empty
 * table - to scroll past before reaching anything. The window is still twelve
 * months on purpose: "did I log anything in April" is a question this screen
 * should answer, and a month that has silently dropped out cannot answer it.
 * So an empty month keeps its row and loses its card.
 *
 * The unused figure comes along because it is the one thing an empty month
 * still says: a retainer that sold thirty hours and drew none is a fact about
 * the engagement, not an absence of one.
 */
function QuietMonths({ months }: { months: Month[] }) {
    return (
        <section
            aria-label="Months with no time logged"
            className="rounded-xl border border-border"
        >
            <ul className="divide-y divide-border">
                {months.map((month) => {
                    const unused = month.capacity.reduce(
                        (total, row) => total + row.unused_hours,
                        0,
                    );

                    return (
                        <li
                            key={month.key}
                            className="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 px-4 py-2.5 text-sm"
                        >
                            <span className="font-medium">{month.label}</span>
                            <span className="text-muted-foreground tabular-nums">
                                Nothing logged
                                {month.capacity.length > 0 &&
                                    ` · ${formatDecimalHours(unused)} h unused`}
                            </span>
                        </li>
                    );
                })}
            </ul>
        </section>
    );
}

/**
 * The months in order, with runs of empty ones folded together.
 *
 * Folded rather than filtered, and folded in place: an empty March between two
 * worked months is still March, and moving it - or dropping it - would change
 * what the sheet says about the year.
 */
type MonthGroup =
    | { kind: 'logged'; month: Month }
    | { kind: 'quiet'; key: string; months: Month[] };

function groupMonths(months: Month[]): MonthGroup[] {
    const groups: MonthGroup[] = [];

    for (const month of months) {
        if (month.entries.length > 0) {
            groups.push({ kind: 'logged', month });

            continue;
        }

        const last = groups.at(-1);

        if (last?.kind === 'quiet') {
            last.months.push(month);

            continue;
        }

        groups.push({ kind: 'quiet', key: month.key, months: [month] });
    }

    return groups;
}

function MonthCard({
    month,
    selected,
    selectionMode,
    onToggle,
    onEdit,
    onDelete,
    onApprove,
    onUnapprove,
    onRespond,
    approving,
}: {
    month: Month;
    selected: string[];
    selectionMode: 'approve' | 'invoice';
    onToggle: (id: string) => void;
    onEdit: (entry: TimeEntry) => void;
    onDelete: (entry: TimeEntry) => void;
    onApprove: (entry: TimeEntry) => void;
    onUnapprove: (entry: TimeEntry) => void;
    onRespond: (entry: TimeEntry) => void;
    approving: boolean;
}) {
    return (
        <Card>
            <CardHeader className="gap-4">
                <div className="flex flex-wrap items-baseline justify-between gap-2">
                    <h2 className="text-lg font-semibold">{month.label}</h2>
                    <p className="text-sm text-muted-foreground tabular-nums">
                        {formatHours(month.total_minutes)} logged ·{' '}
                        {formatHours(month.billable_minutes)} billable
                        {month.deferred_minutes > 0 && (
                            <>
                                {' '}
                                · {formatHours(month.deferred_minutes)} deferred
                            </>
                        )}
                    </p>
                </div>
                <CapacityStrip capacity={month.capacity} />
            </CardHeader>

            <CardContent>
                <div className="overflow-x-auto">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead className="w-8">
                                    <span className="sr-only">Select</span>
                                </TableHead>
                                <TableHead className="w-28">Date</TableHead>
                                <TableHead className="min-w-64">Work</TableHead>
                                <TableHead className="w-20 text-right">
                                    Hours
                                </TableHead>
                                <TableHead className="w-28">State</TableHead>
                                <TableHead className="w-32 text-right">
                                    Actions
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {month.entries.map((entry) => {
                                const state = stateOf(entry);

                                return (
                                    <TableRow key={entry.id}>
                                        <TableCell>
                                            {(selectionMode === 'invoice'
                                                ? entry.invoice_terms !== null
                                                : entry.can_approve) && (
                                                <input
                                                    type="checkbox"
                                                    className="size-4 accent-primary"
                                                    checked={selected.includes(
                                                        entry.id,
                                                    )}
                                                    onChange={() =>
                                                        onToggle(entry.id)
                                                    }
                                                    aria-label={`Select ${entry.description}${selectionMode === 'invoice' ? ' for invoice' : ''}`}
                                                />
                                            )}
                                        </TableCell>
                                        <TableCell className="whitespace-nowrap text-muted-foreground tabular-nums">
                                            {formatShortDay(entry.worked_on)}
                                        </TableCell>
                                        {/*
                                         * The one prose column. Table cells
                                         * do not wrap by default, which is
                                         * right for a date or an amount and
                                         * wrong here: a description ran the
                                         * table wider than the card and
                                         * pushed Hours, State and Actions off
                                         * the screen entirely.
                                         */}
                                        <TableCell className="max-w-0 wrap-anywhere whitespace-normal">
                                            <TimeEntryDescription
                                                description={entry.description}
                                                clientDescription={
                                                    entry.client_visible_description
                                                }
                                                visible={
                                                    entry.is_visible_to_client
                                                }
                                            />
                                            <p className="text-xs wrap-anywhere text-muted-foreground">
                                                {entry.project.name}
                                                {entry.task !== null &&
                                                    ` · ${entry.task.title}`}
                                                {entry.worker !== null &&
                                                    ` · ${entry.worker}`}
                                            </p>
                                            <div className="mt-1 flex flex-wrap gap-1">
                                                {!entry.is_billable && (
                                                    <Badge variant="outline">
                                                        Non-billable
                                                    </Badge>
                                                )}
                                                {entry.is_deferred && (
                                                    <Badge variant="outline">
                                                        Deferred
                                                    </Badge>
                                                )}
                                                {entry.subcontractor_billing_mode !==
                                                    null &&
                                                    entry.subcontractor_billing_mode !==
                                                        undefined && (
                                                        <Badge variant="outline">
                                                            {entry.subcontractor_billing_mode ===
                                                            'flat_hourly'
                                                                ? 'Subcontractor · billed separately'
                                                                : entry.subcontractor_billing_mode ===
                                                                    'retainer'
                                                                  ? 'Subcontractor · retainer'
                                                                  : 'Subcontractor · direct'}
                                                        </Badge>
                                                    )}
                                                {entry.is_visible_to_client && (
                                                    <Badge variant="outline">
                                                        Client-visible
                                                    </Badge>
                                                )}
                                            </div>
                                            {entry.client_review.state ===
                                                'disputed' && (
                                                <p className="mt-1 text-xs wrap-anywhere text-destructive">
                                                    Client:{' '}
                                                    {entry.client_review
                                                        .dispute_note ??
                                                        'disputed without a note'}
                                                    {entry.client_review.held &&
                                                        ' · held out of billing until you respond'}
                                                </p>
                                            )}
                                            {entry.client_review.reply !==
                                                null && (
                                                <p className="mt-1 text-xs wrap-anywhere text-muted-foreground">
                                                    {entry.client_review
                                                        .settlement_label ??
                                                        'Replied'}
                                                    :{' '}
                                                    {entry.client_review.reply}
                                                </p>
                                            )}
                                        </TableCell>
                                        <TableCell className="text-right font-medium tabular-nums">
                                            {formatHours(entry.minutes)}
                                        </TableCell>
                                        <TableCell>
                                            {entry.invoice !== null ? (
                                                <a
                                                    href={entry.invoice.href}
                                                    className="inline-block"
                                                >
                                                    <Badge
                                                        variant={state.variant}
                                                        className={
                                                            state.className
                                                        }
                                                    >
                                                        {state.label}
                                                        {entry.invoice
                                                            .number !== null &&
                                                            ` · ${entry.invoice.number}`}
                                                    </Badge>
                                                </a>
                                            ) : (
                                                <Badge
                                                    variant={state.variant}
                                                    className={state.className}
                                                >
                                                    {state.label}
                                                </Badge>
                                            )}
                                        </TableCell>
                                        <TableCell>
                                            <div className="flex justify-end gap-1">
                                                {entry.can_approve && (
                                                    <Button
                                                        variant="ghost"
                                                        size="icon-xs"
                                                        aria-label="Approve"
                                                        disabled={approving}
                                                        onClick={() =>
                                                            onApprove(entry)
                                                        }
                                                    >
                                                        <CheckIcon />
                                                    </Button>
                                                )}
                                                {entry.settle_dispute !==
                                                    null && (
                                                    <Button
                                                        variant="ghost"
                                                        size="icon-xs"
                                                        aria-label="Respond to dispute"
                                                        title="Respond to the client's dispute"
                                                        onClick={() =>
                                                            onRespond(entry)
                                                        }
                                                    >
                                                        <MessageSquareWarningIcon />
                                                    </Button>
                                                )}
                                                {entry.unapprove_url !==
                                                    null && (
                                                    <Button
                                                        variant="ghost"
                                                        size="icon-xs"
                                                        aria-label="Unapprove"
                                                        title="Return to draft"
                                                        disabled={approving}
                                                        onClick={() =>
                                                            onUnapprove(entry)
                                                        }
                                                    >
                                                        <Undo2Icon />
                                                    </Button>
                                                )}
                                                {entry.can_edit && (
                                                    <>
                                                        <Button
                                                            variant="ghost"
                                                            size="icon-xs"
                                                            aria-label="Edit"
                                                            onClick={() =>
                                                                onEdit(entry)
                                                            }
                                                        >
                                                            <PencilIcon />
                                                        </Button>
                                                        <Button
                                                            variant="ghost"
                                                            size="icon-xs"
                                                            aria-label="Delete"
                                                            onClick={() =>
                                                                onDelete(entry)
                                                            }
                                                        >
                                                            <Trash2Icon />
                                                        </Button>
                                                    </>
                                                )}
                                            </div>
                                        </TableCell>
                                    </TableRow>
                                );
                            })}
                        </TableBody>
                    </Table>
                </div>
            </CardContent>
        </Card>
    );
}
