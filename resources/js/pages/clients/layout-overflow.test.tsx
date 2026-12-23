import { fireEvent, render, screen } from '@testing-library/react';
import type { ReactNode } from 'react';
import { describe, expect, it, vi } from 'vitest';
import ClientAgreementDetail from '@/pages/clients/agreement';
import ExpenseSchedules from '@/pages/clients/expense-schedules';
import ClientHome from '@/pages/clients/home';
import ClientInvoiceDetail from '@/pages/clients/invoice';
import ClientInvoices from '@/pages/clients/invoices';
import ClientProjectDetail from '@/pages/clients/project';
import ClientProposalDetail from '@/pages/clients/proposal';
import ClientSettings from '@/pages/clients/settings';
import ClientTasks from '@/pages/clients/tasks';
import Dashboard from '@/pages/workspaces/dashboard';
import { horizontalOverflowRisks } from '@/test/horizontal-overflow';
import { documentFixture } from '@/test/invoice-document-fixtures';
import { mixedTotals } from '@/test/proposal-fixtures';
import { dashboardRevenue } from '@/test/revenue-fixtures';
import { sharedPageProps } from '@/test/shared-page-props';
import { clientOption, workspaceNavigation } from '@/test/workspace-navigation';

/**
 * The client tabs, rendered against data that does not fit.
 *
 * Client Home shipped scrolling sideways for a client whose time entries were
 * real ones - a week of SOC 2 notes with issue numbers after them - while every
 * fixture in the suite was three words long. The screens all sit on one shell
 * and were all built from the same handful of layout utilities, so the fault
 * was never one page's: it was a container shape repeated across the module,
 * and the only fixture that would have caught it is one deliberately too big
 * for the box.
 *
 * So the data here is hostile on purpose - a client name with no space to break
 * at, an identifier nobody would type, a description that runs for a paragraph,
 * a URL in a task title - and each page is asked the same question. What is
 * being checked and why it cannot simply be measured is in
 * `@/test/horizontal-overflow`.
 */

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: ({
        href,
        children,
        ...rest
    }: {
        href: string;
        children: ReactNode;
    }) => (
        <a href={href} {...rest}>
            {children}
        </a>
    ),
    router: { visit: vi.fn(), post: vi.fn() },
    // Settings is the one page here that is a form. The stub holds the real
    // initial data so the hostile fixtures below actually reach the inputs - a
    // form whose `data` was empty would render short strings and prove nothing.
    useForm: (initial: Record<string, unknown>) => ({
        data: initial,
        setData: vi.fn(),
        errors: {},
        processing: false,
        patch: vi.fn(),
        post: vi.fn(),
        put: vi.fn(),
        reset: vi.fn(),
        transform: vi.fn(),
    }),
    usePage: () => ({
        props: sharedPageProps({
            workspaceNavigation: workspaceNavigation({
                clients: [clientOption('company-1', LONG_NAME)],
            }),
        }),
    }),
}));

/** A registered company name with nowhere to break: 63 characters, one word. */
const LONG_NAME =
    'WolfeschlegelsteinhausenbergerdorffVeterinaryDiagnosticsGlobalAG';

const LONG_DESCRIPTION =
    'SOC 2 / Vanta (Week 35, 08-24 to 08-30): policy approvals completed, control and automated-test progress, root lockout found and filed. Issues: #2541, #2747, #2213, #2214, #949, #2748';

/** A Square identifier as long as Square allows, with nowhere to break. */
const LONG_SQUARE_ID = `inv:0-${'SYNTHETICFIXTURE'.repeat(11)}`;

/** An identifier from an import, which is where the unreasonable ones come from. */
const LONG_INVOICE_NUMBER = 'VETV-202608-0000000000000000000001-RECONCILIATION';

const LONG_TASK_TITLE =
    'Investigate https://tracker.example.test/very/long/path/that/never/breaks/anywhere/2541';

/**
 * A monorepo path with nowhere to break, which is the ordinary shape for this
 * field: a repository reference is one unbroken run by construction.
 */
const LONG_REPOSITORY =
    'git.internal.example.test/platform-engineering-group/veterinary-diagnostics-reconciliation-service';

const company = { id: 'company-1', name: LONG_NAME };

describe('client screens under data that does not fit', () => {
    it('keeps a project with an unbroken name and its Log time link inside the window', () => {
        const project = `Project ${'LongProjectName'.repeat(8)}`;
        const { container } = render(
            <ClientProjectDetail
                workspace={{ id: 'workspace-1' }}
                company={company}
                project={{
                    id: 'project-1',
                    name: project,
                    description: LONG_DESCRIPTION,
                    status: 'active',
                    is_visible_to_client: true,
                }}
                tasks={[]}
                time={[
                    { status: 'approved', minutes: 90000, entries: 400 },
                    { status: 'draft', minutes: 30, entries: 1 },
                ]}
                agreements={[]}
                log_time_href="/workspaces/workspace-1/clients/company-1/time?log_project=project-1"
            />,
        );

        expect(screen.getByRole('link', { name: 'Log time' })).toHaveAttribute(
            'href',
            '/workspaces/workspace-1/clients/company-1/time?log_project=project-1',
        );
        expect(screen.getByRole('main')).toContainElement(
            screen.getByRole('heading', { level: 1, name: project }),
        );
        expect(horizontalOverflowRisks(container)).toEqual([]);
    });

    it('keeps the Dashboard queue and all existing navigation inside the window', () => {
        const { container } = render(
            <Dashboard
                workspace={{ id: 'synthetic-workspace', name: 'Synthetic' }}
                audience="workspace"
                revenue={dashboardRevenue()}
                queue={[
                    {
                        id: 'overdue-1',
                        kind: 'overdue_invoice',
                        title: `Invoice ${LONG_INVOICE_NUMBER}`,
                        client: LONG_NAME,
                        href: '/workspaces/workspace-1/clients/company-1/invoices/invoice-1',
                        action: 'Review',
                        amount: 123456789,
                        currency: 'USD',
                        date: '2026-08-01',
                        count: null,
                        minutes: null,
                    },
                    {
                        id: 'time-1',
                        kind: 'unapproved_time',
                        title: 'Time to approve',
                        client: LONG_NAME,
                        href: '/workspaces/workspace-1/clients/company-1/time',
                        action: 'Review',
                        amount: null,
                        currency: null,
                        date: null,
                        count: 400,
                        minutes: 90000,
                    },
                ]}
            />,
        );

        expect(screen.getByRole('main')).toContainElement(
            screen.getByRole('heading', { level: 1, name: 'Dashboard' }),
        );
        expect(screen.getByRole('banner')).not.toContainElement(
            screen.getByRole('main'),
        );
        expect(
            screen.getByRole('link', { name: 'Leave this workspace' }),
        ).toHaveAttribute('href', '/app');
        expect(
            screen.getByRole('navigation', { name: 'Client sections' }),
        ).toContainElement(screen.getByRole('link', { name: 'Overview' }));
        expect(screen.getByRole('link', { name: 'Time' })).toHaveAttribute(
            'href',
            '/workspaces/workspace-1/clients/company-1/time',
        );
        expect(screen.getAllByRole('banner')).toHaveLength(1);
        expect(horizontalOverflowRisks(container)).toEqual([]);
    });

    it('keeps the full agreement project and unstated terms inside their term rows', () => {
        const project = 'SyntheticUnbrokenProject'.repeat(10);
        const { container } = render(
            <ClientAgreementDetail
                company={company}
                home_href="/synthetic-client"
                audience="operator"
                actions={{ update: null }}
                files={[]}
                recurring_items={[]}
                deferred_backlog={null}
                agreement={{
                    id: 'synthetic-agreement',
                    version: 'a'.repeat(64),
                    title: 'Synthetic agreement',
                    status: 'active',
                    currency: 'USD',
                    billing_cadence: 'one_time',
                    effective_billing_cadence: 'one_time',
                    effective_first_cycle_proration: null,
                    is_recurring: false,
                    starts_on: '2026-10-01',
                    ends_on: null,
                    signed_at: null,
                    retainer_minutes_per_period: null,
                    retainer_minutes_per_month: null,
                    retainer_amount_per_period: null,
                    hourly_rate_amount: null,
                    rollover_months: null,
                    project,
                    rollover_policy: null,
                    catch_up_threshold_minutes: null,
                    first_cycle_proration: null,
                    bill_overage_interim: null,
                    activated_at: null,
                    terminated_at: null,
                    signer_name: null,
                    signer_title: null,
                    retainer_minutes: null,
                    retainer_amount: null,
                    period_retainer_minutes: null,
                    period_retainer_amount: null,
                    agreement_text: null,
                    is_visible_to_client: false,
                    notice_days: 0,
                    minimum_term_months: null,
                    cancellation_mode: 'none',
                }}
            />,
        );

        expect(screen.getByText(project)).toHaveTextContent(project);
        expect(
            screen.getByText('Defaults to one hour, capped at the retainer'),
        ).toBeVisible();
        expect(horizontalOverflowRisks(container)).toEqual([]);
    });

    it('keeps a proposal and its acceptance form inside the window', () => {
        const { container } = render(
            <ClientProposalDetail
                company={company}
                home_href="/synthetic-client"
                proposal={{
                    id: 'synthetic-proposal',
                    title: 'SyntheticProposal'.repeat(12),
                    summary: 'SyntheticSummary'.repeat(20),
                    terms: 'SyntheticTerms'.repeat(20),
                    status: 'sent',
                    currency: 'USD',
                    hourly_rate_amount: 900000000000,
                    valid_until: null,
                    sent_at: null,
                    accepted_at: null,
                    declined_at: '2026-12-13T10:00:00Z',
                    decline_reason: 'SyntheticReason'.repeat(20),
                    withdrawn_at: null,
                    totals_by_cadence: mixedTotals(),
                }}
                items={[
                    {
                        id: 'synthetic-item',
                        description: 'Synthetic item description '.repeat(16),
                        quantity: '2',
                        unit_amount: 5000,
                        cadence: 'one_time',
                    },
                ]}
                accept_href="/synthetic-accept"
                decline={{
                    href: '/synthetic-decline',
                    version: 'p'.repeat(64),
                }}
                withdraw={null}
            />,
        );

        expect(horizontalOverflowRisks(container)).toEqual([]);
    });

    it('keeps client home inside the window', () => {
        const { container } = render(
            <ClientHome
                company={company}
                latest_invoice={{
                    id: 'invoice-1',
                    invoice_number: LONG_INVOICE_NUMBER,
                    status: 'issued',
                    currency: 'USD',
                    issue_date: '2026-08-02',
                    due_date: '2026-09-01',
                    total_amount: 375000,
                    paid_amount: 0,
                    balance_amount: 375000,
                    href: '/workspaces/workspace-1/clients/company-1/invoices/invoice-1',
                }}
                recent_time={[
                    {
                        id: 'entry-1',
                        worked_on: '2026-08-30',
                        project: LONG_NAME,
                        description: LONG_DESCRIPTION,
                        minutes: 240,
                    },
                ]}
                open_tasks={[
                    {
                        id: 'task-1',
                        title: LONG_TASK_TITLE,
                        project: LONG_NAME,
                        status: 'in_progress',
                    },
                ]}
                engagement={{
                    agreement_title: LONG_DESCRIPTION,
                    agreement_status: 'active',
                    agreement_cadence: 'monthly',
                    agreement_href:
                        '/workspaces/workspace-1/clients/company-1/agreements/agreement-1',
                    proposal_title: LONG_DESCRIPTION,
                    proposal_status: 'sent',
                    proposal_href:
                        '/workspaces/workspace-1/clients/company-1/proposals/proposal-1',
                }}
                links={{
                    invoices:
                        '/workspaces/workspace-1/clients/company-1/invoices',
                    time: '/workspaces/workspace-1/clients/company-1/time',
                    tasks: '/workspaces/workspace-1/clients/company-1/tasks',
                }}
                settings_href="/workspaces/workspace-1/clients/company-1/settings"
            />,
        );

        expect(horizontalOverflowRisks(container)).toEqual([]);
    });

    it('keeps the invoice list inside the window', () => {
        const { container } = render(
            <ClientInvoices
                company={company}
                invoice_base_href="/workspaces/workspace-1/clients/company-1/invoices"
                invoices={[
                    {
                        id: 'invoice-1',
                        invoice_number: LONG_INVOICE_NUMBER,
                        status: 'issued',
                        currency: 'USD',
                        issue_date: '2026-08-02',
                        due_date: '2026-09-01',
                        total_amount: 375000,
                        paid_amount: 0,
                        balance_amount: 375000,
                    },
                ]}
            />,
        );

        expect(horizontalOverflowRisks(container)).toEqual([]);
    });

    it('keeps the task list inside the window', () => {
        const { container } = render(
            <ClientTasks
                company={company}
                audience="operator"
                filters={{ project_id: null }}
                projects={[
                    {
                        id: 'project-1',
                        name: LONG_NAME,
                        files_href: '/synthetic/authorized-project-files',
                    },
                    { id: 'project-2', name: 'Second project' },
                ]}
                tasks={[
                    {
                        id: 'task-1',
                        title: LONG_TASK_TITLE,
                        status: 'in_progress',
                        project: LONG_NAME,
                        is_visible_to_client: true,
                        completed_at: null,
                        comment_thread_url: '/synthetic/task-comments',
                        files_href: '/synthetic/authorized-task-files',
                    },
                ]}
                pagination={{
                    previous_href: '/synthetic/tasks?page=1',
                    next_href: '/synthetic/tasks?page=3',
                }}
            />,
        );

        expect(screen.getByRole('link', { name: 'Comments' })).toHaveAttribute(
            'href',
            '/synthetic/task-comments',
        );
        expect(
            screen.getByRole('link', { name: 'Task files' }),
        ).toHaveAttribute('href', '/synthetic/authorized-task-files');
        expect(
            screen.getByRole('link', { name: `${LONG_NAME} files` }),
        ).toHaveAttribute('href', '/synthetic/authorized-project-files');
        expect(horizontalOverflowRisks(container)).toEqual([]);
    });

    /**
     * The projects form, carrying a repository reference with nowhere to break.
     *
     * It rides in an `<input>`, which is `w-full min-w-0` and scrolls its own
     * value rather than growing to fit it - so the value cannot size the grid
     * track the way a bare text node would. This asserts the fixture actually
     * reached the field, because a form stub that dropped it would leave an
     * empty input and the overflow check below would pass on nothing.
     */
    it('keeps the client settings form inside the window', () => {
        const { container } = render(
            <ClientSettings
                workspace={{ id: 'workspace-1' }}
                company={{
                    id: 'company-1',
                    name: LONG_NAME,
                    billing_email: 'billing@example.test',
                    version: 'synthetic-company-version',
                    update_url: '/synthetic/company-update',
                    automatic_invoice_email_enabled: true,
                    automatic_invoice_email_delay_days: 365,
                    invoice_recipients: [
                        {
                            email: `${LONG_NAME}@example.test`,
                            label: LONG_NAME,
                        },
                    ],
                    is_active: true,
                    square_customer: {
                        square_customer_id: LONG_SQUARE_ID,
                        confirmed_at: '2026-10-08T12:00:00Z',
                        confirmed_by: LONG_NAME,
                    },
                }}
                projects={[
                    {
                        id: 'project-1',
                        name: LONG_NAME,
                        description: LONG_DESCRIPTION,
                        repository: LONG_REPOSITORY,
                        status: 'active',
                        is_visible_to_client: true,
                        version: 'b'.repeat(64),
                        update_url: '/synthetic/project-update',
                        members_update_url: '/synthetic/project-members',
                        members: [{ user: 'user-1', role: 'contributor' }],
                    },
                ]}
                project_create={{
                    url: '/synthetic/project-create',
                    company_id: 'company-1',
                    expected_version: 'c'.repeat(64),
                }}
                assignable={[{ id: 'user-1', name: LONG_NAME }]}
                portal={{
                    add_url:
                        '/api/v1/workspaces/workspace-1/clients/company-1/portal-access',
                    members: [
                        {
                            id: 'contact-1',
                            name: LONG_NAME,
                            email: `${LONG_NAME}@example.test`,
                            scope: 'projects',
                            projects: [
                                {
                                    id: 'project-1',
                                    name: LONG_NAME,
                                    href: '/api/v1/workspaces/workspace-1/projects/project-1',
                                },
                            ],
                            can_approve_time_and_expenses: true,
                            approval: {
                                allowed: true,
                                basis: 'granted',
                                label: `Can approve ${LONG_NAME}`,
                                default_label: `Billing contact ${LONG_NAME}`,
                            },
                            version: 'a'.repeat(64),
                            update_href:
                                '/api/v1/workspaces/workspace-1/clients/company-1/portal-access/contact-1',
                            revoke_href:
                                '/api/v1/workspaces/workspace-1/clients/company-1/portal-access/contact-1',
                        },
                    ],
                    invite_url:
                        '/api/v1/workspaces/workspace-1/clients/company-1/portal-invitations',
                    invitations: [
                        {
                            id: 'invitation-1',
                            email: `${LONG_NAME}@example.test`,
                            scope: 'projects',
                            projects: ['project-1'],
                            status: 'pending',
                            reason: null,
                            expires_at: '2026-10-19T12:00:00Z',
                            email_sent: false,
                            link: `https://identity.example.test/invitations/${LONG_NAME}`,
                            resend_url:
                                '/api/v1/workspaces/workspace-1/clients/company-1/portal-invitations/invitation-1/resend',
                            revoke_url:
                                '/api/v1/workspaces/workspace-1/clients/company-1/portal-invitations/invitation-1',
                        },
                    ],
                }}
            />,
        );

        expect(
            container.querySelector<HTMLInputElement>('#repository-project-1')
                ?.value,
        ).toBe(LONG_REPOSITORY);
        expect(horizontalOverflowRisks(container)).toEqual([]);
    });

    /**
     * One invoice, with its record-payment form open.
     *
     * The form gained a fourth field, which is one more track competing for the
     * same row, and the payments table gained a marker beside a date. Both are
     * asked here against a reference nobody would type and a method name that
     * runs on, because a column that is sized by its widest child is how a
     * table pushes the page sideways.
     */
    it('keeps the invoice detail and its payment form inside the window', () => {
        const { container } = render(
            <ClientInvoiceDetail
                company={company}
                invoices_href="/workspaces/workspace-1/clients/company-1/invoices"
                pdf_href="/workspaces/workspace-1/invoices/invoice-1/pdf"
                version={'0'.repeat(64)}
                actions={{
                    issue: null,
                    send: null,
                    payment:
                        '/workspaces/workspace-1/invoices/invoice-1/payments',
                    void: null,
                }}
                email={null}
                deliveries={[]}
                invoice={{
                    id: 'invoice-1',
                    invoice_number: LONG_INVOICE_NUMBER,
                    status: 'partially_paid',
                    currency: 'USD',
                    issue_date: '2026-08-02',
                    due_date: '2026-09-01',
                    total_amount: 375000,
                    paid_amount: 125000,
                    balance_amount: 250000,
                }}
                lines={[
                    {
                        id: 'line-1',
                        type: 'service',
                        description: LONG_DESCRIPTION,
                        quantity: '1.0000',
                        hours: 40,
                        line_date: '2026-08-30',
                        unit_amount: 375000,
                        total_amount: 375000,
                    },
                ]}
                document={documentFixture({ audience: 'operator' }, true)}
                payments={[
                    {
                        id: 'payment-1',
                        status: 'succeeded',
                        method: LONG_INVOICE_NUMBER,
                        reference: LONG_REPOSITORY,
                        received_on: '2026-07-01',
                        correct_date_href:
                            '/workspaces/workspace-1/invoices/invoice-1/payments/payment-1/received-on',
                        amount: 125000,
                        refunded_amount: 0,
                        currency: 'USD',
                    },
                ]}
                timezone="America/Los_Angeles"
            />,
        );

        fireEvent.click(
            container.querySelectorAll('button')[1] as HTMLButtonElement,
        );

        expect(horizontalOverflowRisks(container)).toEqual([]);
    });

    /**
     * The Square card, linked, with its re-point form open: identifiers as long
     * as Square allows, with nothing to break them at.
     */
    it('keeps the Square link card and its form inside the window', () => {
        const { container, getByRole } = render(
            <ClientInvoiceDetail
                company={company}
                invoices_href="/workspaces/workspace-1/clients/company-1/invoices"
                pdf_href="/workspaces/workspace-1/invoices/invoice-1/pdf"
                version={'0'.repeat(64)}
                actions={{ issue: null, send: null, payment: null, void: null }}
                email={null}
                deliveries={[]}
                invoice={{
                    id: 'invoice-1',
                    invoice_number: LONG_INVOICE_NUMBER,
                    status: 'issued',
                    currency: 'USD',
                    issue_date: '2026-08-02',
                    due_date: '2026-09-01',
                    total_amount: 375000,
                    paid_amount: 0,
                    balance_amount: 375000,
                }}
                lines={[]}
                document={documentFixture({ audience: 'operator' }, true)}
                payments={[]}
                timezone="America/Los_Angeles"
                square={{
                    invoice_id: 'invoice-1',
                    invoice_version: '0'.repeat(64),
                    link: {
                        id: 'link-1',
                        square_invoice_id: LONG_SQUARE_ID,
                        square_invoice_number: LONG_SQUARE_ID,
                        series_key: '000001',
                        currency: 'USD',
                        match_method: 'suggested',
                        score: 100,
                        reasons: [LONG_DESCRIPTION, LONG_NAME],
                        linked_at: '2026-10-08T12:00:00Z',
                        linked_by: LONG_NAME,
                    },
                    covers: [
                        {
                            square_invoice_id: `${LONG_SQUARE_ID}-covered`,
                            square_invoice_number: LONG_SQUARE_ID,
                            covered_at: '2026-10-09T12:00:00Z',
                            covered_by: LONG_NAME,
                        },
                    ],
                    agreement_series_key: '000001',
                    square_collects: true,
                    payment_mismatch: {
                        code: 'paid_outside_square',
                        dashboard_url: `https://squareupsandbox.com/dashboard/invoices/${LONG_SQUARE_ID}`,
                    },
                    collection_refusal: LONG_DESCRIPTION,
                    link_href:
                        '/api/v1/workspaces/workspace-1/invoices/invoice-1/square-link',
                    unlink_href:
                        '/api/v1/workspaces/workspace-1/invoices/invoice-1/square-link',
                }}
            />,
        );

        fireEvent.click(getByRole('button', { name: 'Re-point' }));

        expect(horizontalOverflowRisks(container)).toEqual([]);
    });

    /**
     * The bar is the one thing on every screen, and the client name on it is
     * the longest string it has to hold. It is checked through a page rather
     * than on its own because the bar has no width of its own to overflow: what
     * matters is that it stays a row on a page that still fits.
     */
    it('keeps the navbar inside the window when the client has a long name', () => {
        const { container } = render(
            <ClientInvoices
                company={company}
                invoice_base_href="/workspaces/workspace-1/clients/company-1/invoices"
                invoices={[]}
            />,
        );

        const navbar = container.querySelector('header');

        expect(navbar).not.toBeNull();
        expect(navbar?.textContent).toContain(LONG_NAME);
        expect(horizontalOverflowRisks(navbar as HTMLElement)).toEqual([]);
    });
});

describe('recurring expense layout', () => {
    it('contains hostile company, project and description fixtures in list, edit and create states', () => {
        const description = 'SyntheticRecurringExpenseDescription'.repeat(8);
        const project = 'SyntheticProjectWithoutBreaks'.repeat(8);
        const { container, getByRole, getByLabelText } = render(
            <ExpenseSchedules
                company={{
                    id: 'synthetic-company',
                    name: LONG_NAME.repeat(4),
                    version: 'synthetic-company-version',
                }}
                today="2028-03-31"
                currency="USD"
                urls={{ store: '/synthetic/schedules' }}
                pagination={{ next: null, previous: null }}
                projects={[{ value: 'synthetic-project', label: project }]}
                cadences={[{ value: 'monthly', label: 'Monthly' }]}
                schedules={[
                    {
                        id: 'synthetic-schedule',
                        description,
                        amount: 1200,
                        amount_exact: '1200',
                        version: 'synthetic-schedule-version',
                        currency: 'USD',
                        project_id: 'synthetic-project',
                        starts_on: '2028-01-31',
                        cadence: 'monthly',
                        active: true,
                        status_label: 'Active',
                        next_on: '2028-03-31',
                        pending: true,
                        update_url: '/synthetic/schedules/update',
                        generate_url: '/synthetic/schedules/generate',
                    },
                ]}
            />,
        );
        expect(getByRole('heading', { name: description })).toBeVisible();
        expect(getByRole('main').querySelectorAll('a')).toHaveLength(0);
        expect(horizontalOverflowRisks(container)).toEqual([]);

        fireEvent.click(getByRole('button', { name: 'Edit schedule' }));
        expect(getByLabelText('Description')).toHaveValue(description);
        // The trigger prints the project's name, not its stored value.
        expect(getByRole('combobox', { name: 'Project' })).toHaveTextContent(
            project,
        );
        expect(horizontalOverflowRisks(container)).toEqual([]);

        fireEvent.click(getByRole('button', { name: 'Cancel' }));
        fireEvent.click(getByRole('button', { name: 'New schedule' }));
        expect(getByRole('combobox', { name: 'Project' })).toHaveTextContent(
            'Company expense',
        );
        expect(getByLabelText('First occurrence')).toBeVisible();
        expect(horizontalOverflowRisks(container)).toEqual([]);
    });
});
