import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it } from 'vitest';
import { ActivityTimeline } from '@/components/activity-timeline';
import type { CompanyActivity } from '@/components/activity-timeline';
import { horizontalOverflowRisks } from '@/test/horizontal-overflow';

const activities: CompanyActivity[] = [
    {
        id: 'activity-1',
        action: 'agreement.transitioned',
        actor_name: 'Synthetic Manager',
        payload: {
            external_payload: {
                changes: { billing_cadence: { old: 'monthly', new: 'annual' } },
            },
        },
        created_at: '2026-08-29T20:00:00.000Z',
    },
    {
        id: 'activity-2',
        action: 'invoice.generated',
        actor_name: null,
        payload: {
            external_subject_id: 42,
            external_payload: { invoice_kind: 'cadence_period' },
        },
        created_at: '2026-08-29T19:00:00.000Z',
    },
];

describe('activity timeline', () => {
    it('shows collaboration events with plain labels and no content payload', () => {
        const actions = [
            'topic_created',
            'topic_updated',
            'topic_deleted',
            'comment_created',
            'comment_updated',
            'comment_deleted',
        ];
        render(
            <ActivityTimeline
                activities={actions.map((action) => ({
                    id: action,
                    action: `collaboration.${action}`,
                    actor_name: 'Synthetic author',
                    payload: {},
                    created_at: null,
                }))}
            />,
        );

        for (const label of [
            'Note or discussion added',
            'Note or discussion updated',
            'Note or discussion removed',
            'Comment added',
            'Comment updated',
            'Comment removed',
        ]) {
            expect(screen.getByText(label)).toBeVisible();
        }

        expect(
            screen.queryByText(/system activity|collaboration\./i),
        ).not.toBeInTheDocument();
    });

    it('says when a received payment needs a decision, and what the choices are', () => {
        render(
            <ActivityTimeline
                activities={[
                    'received_on_void_invoice',
                    'restored_on_void_invoice',
                    'received_over_invoice_balance',
                    'something_else',
                ].map((review) => ({
                    id: review,
                    action: 'invoice.payment_received',
                    actor_name: null,
                    payload: { review, amount: 10000 },
                    created_at: null,
                }))}
            />,
        );

        expect(
            screen.getByText(
                'Needs review: this payment arrived after the invoice was voided. The invoice stays void; refund the payment or bill it again.',
            ),
        ).toBeInTheDocument();
        expect(
            screen.getByText(
                'Needs review: this payment was restored after the invoice was voided. The invoice stays void; refund the payment or bill it again.',
            ),
        ).toBeInTheDocument();
        expect(
            screen.getByText(
                'Needs review: this payment arrived for more than the invoice still owed. The excess is held as client credit; refund it or keep it as credit.',
            ),
        ).toBeInTheDocument();
        expect(screen.getAllByText(/^Needs review/)).toHaveLength(3);
    });

    it('exposes the server-provided correction evidence capability', () => {
        const href =
            '/workspaces/synthetic/invoices/synthetic/corrections/synthetic';
        render(
            <ActivityTimeline
                activities={[
                    {
                        id: 'synthetic-correction',
                        action: 'invoice.corrected',
                        actor_name: 'Synthetic Manager',
                        payload: {},
                        created_at: null,
                        correction_url: href,
                    },
                ]}
            />,
        );
        expect(
            screen.getByRole('link', { name: 'View correction evidence' }),
        ).toHaveAttribute('href', href);
    });

    it('names a reversed refund as a reversal, not another refund', () => {
        render(
            <ActivityTimeline
                activities={[
                    {
                        id: 'synthetic-refund',
                        action: 'invoice.payment_refunded',
                        actor_name: null,
                        payload: { refunded_amount: 400 },
                        created_at: '2026-08-29T19:00:00.000Z',
                    },
                    {
                        id: 'synthetic-reversal',
                        action: 'invoice.payment_refund_reversed',
                        actor_name: null,
                        payload: {
                            refunded_amount: 0,
                            previous_refunded_amount: 400,
                        },
                        created_at: '2026-08-29T20:00:00.000Z',
                    },
                ]}
            />,
        );
        expect(screen.getByText('Payment refunded')).toBeVisible();
        expect(screen.getByText('Refund reversed')).toBeVisible();
    });

    it('surfaces notable events and keeps system noise available on demand', async () => {
        const user = userEvent.setup();
        render(<ActivityTimeline activities={activities} />);

        expect(screen.getByText('Agreement transitioned')).toBeVisible();
        expect(
            screen.getByText('billing cadence monthly → annual'),
        ).toBeVisible();
        expect(screen.getByText('By Synthetic Manager')).toBeVisible();
        expect(screen.queryByText('Invoice generated')).not.toBeInTheDocument();

        await user.click(
            screen.getByRole('button', { name: 'Show system activity (1)' }),
        );

        expect(screen.getByText('Invoice generated')).toBeVisible();
        expect(screen.getByText('cadence period')).toBeVisible();
        expect(screen.getByText('System')).toBeVisible();
    });

    it('explains an empty history without rendering controls', () => {
        render(<ActivityTimeline activities={[]} />);

        expect(
            screen.getByText(
                'No activity has been logged for this client yet.',
            ),
        ).toBeVisible();
        expect(screen.queryByRole('button')).not.toBeInTheDocument();
    });

    it('renders the native public-subject shape without an import wrapper', () => {
        render(
            <ActivityTimeline
                activities={[
                    {
                        id: 'activity-native',
                        action: 'invoice.issued',
                        actor_name: 'Synthetic Manager',
                        subject_type: 'client_invoice',
                        subject_id: '11111111-1111-4111-8111-111111111111',
                        payload: { invoice_kind: 'ad_hoc' },
                        created_at: '2026-08-30T00:00:00.000Z',
                    },
                ]}
            />,
        );

        expect(screen.getByText('Invoice issued')).toBeVisible();
        expect(screen.getByText('ad hoc')).toBeVisible();
        expect(screen.getByText('By Synthetic Manager')).toBeVisible();
    });
});

/**
 * A date correction is the record that justifies allowing the edit.
 *
 * The service writes `invoice.payment_date_corrected` carrying the date it
 * replaced, and the whole argument for permitting a date-only edit at all - in
 * a codebase with no payment-edit path - was that the change would be recorded.
 * An action absent from these maps is classified as system noise and folded
 * away behind a button, with the two dates it carries rendered nowhere even
 * when it is expanded, which is an audit record nobody can see.
 */
describe('a corrected payment date', () => {
    const corrected: CompanyActivity = {
        id: 'activity-3',
        action: 'invoice.payment_date_corrected',
        actor_name: 'Synthetic Operator',
        payload: {
            amount: 4000,
            currency: 'USD',
            previous_received_on: '2026-08-25',
            received_on: '2026-08-18',
        },
        created_at: '2026-08-29T18:00:00.000Z',
    };

    it('is shown without expanding system activity, with both dates', () => {
        render(<ActivityTimeline activities={[corrected]} />);

        expect(screen.getByText('Payment date corrected')).toBeVisible();
        expect(
            screen.getByText('Received Aug 25, 2026 → Aug 18, 2026'),
        ).toBeVisible();
        // Nothing was hidden, so there is no disclosure control at all.
        expect(screen.queryByRole('button')).toBeNull();
    });

    /** An imported payment can carry no date, and the correction still reads. */
    it('says so when the payment had no date to begin with', () => {
        render(
            <ActivityTimeline
                activities={[
                    {
                        ...corrected,
                        payload: {
                            ...corrected.payload,
                            previous_received_on: null,
                        },
                    },
                ]}
            />,
        );

        expect(
            screen.getByText('Received not recorded → Aug 18, 2026'),
        ).toBeVisible();
    });

    /**
     * An imported payload carrying a `received_on` of its own is a payment's
     * date, not a change to one, so it is not read as a correction.
     */
    it('does not read an imported payment date as a correction', () => {
        render(
            <ActivityTimeline
                activities={[
                    {
                        id: 'activity-4',
                        action: 'invoice.payment_received',
                        actor_name: null,
                        payload: {
                            external_payload: { received_on: '2026-08-18' },
                        },
                        created_at: '2026-08-29T17:00:00.000Z',
                    },
                ]}
            />,
        );

        expect(screen.getByText('Payment received')).toBeVisible();
        expect(screen.queryByText(/Received /)).toBeNull();
    });
});

/**
 * The general payment correction carries a before/after of only the fields
 * that changed and the reason it was made; both are the audit record, so both
 * are shown without expanding system activity.
 */
describe('a corrected payment', () => {
    it('shows each changed field, its dates as dates, and the reason', () => {
        render(
            <ActivityTimeline
                activities={[
                    {
                        id: 'activity-4',
                        action: 'invoice.payment_corrected',
                        actor_name: 'Synthetic Operator',
                        payload: {
                            amount: 4000,
                            currency: 'USD',
                            changes: {
                                method: { old: 'wire', new: 'ach' },
                                reference: { old: null, new: 'SYN-REF-1' },
                                received_on: {
                                    old: '2026-08-25',
                                    new: '2026-08-18',
                                },
                            },
                            reason: 'Synthetic bank statement reconciliation',
                        },
                        created_at: '2026-08-29T18:00:00.000Z',
                    },
                ]}
            />,
        );

        expect(screen.getByText('Payment corrected')).toBeVisible();
        expect(
            screen.getByText(
                'method wire → ach, reference none → SYN-REF-1, received on Aug 25, 2026 → Aug 18, 2026 · Reason: Synthetic bank statement reconciliation',
            ),
        ).toBeVisible();
        expect(screen.queryByRole('button')).toBeNull();
    });
});

/**
 * A correction records references, notes and reasons verbatim, and a
 * reference is often one unbroken identifier. Each has to wrap inside the
 * card rather than push the page open.
 */
describe('an oversized correction record', () => {
    it('gives every unbreakable run somewhere to go', () => {
        const unbroken = 'SYN'.padEnd(255, 'X');
        const { container } = render(
            <ActivityTimeline
                activities={[
                    {
                        id: 'activity-oversized',
                        action: 'invoice.payment_corrected',
                        actor_name: 'Synthetic'.padEnd(120, 'Y'),
                        payload: {
                            changes: {
                                reference: { old: unbroken, new: unbroken },
                                notes: { old: null, new: 'N'.padEnd(121, 'N') },
                            },
                            reason: 'R'.padEnd(500, 'R'),
                        },
                        created_at: '2026-08-29T18:00:00.000Z',
                    },
                ]}
            />,
        );

        expect(horizontalOverflowRisks(container)).toEqual([]);
    });
});

/**
 * A draft's due date moves what the client will be told they owe and when, so
 * the entry says from which day to which, without expanding system activity.
 */
describe('updated draft details', () => {
    it('shows the old and new due date and whether the notes changed', () => {
        render(
            <ActivityTimeline
                activities={[
                    {
                        id: 'activity-details',
                        action: 'invoice.details_updated',
                        actor_name: 'Synthetic Operator',
                        payload: {
                            invoice_kind: 'cadence_period',
                            due_date: { old: '2026-09-30', new: '2026-10-15' },
                            notes_changed: true,
                        },
                        created_at: '2026-10-08T18:00:00.000Z',
                    },
                ]}
            />,
        );

        expect(screen.getByText('Invoice details updated')).toBeVisible();
        expect(
            screen.getByText(/^due date .+ → .+, notes changed$/),
        ).toBeVisible();
        expect(screen.queryByText('cadence period')).not.toBeInTheDocument();
    });

    it('shows a changed scheduled issue date and leaves an unchanged due date out', () => {
        render(
            <ActivityTimeline
                activities={[
                    {
                        id: 'activity-scheduled',
                        action: 'invoice.details_updated',
                        actor_name: 'Synthetic Operator',
                        payload: {
                            invoice_kind: 'ad_hoc',
                            due_date: { old: '2026-10-30', new: '2026-10-30' },
                            scheduled_issue_date: {
                                old: null,
                                new: '2026-11-01',
                            },
                            notes_changed: false,
                        },
                        created_at: '2026-10-08T18:00:00.000Z',
                    },
                ]}
            />,
        );

        expect(
            screen.getByText(/^scheduled issue date none → .+$/),
        ).toBeVisible();
        expect(screen.queryByText(/due date/)).toBeNull();
    });

    it('reads an invoice issued, reopened and reissued as one history, newest first', () => {
        const at = (day: number) => `2026-09-0${day}T12:00:00.000Z`;
        render(
            <ActivityTimeline
                activities={[
                    {
                        id: 'reissued',
                        action: 'invoice.reissued',
                        actor_name: 'Synthetic Manager',
                        payload: {
                            invoice_kind: 'cadence_period',
                            revision: 2,
                        },
                        created_at: at(3),
                    },
                    {
                        id: 'reopened',
                        action: 'invoice.reopened',
                        actor_name: 'Synthetic Manager',
                        payload: {
                            invoice_kind: 'cadence_period',
                            reason: 'Late approvals missed the application',
                        },
                        created_at: at(2),
                    },
                    {
                        id: 'issued',
                        action: 'invoice.issued',
                        actor_name: 'Synthetic Manager',
                        payload: { invoice_kind: 'cadence_period' },
                        created_at: at(1),
                    },
                ]}
            />,
        );

        expect(
            screen
                .getAllByRole('listitem')
                .map((item) => item.querySelector('.font-medium')?.textContent),
        ).toEqual(['Invoice reissued', 'Invoice reopened', 'Invoice issued']);
        expect(
            screen.getByText('Reason: Late approvals missed the application'),
        ).toBeVisible();
        expect(screen.queryByText(/system activity/)).toBeNull();
    });
});
