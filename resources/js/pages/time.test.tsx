import {
    act,
    fireEvent,
    render,
    screen,
    waitFor,
    within,
} from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { apiRequest } from '@/lib/api';
import TimeSheet from '@/pages/time';
vi.mock('@/lib/api', () => ({
    apiRequest: vi.fn(() => new Promise(() => {})),
    newIdempotencyKey: () => crypto.randomUUID(),
}));
import { clientReviewFixture } from '@/test/client-review-fixture';
import { horizontalOverflowRisks } from '@/test/horizontal-overflow';
import { sharedPageProps } from '@/test/shared-page-props';
import { workspaceNavigation } from '@/test/workspace-navigation';
import type { WorkspaceNavigation } from '@/types/navigation';
import type {
    Capacity,
    CompanyOption,
    Month,
    TimeEntry,
    TimeSheetProps,
} from '@/types/time-sheet';

const inertia = vi.hoisted(() => ({
    delete: vi.fn(),
    get: vi.fn(),
    patch: vi.fn(),
    post: vi.fn(),
    visit: vi.fn(),
    reload: vi.fn(),
}));

let navigation: WorkspaceNavigation | null = null;

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: ({ href, children }: { href: string; children: ReactNode }) => (
        <a href={href}>{children}</a>
    ),
    router: inertia,
    // The shell owns the navbar, and `workspace-shell.test.tsx` owns the
    // tests for it. A null payload renders the sheet without chrome, which
    // keeps these about the sheet's own controls.
    usePage: () => ({
        props: sharedPageProps({ workspaceNavigation: navigation }),
    }),
}));

beforeEach(() => {
    navigation = null;
});

function entry(overrides: Partial<TimeEntry> = {}): TimeEntry {
    return {
        id: 'entry-1',
        version: 'version-1',
        author_id: 'author-1',
        project_id: 'project-1',
        task_id: null,
        invoice_id: null,
        allocation_state: 'unallocated',
        web_url: '/synthetic/time-entry',
        update_url: '/synthetic/update-time',
        delete_url: '/synthetic/delete-time',
        worked_on: '2026-08-23',
        minutes: 60,
        description: 'Review implementation',
        client_visible_description: null,
        client_review: clientReviewFixture(),
        settle_dispute: null,
        is_billable: true,
        is_deferred: false,
        is_visible_to_client: false,
        subcontractor_billing_mode: null,
        status: 'draft',
        project: { id: 'project-1', name: 'Main project' },
        task: null,
        worker: 'Synthetic Manager',
        invoice: null,
        invoice_terms: null,
        can_edit: true,
        can_approve: true,
        unapprove_url: null,
        ...overrides,
    };
}

function company(canLogTime = true): CompanyOption {
    return {
        id: 'company-1',
        name: 'Synthetic Client',
        projects: [
            {
                id: 'project-1',
                name: 'Main project',
                can_log_time: canLogTime,
                log_time_url: canLogTime ? '/synthetic/log-time' : null,
                tasks: [],
            },
        ],
    };
}

function quietMonth(key: string, label: string, unusedHours = 0): Month {
    return {
        key,
        label,
        total_minutes: 0,
        billable_minutes: 0,
        deferred_minutes: 0,
        capacity:
            unusedHours === 0
                ? []
                : [
                      {
                          agreement: 'Synthetic Monthly Retainer',
                          cycle_start: `${key}-01`,
                          available_hours: unusedHours,
                          retainer_hours: unusedHours,
                          rollover_in_hours: 0,
                          expired_hours: 0,
                          rollover_months: null,
                          deficit_offset_hours: 0,
                          worked_hours: 0,
                          unused_hours: unusedHours,
                          over_hours: 0,
                          carried_deficit_hours: 0,
                          remaining_rollover: 0,
                          balance_hours: unusedHours,
                          billed_overage_hours: 0,
                          spent_earlier_in_cycle_hours: 0,
                          billed_hours: unusedHours,
                          pending_minutes: 0,
                      },
                  ],
        entries: [],
    };
}

/**
 * A worked month with a capacity strip, for the arithmetic the strip states.
 *
 * Defaults describe the plain case - ten hours sold, four worked, nothing
 * carried and nothing owed - so a test names only the figures it is about.
 */
function workedMonth(overrides: Partial<Capacity> = {}): Month {
    const capacity: Capacity = {
        agreement: 'Synthetic Monthly Retainer',
        cycle_start: '',
        available_hours: 10,
        retainer_hours: 10,
        rollover_in_hours: 0,
        expired_hours: 0,
        rollover_months: 2,
        deficit_offset_hours: 0,
        worked_hours: 4,
        unused_hours: 6,
        over_hours: 0,
        carried_deficit_hours: 0,
        remaining_rollover: 0,
        balance_hours: 6,
        billed_overage_hours: 0,
        spent_earlier_in_cycle_hours: 0,
        billed_hours: 10,
        pending_minutes: 0,
        ...overrides,
    };

    return {
        key: '2026-07',
        label: 'July 2026',
        total_minutes: Math.round(capacity.worked_hours * 60),
        billable_minutes: Math.round(capacity.worked_hours * 60),
        deferred_minutes: 0,
        capacity: [capacity],
        entries: [entry({ worked_on: '2026-07-04' })],
    };
}

function props({
    canLogTime = true,
    timeEntry = entry(),
    months,
}: {
    canLogTime?: boolean;
    timeEntry?: TimeEntry;
    months?: Month[];
} = {}): TimeSheetProps {
    return {
        workspace: {
            id: 'workspace-1',
            name: 'Synthetic Workspace',
            default_currency: 'USD',
            timezone: 'America/Los_Angeles',
        },
        actions: { approve: '/synthetic/approve-time' },
        approval_limit: 50,
        invoice_draft: null,
        filters: { company_id: 'company-1' },
        companies: [company(canLogTime)],
        months: months ?? [
            {
                key: '2026-08',
                label: 'August 2026',
                total_minutes: timeEntry.minutes,
                billable_minutes: timeEntry.minutes,
                deferred_minutes: 0,
                capacity: [],
                entries: [timeEntry],
            },
        ],
    };
}

describe('time sheet controls', () => {
    /**
     * The theme control, the palette trigger and the client switcher are the
     * navbar's, and the page used to render a second copy of each whenever it
     * decided it was on a chrome-less route. One owner means the count is one
     * wherever the sheet is mounted, rather than one or two depending on which
     * route reached it.
     */
    it.each([
        ['without the shell', null],
        ['inside the shell', workspaceNavigation()],
    ])('renders exactly one appearance selector %s', (_name, payload) => {
        navigation = payload;

        render(<TimeSheet {...props()} />);

        expect(
            screen.queryAllByRole('combobox', { name: 'Appearance' }),
        ).toHaveLength(payload === null ? 0 : 1);
    });

    /**
     * The route names the client and the navbar switches it. A second picker
     * here is how a screen ends up showing one client's time under another
     * client's name.
     */
    it('offers no client picker of its own', () => {
        navigation = workspaceNavigation();

        render(<TimeSheet {...props()} />);

        expect(
            screen.queryByRole('combobox', { name: /client/i }),
        ).not.toBeInTheDocument();
    });

    it.each([
        ['flat_hourly', 'Subcontractor · billed separately'],
        ['retainer', 'Subcontractor · retainer'],
        ['direct', 'Subcontractor · direct'],
    ] as const)(
        'labels %s subcontractor time by billing treatment',
        (mode, label) => {
            render(
                <TimeSheet
                    {...props({
                        timeEntry: entry({ subcontractor_billing_mode: mode }),
                    })}
                />,
            );

            expect(screen.getByText(label)).toBeInTheDocument();
        },
    );

    it('does not label a row when the financial mode snapshot is omitted', () => {
        render(
            <TimeSheet
                {...props({
                    timeEntry: entry({
                        subcontractor_billing_mode: undefined,
                    }),
                })}
            />,
        );

        expect(screen.queryByText(/Subcontractor ·/)).not.toBeInTheDocument();
    });

    it('approves only the supplied batch limit and retains the remaining selection', async () => {
        const data = props();
        data.approval_limit = 2;
        data.months[0].entries = [1, 2, 3].map((index) =>
            entry({
                id: `entry-${index}`,
                description: `Synthetic batch ${index}`,
                version: `version-${index}`,
            }),
        );
        vi.mocked(apiRequest).mockResolvedValueOnce({
            ok: true,
            status: 200,
            data: { approved_ids: ['entry-1', 'entry-2'] },
        });
        render(<TimeSheet {...data} />);
        const user = userEvent.setup();

        for (const index of [1, 2, 3]) {
            await user.click(
                screen.getByRole('checkbox', {
                    name: `Select Synthetic batch ${index}`,
                }),
            );
        }

        await user.click(
            screen.getByRole('button', { name: 'Approve 2 of 3' }),
        );
        expect(apiRequest).toHaveBeenCalledWith(
            'POST',
            '/synthetic/approve-time',
            {
                entries: [
                    { id: 'entry-1', expected_version: 'version-1' },
                    { id: 'entry-2', expected_version: 'version-2' },
                ],
            },
        );
        await waitFor(() => expect(inertia.reload).toHaveBeenCalledOnce());
        await act(async () => inertia.reload.mock.calls[0][0].onFinish());
        expect(screen.getByText(/1 selected/)).toBeInTheDocument();
        expect(
            screen.getByRole('checkbox', { name: 'Select Synthetic batch 1' }),
        ).not.toBeChecked();
        expect(
            screen.getByRole('checkbox', { name: 'Select Synthetic batch 2' }),
        ).not.toBeChecked();
        expect(
            screen.getByRole('checkbox', { name: 'Select Synthetic batch 3' }),
        ).toBeChecked();
    });

    it('opens logging on the project supplied by the server', async () => {
        const data = { ...props(), log_project_id: 'project-2' };
        data.companies[0].projects.push({
            id: 'project-2',
            name: 'Synthetic second project',
            can_log_time: true,
            log_time_url: '/synthetic/log-time',
            tasks: [],
        });
        render(<TimeSheet {...data} />);
        expect(screen.getByRole('dialog')).toBeInTheDocument();
        expect(
            screen.getByRole('combobox', { name: 'Project' }),
        ).toHaveTextContent('Synthetic second project');
        const user = userEvent.setup();
        await user.type(
            screen.getByLabelText('Work performed'),
            'Synthetic project-specific work',
        );
        await user.click(
            within(screen.getByRole('dialog')).getByRole('button', {
                name: 'Log time',
            }),
        );
        expect(apiRequest).toHaveBeenCalledWith(
            'POST',
            '/synthetic/log-time',
            { entries: [expect.objectContaining({ project_id: 'project-2' })] },
            expect.any(String),
        );
    });

    it('keeps bulk approval single-flight until the request finishes', async () => {
        const user = userEvent.setup();
        render(<TimeSheet {...props()} />);

        await user.click(
            screen.getByRole('checkbox', {
                name: 'Select Review implementation',
            }),
        );

        const selection = screen.getByText(/1 selected/).parentElement;
        expect(selection).not.toBeNull();

        const bulkApprove = within(selection as HTMLElement).getByRole(
            'button',
            { name: 'Approve' },
        );
        const rowApprove = screen
            .getAllByRole('button', { name: 'Approve' })
            .find((button) => button !== bulkApprove);
        expect(rowApprove).toBeDefined();

        await user.click(bulkApprove);

        expect(vi.mocked(apiRequest)).toHaveBeenCalledTimes(1);
        expect(bulkApprove).toBeDisabled();
        expect(rowApprove).toBeDisabled();

        await user.click(bulkApprove);
        await user.click(rowApprove as HTMLElement);

        expect(vi.mocked(apiRequest)).toHaveBeenCalledTimes(1);
    });

    it('keeps row approval single-flight until the request finishes', async () => {
        const user = userEvent.setup();
        render(<TimeSheet {...props()} />);
        const approve = screen.getByRole('button', { name: 'Approve' });

        await user.click(approve);

        expect(vi.mocked(apiRequest)).toHaveBeenCalledTimes(1);
        expect(approve).toBeDisabled();

        await user.click(approve);

        expect(vi.mocked(apiRequest)).toHaveBeenCalledTimes(1);
    });

    it('withdraws an approval at the URL the server sent, once', async () => {
        const user = userEvent.setup();
        render(
            <TimeSheet
                {...props({
                    timeEntry: entry({
                        status: 'approved',
                        can_edit: false,
                        can_approve: false,
                        unapprove_url:
                            '/workspaces/workspace-1/time-entries/entry-1/unapprove',
                    }),
                })}
            />,
        );
        const unapprove = screen.getByRole('button', { name: 'Unapprove' });

        await user.click(unapprove);

        expect(vi.mocked(apiRequest)).toHaveBeenCalledTimes(1);
        expect(vi.mocked(apiRequest)).toHaveBeenCalledWith(
            'POST',
            '/workspaces/workspace-1/time-entries/entry-1/unapprove',
            { expected_version: 'version-1' },
        );
        expect(unapprove).toBeDisabled();

        await user.click(unapprove);

        expect(vi.mocked(apiRequest)).toHaveBeenCalledTimes(1);
    });

    it('shows a client dispute, holds it, and answers it at the URL the server sent', async () => {
        const user = userEvent.setup();
        vi.mocked(apiRequest).mockResolvedValueOnce({
            ok: true,
            status: 200,
            data: {},
        });
        render(
            <TimeSheet
                {...props({
                    timeEntry: entry({
                        status: 'approved',
                        can_edit: false,
                        can_approve: false,
                        client_review: clientReviewFixture({
                            state: 'disputed',
                            state_label: 'Disputed by the client',
                            held: true,
                            dispute_note:
                                'Synthetic: this was one hour, not two.',
                        }),
                        settle_dispute: {
                            url: '/workspaces/workspace-1/time-entries/entry-1/dispute/settle',
                            outcomes: ['answered'],
                        },
                    }),
                })}
            />,
        );

        expect(screen.getByText('Disputed')).toBeVisible();
        expect(
            screen.getByText(/Synthetic: this was one hour, not two\./),
        ).toBeVisible();
        expect(screen.getByText(/held out of billing/)).toBeVisible();

        await user.click(screen.getByRole('button', { name: 'Disputed (1)' }));
        await user.click(
            screen.getByRole('button', { name: 'Respond to dispute' }),
        );
        expect(
            screen.queryByRole('button', { name: 'Write off' }),
        ).not.toBeInTheDocument();
        const send = screen.getByRole('button', { name: 'Send answer' });
        expect(send).toBeDisabled();
        await user.type(
            screen.getByLabelText('Your reply'),
            'Synthetic: corrected to one hour.',
        );
        await user.click(send);

        expect(vi.mocked(apiRequest)).toHaveBeenCalledWith(
            'POST',
            '/workspaces/workspace-1/time-entries/entry-1/dispute/settle',
            {
                expected_version: 'version-1',
                outcome: 'answered',
                reply: 'Synthetic: corrected to one hour.',
                confirm: true,
            },
        );
    });

    it('offers a project approver only the write-off the server sent', async () => {
        const user = userEvent.setup();
        render(
            <TimeSheet
                {...props({
                    timeEntry: entry({
                        status: 'approved',
                        can_edit: false,
                        can_approve: false,
                        client_review: clientReviewFixture({
                            state: 'disputed',
                            held: true,
                        }),
                        settle_dispute: {
                            url: '/workspaces/workspace-1/time-entries/entry-1/dispute/settle',
                            outcomes: ['written_off'],
                        },
                    }),
                })}
            />,
        );

        await user.click(screen.getByRole('button', { name: 'Disputed (1)' }));
        await user.click(
            screen.getByRole('button', { name: 'Respond to dispute' }),
        );

        expect(screen.getByRole('button', { name: 'Write off' })).toBeVisible();
        expect(
            screen.queryByRole('button', { name: 'Send answer' }),
        ).not.toBeInTheDocument();
        expect(screen.queryByText(/Answering puts it back/)).toBeNull();
        expect(screen.getByText(/never billed/)).toBeVisible();
    });

    it('offers no response to a dispute the server gave no way to settle', () => {
        render(
            <TimeSheet
                {...props({
                    timeEntry: entry({
                        client_review: clientReviewFixture({
                            state: 'disputed',
                        }),
                    }),
                })}
            />,
        );

        expect(screen.getByText('Disputed')).toBeVisible();
        expect(
            screen.queryByRole('button', { name: 'Respond to dispute' }),
        ).not.toBeInTheDocument();
    });

    it('offers no withdrawal the server did not send', () => {
        render(<TimeSheet {...props()} />);

        expect(
            screen.queryByRole('button', { name: 'Unapprove' }),
        ).not.toBeInTheDocument();
    });

    it('keeps deletion single-flight until the request finishes', async () => {
        const user = userEvent.setup();
        render(<TimeSheet {...props()} />);

        await user.click(screen.getByRole('button', { name: 'Delete' }));

        const confirmation = await screen.findByRole('alertdialog');
        const remove = within(confirmation).getByRole('button', {
            name: 'Delete',
        });

        await user.click(remove);

        expect(vi.mocked(apiRequest)).toHaveBeenCalledTimes(1);
        expect(remove).toBeDisabled();

        fireEvent.click(remove);

        expect(vi.mocked(apiRequest)).toHaveBeenCalledTimes(1);
    });

    it('does not offer time logging when no project is loggable', () => {
        render(<TimeSheet {...props({ canLogTime: false })} />);

        expect(
            screen.queryByRole('button', { name: 'Log time' }),
        ).not.toBeInTheDocument();
    });
});

/**
 * The sheet's window is twelve months, and a client worked for two of them
 * produced ten full cards - heading, capacity strip, empty table - to scroll
 * past before reaching anything worth reading.
 */
describe('months with nothing logged', () => {
    it('folds a run of empty months into one block of rows', () => {
        render(
            <TimeSheet
                {...props({
                    months: [
                        quietMonth('2026-07', 'July 2026', 30),
                        quietMonth('2026-06', 'June 2026', 30),
                    ],
                })}
            />,
        );

        const quiet = screen.getByRole('region', {
            name: 'Months with no time logged, June 2026 to July 2026',
        });

        expect(within(quiet).getAllByRole('listitem')).toHaveLength(2);
        expect(within(quiet).getByText('July 2026')).toBeInTheDocument();

        // No table, so no column headings to read past.
        expect(screen.queryByText('Work')).not.toBeInTheDocument();
    });

    it('names each quiet period separately when work splits the year', () => {
        render(
            <TimeSheet
                {...props({
                    months: [
                        quietMonth('2026-08', 'August 2026'),
                        workedMonth(),
                        quietMonth('2026-06', 'June 2026'),
                        quietMonth('2026-05', 'May 2026'),
                    ],
                })}
            />,
        );

        const periods = screen.getAllByRole('region', {
            name: /^Months with no time logged/,
        });

        expect(periods).toHaveLength(2);
        expect(periods[0]).toHaveAccessibleName(
            'Months with no time logged, August 2026',
        );
        expect(periods[1]).toHaveAccessibleName(
            'Months with no time logged, May 2026 to June 2026',
        );
    });

    /**
     * Folded, never dropped. "Did I log anything in April" is a question this
     * screen should answer, and a month that has silently disappeared cannot.
     */
    it('keeps an empty month in its place between two worked ones', () => {
        render(
            <TimeSheet
                {...props({
                    months: [
                        {
                            key: '2026-08',
                            label: 'August 2026',
                            total_minutes: 60,
                            billable_minutes: 60,
                            deferred_minutes: 0,
                            capacity: [],
                            entries: [entry()],
                        },
                        quietMonth('2026-07', 'July 2026'),
                        {
                            key: '2026-06',
                            label: 'June 2026',
                            total_minutes: 60,
                            billable_minutes: 60,
                            deferred_minutes: 0,
                            capacity: [],
                            entries: [entry({ id: 'entry-2' })],
                        },
                    ],
                })}
            />,
        );

        const labels = screen
            .getAllByText(/2026$/)
            .map((element) => element.textContent);

        expect(labels).toEqual(['August 2026', 'July 2026', 'June 2026']);
    });

    /**
     * The one thing an empty month still says: a retainer that sold thirty
     * hours and drew none is a fact about the engagement, not an absence of
     * one.
     */
    it('reports the retainer an empty month left unused', () => {
        render(
            <TimeSheet
                {...props({ months: [quietMonth('2026-07', 'July 2026', 30)] })}
            />,
        );

        expect(
            screen.getByText(/Nothing logged · 30\.00 h unused/),
        ).toBeInTheDocument();
    });

    it('says only that nothing was logged when there is no retainer', () => {
        render(
            <TimeSheet
                {...props({ months: [quietMonth('2026-07', 'July 2026')] })}
            />,
        );

        expect(screen.getByText('Nothing logged')).toBeInTheDocument();
    });
});

/**
 * The strip reported hours included, hours used and hours over, and left the
 * two questions an operator actually asks unanswered: where the engagement
 * stands overall, and how many of the hours worked have been paid for.
 */
describe('the capacity breakdown', () => {
    it('accounts for every hour between the grant and the availability', () => {
        render(
            <TimeSheet
                {...props({
                    months: [
                        workedMonth({
                            retainer_hours: 10,
                            deficit_offset_hours: 3,
                            rollover_in_hours: 5,
                            available_hours: 12,
                            worked_hours: 4,
                            unused_hours: 3,
                            remaining_rollover: 5,
                            balance_hours: 8,
                        }),
                    ],
                })}
            />,
        );

        const included = screen.getByText('Included this cycle');

        expect(included.nextSibling).toHaveTextContent('10.00 h');
        // The hours the client never got: an earlier overrun is repaid out of
        // this cycle's grant before any of it is available to work.
        expect(
            screen.getByText('Repaid earlier overrun').nextSibling,
        ).toHaveTextContent('\u22123.00 h');
        expect(screen.getByText('Carried in').nextSibling).toHaveTextContent(
            '5.00 h',
        );
        expect(screen.getByText('Available').nextSibling).toHaveTextContent(
            '12.00 h',
        );
    });

    /**
     * Unused hours, unspent carry-in and a deficit were three numbers on this
     * card, and no arrangement of them said whether the client was ahead of the
     * retainer or behind it.
     */
    it('states the carryover balance the cycle closes on', () => {
        render(
            <TimeSheet
                {...props({
                    months: [
                        workedMonth({
                            unused_hours: 3,
                            remaining_rollover: 5,
                            balance_hours: 8,
                        }),
                    ],
                })}
            />,
        );

        expect(
            screen.getByText('Carryover balance').nextSibling,
        ).toHaveTextContent('8.00 h');
        expect(
            screen.getByText(
                /Including 5\.00 h carried in from earlier cycles/,
            ),
        ).toBeInTheDocument();
    });

    it('shows a balance the client owes as a negative one', () => {
        render(
            <TimeSheet
                {...props({
                    months: [
                        workedMonth({
                            available_hours: 10,
                            worked_hours: 14,
                            unused_hours: 0,
                            over_hours: 4,
                            carried_deficit_hours: 6,
                            balance_hours: -6,
                        }),
                    ],
                })}
            />,
        );

        expect(
            screen.getByText('Carryover balance').nextSibling,
        ).toHaveTextContent('\u22126.00 h');
        // Four of those hours are this cycle's; the other two arrived owed.
        expect(
            screen.getByText(/Including 2\.00 h owed from earlier cycles/),
        ).toBeInTheDocument();
    });

    /**
     * Hours worked past the retainer and carried forward as a deficit are
     * unpaid; the same hours once invoiced are paid. A card reporting only
     * "included" and "over" draws them identically.
     */
    it('separates the hours billed from the hours included', () => {
        render(
            <TimeSheet
                {...props({
                    months: [
                        workedMonth({
                            retainer_hours: 10,
                            worked_hours: 13,
                            unused_hours: 0,
                            over_hours: 3,
                            carried_deficit_hours: 0,
                            balance_hours: 0,
                            billed_overage_hours: 3,
                            billed_hours: 13,
                        }),
                    ],
                })}
            />,
        );

        expect(screen.getByText('Billed').nextSibling).toHaveTextContent(
            '13.00 h',
        );
        expect(
            screen.getByText('Overage at the hourly rate').nextSibling,
        ).toHaveTextContent('3.00 h');
    });

    /**
     * A period retainer books the whole cycle's grant on the cycle's first
     * calendar month, so a later month of the same cycle read "0.00 h included
     * this cycle" above a real availability - the unexplainable figure this
     * breakdown exists to remove, reintroduced one cadence over.
     */
    it('reconciles a later month of a multi-month cycle', () => {
        render(
            <TimeSheet
                {...props({
                    months: [
                        workedMonth({
                            cycle_start: '2026-07-01',
                            retainer_hours: 30,
                            spent_earlier_in_cycle_hours: 23,
                            available_hours: 7,
                            worked_hours: 4,
                            unused_hours: 3,
                            balance_hours: 3,
                        }),
                    ],
                })}
            />,
        );

        expect(
            screen.getByText('Included this cycle').nextSibling,
        ).toHaveTextContent('30.00 h');
        expect(
            screen.getByText('Used earlier in this cycle').nextSibling,
        ).toHaveTextContent('\u221223.00 h');
        expect(screen.getByText('Available').nextSibling).toHaveTextContent(
            '7.00 h',
        );
    });

    /**
     * "Carryover balance" printed directly above "Unused hours do not carry
     * forward" is the card contradicting itself in two adjacent lines.
     */
    it('calls the balance a closing one when nothing carries forward', () => {
        render(
            <TimeSheet
                {...props({
                    months: [workedMonth({ rollover_months: null })],
                })}
            />,
        );

        expect(
            screen.getByText('Closing balance').nextSibling,
        ).toHaveTextContent('6.00 h');
        expect(screen.queryByText('Carryover balance')).not.toBeInTheDocument();
        expect(
            screen.getByText('Unused hours do not carry forward.'),
        ).toBeInTheDocument();
    });

    /**
     * The ledger reads charged overage only on a monthly cadence, so on any
     * other the figure is a zero meaning "not computed". A quarterly retainer
     * is exactly the shape that carries interim overage invoices, so the wrong
     * reading of that zero is the one a reader would take.
     */
    it('says nothing about billing where the ledger computed none', () => {
        render(
            <TimeSheet
                {...props({
                    months: [
                        workedMonth({
                            billed_hours: null,
                            billed_overage_hours: null,
                        }),
                    ],
                })}
            />,
        );

        expect(screen.queryByText('Billed')).not.toBeInTheDocument();
        // The rest of the card still reports, so this is an omission of the
        // one unknown figure rather than of the strip.
        expect(screen.getByText('Available')).toBeInTheDocument();
    });

    it('names a negative charge as the correction it is', () => {
        render(
            <TimeSheet
                {...props({
                    months: [
                        workedMonth({
                            billed_overage_hours: -2,
                            billed_hours: 8,
                        }),
                    ],
                })}
            />,
        );

        expect(
            screen.getByText('Reversed by a correction').nextSibling,
        ).toHaveTextContent('\u22122.00 h');
    });
});

/**
 * The breakdown put a label and a figure on one row inside a card that is one
 * of several across the width of a month. jsdom measures nothing, so the check
 * is the shape: an agreement titled with an unbroken run has to have somewhere
 * for the overflow to go, or the card sizes the row and the row sizes the page.
 */
describe('the capacity breakdown under hostile data', () => {
    it('leaves nothing that can push the page sideways', () => {
        const { container } = render(
            <TimeSheet
                {...props({
                    months: [
                        workedMonth({
                            agreement:
                                'Synthetic-Retainer-Agreement-With-A-Title-Nobody-Would-Type-And-No-Spaces-In-It',
                            rollover_in_hours: 5,
                            deficit_offset_hours: 3,
                            expired_hours: 2,
                            billed_overage_hours: 3,
                            pending_minutes: 90,
                        }),
                    ],
                })}
            />,
        );

        expect(horizontalOverflowRisks(container)).toEqual([]);
    });
});

describe('drafting an invoice from selected time', () => {
    beforeEach(() => {
        vi.clearAllMocks();
        vi.mocked(apiRequest).mockImplementation(() => new Promise(() => {}));
        inertia.reload.mockImplementation(
            (options: { onSuccess?: () => void; onFinish?: () => void }) => {
                options.onSuccess?.();
                options.onFinish?.();
            },
        );
    });

    function invoiceProps(): TimeSheetProps {
        return {
            ...props({
                timeEntry: entry({
                    status: 'approved',
                    can_approve: false,
                    can_edit: false,
                    invoice_terms: {
                        currency: 'USD',
                        unit_amount: 12345,
                        total_amount: 206,
                    },
                    minutes: 1,
                }),
            }),
            invoice_draft: {
                url: '/synthetic/authorized-invoice-draft',
                company_id: 'synthetic-company',
            },
        };
    }

    async function review() {
        const user = userEvent.setup();
        await user.click(
            screen.getByRole('button', { name: 'Select time to invoice' }),
        );
        await user.click(
            screen.getByRole('checkbox', {
                name: 'Select Review implementation for invoice',
            }),
        );
        await user.click(
            screen.getByRole('button', { name: 'Review draft invoice' }),
        );

        return user;
    }

    it('adds selected time to the named draft using its version and preserves invoice metadata', async () => {
        const values = invoiceProps();
        values.invoice_draft = {
            company_id: 'synthetic-company',
            url: '/synthetic/draft/time',
            target: {
                number: 'SYNTHETIC-DRAFT',
                currency: 'USD',
                total_amount: 500,
                version: 'current-draft-version',
                href: '/synthetic/draft',
            },
        };
        render(<TimeSheet {...values} />);
        const user = userEvent.setup();
        await user.click(
            screen.getByRole('checkbox', {
                name: 'Select Review implementation for invoice',
            }),
        );
        await user.click(
            screen.getByRole('button', { name: 'Review draft invoice' }),
        );
        expect(screen.getByText('New draft total: $7.06')).toBeVisible();
        expect(
            screen.queryByLabelText('Invoice number'),
        ).not.toBeInTheDocument();
        await user.click(
            screen.getByRole('button', { name: 'Add time to draft' }),
        );
        expect(vi.mocked(apiRequest)).toHaveBeenCalledWith(
            'POST',
            '/synthetic/draft/time',
            {
                expected_version: 'current-draft-version',
                time_entry_ids: ['entry-1'],
            },
            expect.any(String),
        );
    });

    it('refuses a selection in another currency than the existing draft', async () => {
        const values = invoiceProps();
        values.invoice_draft = {
            company_id: 'synthetic-company',
            url: '/synthetic/draft/time',
            target: {
                number: 'SYNTHETIC-DRAFT',
                currency: 'EUR',
                total_amount: 500,
                version: 'current-draft-version',
                href: '/synthetic/draft',
            },
        };
        render(<TimeSheet {...values} />);
        const user = userEvent.setup();
        await user.click(
            screen.getByRole('checkbox', {
                name: 'Select Review implementation for invoice',
            }),
        );
        await user.click(
            screen.getByRole('button', { name: 'Review draft invoice' }),
        );
        expect(
            screen.getByRole('button', { name: 'Add time to draft' }),
        ).toBeDisabled();
        expect(inertia.post).not.toHaveBeenCalled();
    });

    it('does not offer invoice creation without the server action', () => {
        render(<TimeSheet {...props()} />);
        expect(
            screen.queryByRole('button', { name: 'Select time to invoice' }),
        ).not.toBeInTheDocument();
    });

    it('previews server-priced approved time and posts only selected IDs to the supplied URL', async () => {
        const data = invoiceProps();
        data.months[0].entries.push(
            entry({ id: 'draft-entry', description: 'Unapproved work' }),
        );
        render(<TimeSheet {...data} />);
        const user = await review();
        expect(
            screen.queryByRole('checkbox', {
                name: 'Select Unapproved work for invoice',
            }),
        ).not.toBeInTheDocument();
        const dialog = screen.getByRole('dialog');
        expect(
            within(dialog).getByText('Draft total: $2.06'),
        ).toBeInTheDocument();
        await user.type(
            within(dialog).getByLabelText('Invoice number'),
            'SYN-SELECTED-1',
        );
        await user.click(
            within(dialog).getByRole('button', {
                name: 'Create draft invoice',
            }),
        );
        expect(vi.mocked(apiRequest)).toHaveBeenCalledTimes(1);
        expect(vi.mocked(apiRequest)).toHaveBeenCalledWith(
            'POST',
            '/synthetic/authorized-invoice-draft',
            expect.objectContaining({
                company_id: 'synthetic-company',
                is_visible_to_client: false,
                invoice_number: 'SYN-SELECTED-1',
                currency: 'USD',
                time_entry_ids: ['entry-1'],
            }),
            expect.any(String),
        );
        expect(vi.mocked(apiRequest).mock.calls[0][2]).not.toHaveProperty(
            'lines',
        );
        expect(
            within(dialog).getByRole('button', { name: 'Creating draft…' }),
        ).toBeDisabled();
        await user.click(
            within(dialog).getByRole('button', { name: 'Creating draft…' }),
        );
        expect(vi.mocked(apiRequest)).toHaveBeenCalledTimes(1);
    });

    it('keeps the review and selection after an allocation race is refused', async () => {
        vi.mocked(apiRequest).mockResolvedValueOnce({
            ok: false,
            status: 422,
            message: 'Selected time has already been allocated to an invoice.',
        });
        render(<TimeSheet {...invoiceProps()} />);
        const user = await review();
        await user.type(screen.getByLabelText('Invoice number'), 'SYN-RETRY');
        await user.click(
            screen.getByRole('button', { name: 'Create draft invoice' }),
        );
        await screen.findByRole('alert');
        expect(screen.getByRole('alert')).toHaveTextContent(
            'already been allocated',
        );
        expect(screen.getByLabelText('Invoice number')).toHaveValue(
            'SYN-RETRY',
        );
        await user.click(screen.getByRole('button', { name: 'Cancel' }));
        expect(
            screen.getByRole('checkbox', {
                name: 'Select Review implementation for invoice',
            }),
        ).toBeChecked();
    });

    it('clears selection and form state only after successful creation', async () => {
        vi.mocked(apiRequest).mockResolvedValueOnce({
            ok: true,
            status: 201,
            data: {},
        });
        render(<TimeSheet {...invoiceProps()} />);
        const user = await review();
        await user.type(screen.getByLabelText('Invoice number'), 'SYN-FIRST');
        await user.type(
            screen.getByLabelText('Notes (optional)'),
            'First draft notes',
        );
        await user.click(
            screen.getByRole('button', { name: 'Create draft invoice' }),
        );
        await waitFor(() =>
            expect(screen.queryByRole('dialog')).not.toBeInTheDocument(),
        );
        await review();
        expect(screen.getByLabelText('Invoice number')).toHaveValue('');
        expect(screen.getByLabelText('Notes (optional)')).toHaveValue('');
    });

    it('refuses mixed currencies without silently converting the preview', async () => {
        const data = invoiceProps();
        data.months[0].entries.push(
            entry({
                id: 'eur-entry',
                description: 'Euro work',
                status: 'approved',
                can_approve: false,
                invoice_terms: {
                    currency: 'EUR',
                    unit_amount: 10000,
                    total_amount: 10000,
                },
            }),
        );
        render(<TimeSheet {...data} />);
        const user = userEvent.setup();
        await user.click(
            screen.getByRole('button', { name: 'Select time to invoice' }),
        );
        await user.click(
            screen.getByRole('checkbox', {
                name: 'Select Review implementation for invoice',
            }),
        );
        await user.click(
            screen.getByRole('checkbox', {
                name: 'Select Euro work for invoice',
            }),
        );
        await user.click(
            screen.getByRole('button', { name: 'Review draft invoice' }),
        );
        expect(screen.getByRole('alert')).toHaveTextContent('one currency');
        expect(
            screen.getByRole('button', { name: 'Create draft invoice' }),
        ).toBeDisabled();
        expect(inertia.post).not.toHaveBeenCalled();
    });

    it('contains oversized descriptions and project names in the review', async () => {
        const data = invoiceProps();
        const long = 'SyntheticLongDescription'.repeat(40);
        data.months[0].entries[0].description = long;
        data.months[0].entries[0].project.name = 'SyntheticProject'.repeat(40);
        render(<TimeSheet {...data} />);
        const user = userEvent.setup();
        await user.click(
            screen.getByRole('button', { name: 'Select time to invoice' }),
        );
        await user.click(
            screen.getByRole('checkbox', {
                name: `Select ${long} for invoice`,
            }),
        );
        await user.click(
            screen.getByRole('button', { name: 'Review draft invoice' }),
        );
        expect(horizontalOverflowRisks(screen.getByRole('dialog'))).toEqual([]);
        expect(
            within(screen.getByRole('dialog')).getByText(long),
        ).not.toHaveClass('truncate');
    });
    it.each([false, true])(
        'retains the selected-time request and modal across refreshed capabilities (existing draft=%s)',
        async (existing) => {
            const values = invoiceProps();

            if (existing) {
                values.invoice_draft = {
                    company_id: 'synthetic-company',
                    url: '/original-draft-time',
                    target: {
                        number: 'SYN-ORIGINAL',
                        currency: 'USD',
                        total_amount: 500,
                        version: 'original-draft-version',
                        href: '/synthetic/draft',
                    },
                };
            }

            const { rerender } = render(<TimeSheet {...values} />);
            const user = userEvent.setup();

            if (!existing) {
                await user.click(
                    screen.getByRole('button', {
                        name: 'Select time to invoice',
                    }),
                );
            }

            await user.click(
                screen.getByRole('checkbox', {
                    name: 'Select Review implementation for invoice',
                }),
            );
            await user.click(
                screen.getByRole('button', { name: 'Review draft invoice' }),
            );

            if (!existing) {
                await user.type(
                    screen.getByLabelText('Invoice number'),
                    'SYN-ORIGINAL',
                );
            }

            const dialog = screen.getByRole('dialog');
            const changed = structuredClone(values);
            changed.invoice_draft = {
                company_id: 'different-company',
                url: '/changed-time-draft',
                target: {
                    number: 'SYN-CONCURRENT',
                    currency: 'EUR',
                    total_amount: 900,
                    version: 'new-draft-version',
                    href: '/changed-draft',
                },
            };
            changed.months[0].entries = [];
            rerender(<TimeSheet {...changed} />);
            expect(
                within(dialog).getByText('Review implementation'),
            ).toBeVisible();
            vi.mocked(apiRequest).mockResolvedValueOnce({
                ok: false,
                status: 408,
                message: 'Synthetic timeout',
            });
            await user.click(
                within(dialog).getByRole('button', {
                    name: existing
                        ? 'Add time to draft'
                        : 'Create draft invoice',
                }),
            );
            await within(dialog).findByRole('button', {
                name: 'Check original request',
            });
            const original = vi.mocked(apiRequest).mock.calls[0];
            expect(original[1]).toBe(
                existing
                    ? '/original-draft-time'
                    : '/synthetic/authorized-invoice-draft',
            );
            expect(original[2]).toMatchObject(
                existing
                    ? {
                          expected_version: 'original-draft-version',
                          time_entry_ids: ['entry-1'],
                      }
                    : {
                          company_id: 'synthetic-company',
                          invoice_number: 'SYN-ORIGINAL',
                          currency: 'USD',
                          time_entry_ids: ['entry-1'],
                      },
            );
            expect(
                within(dialog).getByRole('button', { name: 'Cancel' }),
            ).toBeDisabled();

            if (!existing) {
                expect(
                    within(dialog).getByLabelText('Invoice number'),
                ).toBeDisabled();
            }

            rerender(<TimeSheet {...changed} invoice_draft={null} />);
            expect(dialog).toBeInTheDocument();
            vi.mocked(apiRequest).mockResolvedValueOnce({
                ok: false,
                status: 422,
                message: 'Synthetic later refusal',
            });
            await user.click(
                within(dialog).getByRole('button', {
                    name: 'Check original request',
                }),
            );
            expect(vi.mocked(apiRequest).mock.calls[1]).toEqual(original);
            expect(
                within(dialog).getByRole('button', { name: 'Cancel' }),
            ).toBeDisabled();
            inertia.reload.mockImplementation(
                (options: { onFinish?: () => void }) => options.onFinish?.(),
            );
            vi.mocked(apiRequest).mockResolvedValueOnce({
                ok: true,
                status: 201,
                data: {},
            });
            await user.click(
                within(dialog).getByRole('button', {
                    name: 'Check original request',
                }),
            );
            await within(dialog).findByText(
                /The change was saved, but the page could not refresh/,
            );
            expect(vi.mocked(apiRequest).mock.calls[2]).toEqual(original);
            expect(dialog).toBeInTheDocument();
            inertia.reload.mockImplementation(
                (options: {
                    onSuccess?: () => void;
                    onFinish?: () => void;
                }) => {
                    options.onSuccess?.();
                    options.onFinish?.();
                },
            );
            await user.click(
                within(dialog).getByRole('button', {
                    name: 'Refresh saved result',
                }),
            );
            await waitFor(() =>
                expect(screen.queryByRole('dialog')).toBeNull(),
            );
            expect(apiRequest).toHaveBeenCalledTimes(3);
        },
    );
});
