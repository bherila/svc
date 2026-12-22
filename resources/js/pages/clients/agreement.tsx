import { Head } from '@inertiajs/react';
import { useState } from 'react';
import {
    AgreementTermsForm,
    AgreementTitle,
    CANCELLATION_MODES,
} from '@/components/agreements/agreement-editor';
import { DeferredBacklogCard } from '@/components/agreements/deferred-backlog';
import type { DeferredBacklog } from '@/components/agreements/deferred-backlog';
import { DeferredBuyDownForm } from '@/components/agreements/deferred-buydown';
import { OperatorCancellationCard } from '@/components/agreements/operator-cancellation';
import { PortalCancellationCard } from '@/components/agreements/portal-cancellation';
import { UnpricedTimeNotice } from '@/components/agreements/unpriced-time-notice';
import type { UnpricedTime } from '@/components/agreements/unpriced-time-notice';
import { AttachmentPageLinks } from '@/components/files/attachment-page-links';
import AttachmentSharingPanel from '@/components/files/attachment-sharing-panel';
import { ConfirmedAction } from '@/components/shared-projects/participation-panels';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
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
import { formatDay, formatTimestamp } from '@/lib/datetime';
import { statusLabel } from '@/lib/labels';
import { SHELL_CONTAINER } from '@/lib/layout';
import { formatMoney } from '@/lib/money';
import { refreshPageProps } from '@/lib/refresh-page-props';
import { formatHours } from '@/lib/time';
import { cn } from '@/lib/utils';
import type {
    AgreementActions,
    AgreementFile,
    AgreementTerms,
    OperatorCancellation,
    PortalCancellation,
} from '@/types/agreement';
import type { AttachmentPanel } from '@/types/files';

type RecurringItem = {
    id: string;
    description: string;
    cadence: string | null;
    quantity: number | null;
    amount: number | null;
    currency: string | null;
    effective_on: string | null;
    expires_on: string | null;
    is_active: boolean;
};

/**
 * A row of the terms list, where an unstated term is not a zero.
 *
 * The distinction is the whole point of this screen: a null catch-up threshold
 * means the engine defaults to an hour, a null rate means it refuses to price
 * rather than pricing at nothing, and showing either as "0" would describe an
 * agreement nobody signed.
 */
/**
 * Start a service the client signed and that waits for review (ACC-5).
 * Confirmed, then sent against the version the page showed; a refusal such as
 * an overlapping agreement is read out in the dialog rather than lost.
 */
function ActivateEnrollment({
    action,
}: {
    action: { href: string; version: string };
}) {
    const [open, setOpen] = useState(false);

    return (
        <Card>
            <CardHeader>
                <CardTitle>Service waiting for review</CardTitle>
            </CardHeader>
            <CardContent className="grid grid-cols-1 items-start gap-3 text-sm">
                <p className="wrap-anywhere text-muted-foreground">
                    The client signed this agreement from a service package.
                    Activating it starts the service and emails the client.
                </p>
                <div>
                    <Button onClick={() => setOpen(true)}>
                        Activate service…
                    </Button>
                </div>
                <ConfirmedAction
                    open={open}
                    onOpenChange={setOpen}
                    title="Activate this service?"
                    description="The agreement is signed in the client’s name as they typed it, starts today in the workspace’s time zone, and the client is emailed that the service is active."
                    confirmLabel="Activate service"
                    run={async () => {
                        const result = await apiRequest('POST', action.href, {
                            expected_version: action.version,
                            confirm: true,
                        });

                        if (!result.ok) {
                            if (result.status === 409) {
                                await refreshPageProps();

                                return 'This service changed since the page loaded. The page now shows its current state; check it and try again.';
                            }

                            return result.message;
                        }

                        await refreshPageProps();

                        return null;
                    }}
                />
            </CardContent>
        </Card>
    );
}

function Term({
    label,
    value,
    unset = 'Not stated',
}: {
    label: string;
    value: string | null;
    unset?: string;
}) {
    return (
        <div className="flex min-w-0 gap-2">
            <dt className="shrink-0 text-muted-foreground">{label}</dt>
            <dd
                className={cn(
                    'min-w-0 wrap-anywhere',
                    value === null && 'text-muted-foreground',
                )}
            >
                {value ?? unset}
            </dd>
        </div>
    );
}

export default function ClientAgreementDetail({
    audience,
    actions,
    files,
    attachment_upload: attachmentUpload = null,
    files_next_href: nextFilesHref = null,
    files_previous_href: previousFilesHref = null,
    agreement,
    recurring_items: recurringItems,
    deferred_backlog: deferredBacklog,
    operator_cancellation: operatorCancellation = null,
    portal_cancellation: portalCancellation = null,
    unpriced_time: unpricedTime = null,
    editing_terms: openAtTerms = false,
}: {
    company: { id: string; name: string };
    /** Where "back" goes, since the two route families differ. */
    home_href: string;
    audience: 'operator' | 'client';
    actions: AgreementActions;
    files: AgreementFile[];
    attachment_upload?: AttachmentPanel['upload'];
    files_next_href?: string | null;
    files_previous_href?: string | null;
    agreement: AgreementTerms;
    recurring_items: RecurringItem[];
    /** Managers, or portal readers where the agreement explicitly opts in. */
    deferred_backlog: DeferredBacklog | null;
    /** A pending request, a scheduled end or how to schedule one (CAN-4, EDGE-9); owners and admins only. */
    operator_cancellation?: OperatorCancellation | null;
    /** Ending it from the portal (CAN-3, EDGE-9); null when there is nothing to show. */
    portal_cancellation?: PortalCancellation | null;
    /** Billable time this agreement cannot price yet; owners and admins only. */
    unpriced_time?: UnpricedTime | null;
    /** The link followed asked for the terms form open. */
    editing_terms?: boolean;
}) {
    const [editingTerms, setEditingTerms] = useState(openAtTerms);

    // The commercial terms - term, cadence, rate, retainer, rollover - are the
    // client's own agreement, and the portal already showed them. The rest
    // describe how the billing engine behaves when a term is unstated, which is
    // an operator's concern and reads, to a client, as a list of ways their
    // invoice might vary.
    const forOperator = audience === 'operator';

    return (
        <WorkspaceShell activeModule="home">
            <Head title={agreement.title} />
            <main
                className={cn(SHELL_CONTAINER, 'grid grid-cols-1 gap-6 py-8')}
            >
                <div className="grid grid-cols-1 gap-1">
                    <div className="flex flex-wrap items-center gap-3">
                        <AgreementTitle
                            agreement={agreement}
                            updateHref={actions.update}
                        />
                        <Badge variant="outline">
                            {statusLabel(agreement.status)}
                        </Badge>
                        {!agreement.is_recurring && (
                            <Badge variant="outline">One time</Badge>
                        )}
                    </div>
                </div>

                {actions.activate_enrollment && (
                    <ActivateEnrollment action={actions.activate_enrollment} />
                )}

                {forOperator && unpricedTime !== null && (
                    <UnpricedTimeNotice notice={unpricedTime} />
                )}

                {forOperator && operatorCancellation !== null && (
                    <OperatorCancellationCard panel={operatorCancellation} />
                )}
                {!forOperator && portalCancellation !== null && (
                    <PortalCancellationCard
                        panel={portalCancellation}
                        serviceName={agreement.title}
                    />
                )}

                {forOperator && agreement.square_series_key !== undefined && (
                    <Card>
                        <CardHeader>
                            <CardTitle>Square</CardTitle>
                        </CardHeader>
                        <CardContent className="grid grid-cols-1 gap-2 text-sm">
                            {agreement.square_series_key === null ? (
                                <p className="text-muted-foreground">
                                    Not billed in Square. SVC collects this
                                    agreement&apos;s invoices.
                                </p>
                            ) : (
                                <>
                                    <p className="flex flex-wrap items-center gap-2">
                                        <Badge variant="outline">
                                            Billed in Square
                                        </Badge>
                                        <span>
                                            Series{' '}
                                            <span className="font-mono">
                                                {agreement.square_series_key}
                                            </span>
                                        </span>
                                    </p>
                                    {agreement.square_location_id ? (
                                        <p className="min-w-0">
                                            Location{' '}
                                            <span className="font-mono wrap-anywhere">
                                                {agreement.square_location_id}
                                            </span>
                                        </p>
                                    ) : (
                                        <p className="text-muted-foreground">
                                            No Square location recorded: the
                                            series is matched in every location.
                                            Mark it again with its location.
                                        </p>
                                    )}
                                    <p className="text-muted-foreground">
                                        SVC still generates and issues this
                                        agreement&apos;s invoices, but never
                                        emails, charges or offers a payment link
                                        for them: Square collects.
                                    </p>
                                </>
                            )}
                        </CardContent>
                    </Card>
                )}

                <Card>
                    <CardHeader className="flex flex-row items-center justify-between gap-3">
                        <CardTitle>Terms</CardTitle>
                        {actions.update !== null && !editingTerms && (
                            <Button
                                variant="outline"
                                size="sm"
                                onClick={() => setEditingTerms(true)}
                            >
                                Edit terms
                            </Button>
                        )}
                    </CardHeader>
                    <CardContent>
                        {actions.update !== null && editingTerms ? (
                            <AgreementTermsForm
                                agreement={agreement}
                                updateHref={actions.update}
                                onDone={() => setEditingTerms(false)}
                            />
                        ) : (
                            <dl className="grid grid-cols-1 gap-2 text-sm sm:grid-cols-2">
                                <Term
                                    label="Term"
                                    value={`${formatDay(agreement.starts_on)} → ${agreement.ends_on === null ? 'open' : formatDay(agreement.ends_on)}`}
                                />
                                <Term
                                    label="Cadence"
                                    value={
                                        agreement.billing_cadence === null
                                            ? null
                                            : statusLabel(
                                                  agreement.billing_cadence,
                                              )
                                    }
                                />
                                <Term
                                    label="Hourly rate"
                                    value={
                                        agreement.hourly_rate_amount === null
                                            ? null
                                            : formatMoney(
                                                  agreement.hourly_rate_amount,
                                                  agreement.currency,
                                              )
                                    }
                                    unset="Unpriced — the rate lookup refuses"
                                />
                                <Term
                                    label="Retainer per period"
                                    value={
                                        agreement.retainer_minutes_per_period ===
                                        null
                                            ? null
                                            : formatHours(
                                                  agreement.retainer_minutes_per_period,
                                              )
                                    }
                                    unset="No recurring capacity"
                                />
                                <Term
                                    label="Retainer fee"
                                    value={
                                        agreement.retainer_amount_per_period ===
                                        null
                                            ? null
                                            : formatMoney(
                                                  agreement.retainer_amount_per_period,
                                                  agreement.currency,
                                              )
                                    }
                                    unset="No retainer fee"
                                />
                                <Term
                                    label="Rollover"
                                    value={
                                        agreement.rollover_months === null
                                            ? null
                                            : `${agreement.rollover_months} months`
                                    }
                                    unset="Nothing carries forward"
                                />
                                {forOperator && (
                                    <>
                                        <Term
                                            label="Rollover policy"
                                            value={
                                                agreement.rollover_policy ===
                                                null
                                                    ? null
                                                    : statusLabel(
                                                          agreement.rollover_policy,
                                                      )
                                            }
                                        />
                                        <Term
                                            label="Catch-up threshold"
                                            value={
                                                agreement.catch_up_threshold_minutes ===
                                                null
                                                    ? null
                                                    : formatHours(
                                                          agreement.catch_up_threshold_minutes,
                                                      )
                                            }
                                            unset="Defaults to one hour, capped at the retainer"
                                        />
                                        <Term
                                            label="First cycle"
                                            value={
                                                agreement.first_cycle_proration ===
                                                null
                                                    ? null
                                                    : statusLabel(
                                                          agreement.first_cycle_proration,
                                                      )
                                            }
                                            unset="Prorates the opening month"
                                        />
                                        <Term
                                            label="Interim overage"
                                            value={
                                                agreement.bill_overage_interim ===
                                                null
                                                    ? null
                                                    : agreement.bill_overage_interim
                                                      ? 'Billed mid-cycle'
                                                      : 'Not billed mid-cycle'
                                            }
                                            unset="Unset — not billed mid-cycle"
                                        />
                                        <Term
                                            label="Activated"
                                            value={
                                                agreement.activated_at === null
                                                    ? null
                                                    : formatTimestamp(
                                                          agreement.activated_at,
                                                      )
                                            }
                                            unset="Never activated"
                                        />
                                        <Term
                                            label="Terminated"
                                            value={
                                                agreement.terminated_at === null
                                                    ? null
                                                    : formatTimestamp(
                                                          agreement.terminated_at,
                                                      )
                                            }
                                            unset="Not terminated"
                                        />
                                    </>
                                )}
                                <Term
                                    label="Notice"
                                    value={
                                        agreement.notice_days === 0
                                            ? 'None'
                                            : `${agreement.notice_days} days`
                                    }
                                />
                                <Term
                                    label="Minimum term"
                                    value={
                                        agreement.minimum_term_months === null
                                            ? null
                                            : `${agreement.minimum_term_months} months`
                                    }
                                    unset="None"
                                />
                                <Term
                                    label="Cancellation"
                                    value={
                                        CANCELLATION_MODES.find(
                                            (mode) =>
                                                mode.value ===
                                                agreement.cancellation_mode,
                                        )?.label ??
                                        statusLabel(agreement.cancellation_mode)
                                    }
                                />
                                <Term
                                    label="Signed"
                                    value={
                                        agreement.signed_at === null
                                            ? null
                                            : `${formatTimestamp(agreement.signed_at)}${agreement.signer_name === null ? '' : ` by ${agreement.signer_name}`}`
                                    }
                                    unset="Unsigned"
                                />
                                <Term
                                    label="Project"
                                    value={agreement.project}
                                    unset="Company-wide"
                                />
                            </dl>
                        )}
                    </CardContent>
                </Card>

                {deferredBacklog !== null && (
                    <DeferredBacklogCard backlog={deferredBacklog} />
                )}
                {actions.deferred_buydown && (
                    <DeferredBuyDownForm
                        actions={actions.deferred_buydown}
                        currency={agreement.currency}
                    />
                )}

                <Card>
                    <CardHeader>
                        <CardTitle id="files">Files</CardTitle>
                    </CardHeader>
                    <CardContent className="grid grid-cols-1 gap-4">
                        <AttachmentSharingPanel
                            panel={{
                                files: files.map((file) => ({
                                    ...file,
                                    sharing: file.sharing ?? null,
                                })),
                                upload: attachmentUpload,
                                next_href: null,
                            }}
                            title="Attached files"
                        />

                        <AttachmentPageLinks
                            nextHref={nextFilesHref}
                            previousHref={previousFilesHref}
                        />
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>Recurring items</CardTitle>
                    </CardHeader>
                    <CardContent>
                        {recurringItems.length === 0 ? (
                            <p className="text-sm text-muted-foreground">
                                This agreement generates no recurring lines.
                            </p>
                        ) : (
                            <div className="overflow-x-auto">
                                <Table>
                                    <TableHeader>
                                        <TableRow>
                                            <TableHead>Description</TableHead>
                                            <TableHead>Cadence</TableHead>
                                            <TableHead>Quantity</TableHead>
                                            <TableHead>Amount</TableHead>
                                            <TableHead>Effective</TableHead>
                                            <TableHead>Active</TableHead>
                                        </TableRow>
                                    </TableHeader>
                                    <TableBody>
                                        {recurringItems.map((item) => (
                                            <TableRow key={item.id}>
                                                <TableCell className="font-medium">
                                                    {item.description}
                                                </TableCell>
                                                <TableCell>
                                                    {statusLabel(item.cadence)}
                                                </TableCell>
                                                <TableCell className="tabular-nums">
                                                    {item.quantity ?? '—'}
                                                </TableCell>
                                                <TableCell className="tabular-nums">
                                                    {item.amount === null
                                                        ? '—'
                                                        : formatMoney(
                                                              item.amount,
                                                              item.currency,
                                                          )}
                                                </TableCell>
                                                <TableCell>
                                                    {formatDay(
                                                        item.effective_on,
                                                    )}
                                                    {item.expires_on !== null &&
                                                        ` → ${formatDay(item.expires_on)}`}
                                                </TableCell>
                                                <TableCell>
                                                    {item.is_active
                                                        ? 'Yes'
                                                        : 'No'}
                                                </TableCell>
                                            </TableRow>
                                        ))}
                                    </TableBody>
                                </Table>
                            </div>
                        )}
                    </CardContent>
                </Card>
            </main>
        </WorkspaceShell>
    );
}
