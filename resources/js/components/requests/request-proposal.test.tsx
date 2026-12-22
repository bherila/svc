import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import {
    ApproveRequestDialog,
    destinationTerms,
    newEngagementNote,
    proposalUnavailable,
} from '@/components/requests/approve-request-dialog';
import { RequestProposalCard } from '@/components/requests/request-proposal-card';
import { horizontalOverflowRisks } from '@/test/horizontal-overflow';
import { itemOptions, mixedTotals } from '@/test/proposal-fixtures';
import {
    action,
    detail,
    formOptions,
    UNBROKEN_TITLE,
} from '@/test/request-fixtures';
import { inertia } from '@/test/request-inertia';
import { chooseOption } from '@/test/select';
import type {
    RequestProposalCard as Proposal,
    RequestWhereWorkGoes,
} from '@/types/requests';

vi.mock('@inertiajs/react', async () =>
    (await import('@/test/request-inertia')).inertiaModule(),
);

const API = '/api/v1/workspaces/workspace-1/requests/request-147';
const PROPOSAL_URL = `${API}/proposal?side=workspace`;

function proposal(overrides: Partial<Proposal> = {}): Proposal {
    return {
        id: 'proposal-1',
        title: 'SSO for the synthetic partner portal',
        status: 'sent',
        totals_by_cadence: mixedTotals(),
        currency: 'USD',
        hourly_rate_amount: null,
        valid_until: '2027-01-31',
        sent_at: '2026-12-12T10:00:00Z',
        accepted_at: null,
        declined_at: null,
        decline_reason: null,
        url: '/portal/company-1/proposals/proposal-1',
        send: null,
        withdraw: null,
        ...overrides,
    };
}

function where(
    overrides: Partial<RequestWhereWorkGoes> = {},
): RequestWhereWorkGoes {
    return {
        destinations: [
            {
                project: 'project-public-id-1',
                agreement: 'Support retainer',
                terms: '6.5 of 10 h left this month',
                hourly_rate: null,
                not_covered: null,
                proposal_rate: null,
            },
            {
                project: 'project-public-id-2',
                agreement: 'Launch build',
                terms: 'Fixed fee — out of scope',
                hourly_rate: null,
                not_covered:
                    'A fixed fee pays for the work it was sold for. Send a proposal for this extra work.',
                proposal_rate: null,
            },
        ],
        proposal_url: PROPOSAL_URL,
        currency: 'USD',
        proposal_rate: null,
        proposal_items: itemOptions(),
        ...overrides,
    };
}

function dialog(
    whereWorkGoes: RequestWhereWorkGoes | null,
    request = detail(),
) {
    return render(
        <ApproveRequestDialog
            open
            onOpenChange={() => undefined}
            action={action({
                key: 'approve',
                label: 'Approve',
                description: 'Approve the work and choose where it goes.',
                url: `${API}/transition?side=workspace`,
            })}
            request={request}
            updateUrl={`${API}?side=workspace`}
            assignee={null}
            projectValue="project-public-id-1"
            projects={formOptions().projects}
            whereWorkGoes={whereWorkGoes}
        />,
    );
}

async function openDraft(
    user: ReturnType<typeof userEvent.setup>,
    whereWorkGoes = where(),
    request: Parameters<typeof detail>[0] = {},
) {
    const view = dialog(whereWorkGoes, detail(request));
    await user.click(
        screen.getByRole('radio', { name: 'New engagement — send a proposal' }),
    );

    return view;
}

beforeEach(() => inertia.reset());

describe('where the work goes', () => {
    it('reads each agreement in words, an hourly rate as money', () => {
        expect(
            destinationTerms({
                project: 'p',
                agreement: 'Hourly terms',
                terms: null,
                hourly_rate: { amount: 15000, currency: 'USD' },
                not_covered: null,
                proposal_rate: null,
            }),
        ).toBe('Hourly at $150.00');
        expect(destinationTerms(where().destinations[0])).toBe(
            '6.5 of 10 h left this month',
        );
        expect(
            destinationTerms({
                project: 'p',
                agreement: null,
                terms: null,
                hourly_rate: null,
                not_covered: null,
                proposal_rate: null,
            }),
        ).toBe('');
        expect(proposalUnavailable(where())).toBeNull();
        expect(proposalUnavailable(null)).toBe(
            'Only a workspace owner or admin can send a proposal.',
        );
        expect(proposalUnavailable(where({ proposal_url: null }))).toBe(
            'This request already has a proposal out. Settle that one first.',
        );
    });

    it('says whether a new engagement gets a project of its own', async () => {
        const user = userEvent.setup();
        expect(newEngagementNote(null)).toContain(
            'creates a project for the work',
        );
        const stays = newEngagementNote('Synthetic portal');
        expect(stays).toContain('stays on Synthetic portal');
        expect(stays).not.toContain('creates a project');

        dialog(where(), detail({ project: null }));
        await user.click(
            screen.getByRole('radio', {
                name: 'New engagement — send a proposal',
            }),
        );
        expect(screen.getByText(newEngagementNote(null))).toBeInTheDocument();
    });

    it("shows the chosen project's agreement and offers a proposal when it would not pay", async () => {
        const user = userEvent.setup();
        dialog(where());

        expect(screen.getByTestId('destination-terms')).toHaveTextContent(
            'Support retainer · 6.5 of 10 h left this month',
        );
        expect(
            screen.queryByRole('button', {
                name: 'Send a proposal for the extra work',
            }),
        ).not.toBeInTheDocument();

        await chooseOption(user, 'Project', 'Synthetic storefront');
        expect(screen.getByTestId('destination-terms')).toHaveTextContent(
            'Launch build · Fixed fee — out of scope',
        );
        await user.click(
            screen.getByRole('button', {
                name: 'Send a proposal for the extra work',
            }),
        );

        expect(
            screen.getByRole('radio', {
                name: 'New engagement — send a proposal',
            }),
        ).toBeChecked();
        expect(
            screen.getByText(/For extra work on Synthetic storefront/),
        ).toBeInTheDocument();
        await user.type(screen.getByLabelText('Price each (USD)'), '1250.50');
        await chooseOption(user, 'Billing', 'Monthly');
        await user.click(
            screen.getByRole('button', { name: 'Draft proposal' }),
        );

        await waitFor(() => expect(inertia.reloads).toBe(1));
        expect(inertia.visits).toEqual([
            expect.objectContaining({
                method: 'post',
                url: PROPOSAL_URL,
                data: {
                    expected_version: detail().version,
                    currency: 'USD',
                    hourly_rate_amount: null,
                    project: 'project-public-id-2',
                    items: [
                        {
                            description: detail().title,
                            quantity: 1,
                            unit_amount: 125050,
                            cadence: 'monthly',
                        },
                    ],
                },
            }),
        ]);
    });

    it('drafts a new engagement with no project and keeps its key across an uncertain answer', async () => {
        const user = userEvent.setup();
        dialog(where());

        await user.click(
            screen.getByRole('radio', {
                name: 'New engagement — send a proposal',
            }),
        );
        await user.click(
            screen.getByRole('button', { name: 'Draft proposal' }),
        );
        expect(
            await screen.findByText('Enter what this item costs.'),
        ).toBeInTheDocument();
        expect(inertia.visits).toHaveLength(0);

        await user.type(screen.getByLabelText('Price each (USD)'), '900');
        inertia.respond(503, { message: 'Try again shortly.' });
        await user.click(
            screen.getByRole('button', { name: 'Draft proposal' }),
        );
        expect(
            await screen.findByText('Try again shortly.'),
        ).toBeInTheDocument();
        await user.click(
            screen.getByRole('button', { name: 'Draft proposal' }),
        );

        await waitFor(() => expect(inertia.reloads).toBe(1));
        expect(inertia.visits).toHaveLength(2);
        expect(inertia.visits[0].data).not.toHaveProperty('project');
        expect(inertia.visits[0].data).toMatchObject({
            items: [{ unit_amount: 90000, cadence: 'one_time' }],
        });
        expect(inertia.visits[1].key).toBe(inertia.visits[0].key);
        expect(inertia.visits[1].data).toEqual(inertia.visits[0].data);
    });

    it('drafts several items, each with its own cadence, and totals each as they are typed', async () => {
        const user = userEvent.setup();
        await openDraft(user);

        const item = (number: number) =>
            within(screen.getByRole('group', { name: `Item ${number}` }));
        const total = screen.getByRole('status', { name: 'Proposal total' });
        expect(total).toHaveTextContent(
            'Enter a price to see what this comes to.',
        );
        expect(item(1).getByLabelText('Description')).toHaveValue(
            detail().title,
        );
        await user.type(item(1).getByLabelText('Price each (USD)'), '1200');
        expect(total).toHaveTextContent(
            'This proposal comes to$1,200.00 one-time',
        );

        // Keyboard only: the new row's description has focus, and the rest follows by Tab.
        screen.getByRole('button', { name: 'Add item' }).focus();
        await user.keyboard('{Enter}');
        expect(item(2).getByLabelText('Description')).toHaveFocus();
        await user.keyboard('Synthetic support');
        await user.tab();
        expect(item(2).getByLabelText('Quantity')).toHaveFocus();
        await user.keyboard('{Control>}a{/Control}2.5');
        await user.tab();
        await user.keyboard('200');
        await user.click(item(2).getByRole('combobox', { name: 'Billing' }));
        await user.click(
            await screen.findByRole('option', { name: 'Monthly' }),
        );
        expect(item(2).getByRole('combobox')).toHaveTextContent('Monthly');

        expect(
            within(total)
                .getAllByRole('listitem')
                .map((row) => row.textContent),
        ).toEqual(['$1,200.00 one-time', '$500.00 per month']);
        expect(total).not.toHaveTextContent('1,700');

        await user.click(
            screen.getByRole('button', { name: 'Draft proposal' }),
        );
        await waitFor(() => expect(inertia.reloads).toBe(1));
        expect(inertia.visits).toHaveLength(1);
        expect(inertia.visits[0].data).toMatchObject({
            items: [
                {
                    description: detail().title,
                    quantity: 1,
                    unit_amount: 120000,
                    cadence: 'one_time',
                },
                {
                    description: 'Synthetic support',
                    quantity: 2.5,
                    unit_amount: 20000,
                    cadence: 'monthly',
                },
            ],
        });
    });

    it('removes any row but the last, and keeps focus in the form', async () => {
        const user = userEvent.setup();
        await openDraft(user);
        expect(
            screen.queryByRole('button', { name: /^Remove item/ }),
        ).toBeNull();

        for (const description of ['Second', 'Third']) {
            await user.click(screen.getByRole('button', { name: 'Add item' }));
            await user.keyboard(description);
        }

        const descriptions = () =>
            screen
                .getAllByLabelText('Description')
                .map((input) => (input as HTMLInputElement).value);
        await user.click(screen.getByRole('button', { name: 'Remove item 2' }));
        expect(descriptions()).toEqual([detail().title, 'Third']);
        expect(screen.getAllByLabelText('Description')[1]).toHaveFocus();
        await user.click(screen.getByRole('button', { name: 'Remove item 2' }));
        expect(descriptions()).toEqual([detail().title]);
        expect(screen.getByLabelText('Description')).toHaveFocus();
        expect(
            screen.queryByRole('button', { name: /^Remove item/ }),
        ).toBeNull();
    });

    it("stops adding at the server's maximum and says so", async () => {
        const user = userEvent.setup();
        await openDraft(
            user,
            where({ proposal_items: itemOptions({ max: 2 }) }),
        );

        await user.click(screen.getByRole('button', { name: 'Add item' }));
        expect(screen.getByRole('button', { name: 'Add item' })).toBeDisabled();
        expect(
            screen.getByText('A proposal takes up to 2 items.'),
        ).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: 'Remove item 1' }));
        expect(screen.getByRole('button', { name: 'Add item' })).toBeEnabled();
    });

    it("ties each row's error to its field, wherever the row moves", async () => {
        const user = userEvent.setup();
        await openDraft(user);
        await user.type(screen.getByLabelText('Price each (USD)'), '10');
        await user.click(screen.getByRole('button', { name: 'Add item' }));

        const draft = screen.getByRole('button', { name: 'Draft proposal' });
        await user.click(draft);
        expect(inertia.visits).toHaveLength(0);
        const second = within(screen.getByRole('group', { name: 'Item 2' }));
        expect(second.getByLabelText('Description')).toHaveFocus();
        expect(
            second.getByLabelText('Description'),
        ).toHaveAccessibleDescription('Say what this item is.');
        expect(
            second.getByLabelText('Price each (USD)'),
        ).toHaveAccessibleDescription('Enter what this item costs.');
        expect(
            within(screen.getByRole('group', { name: 'Item 1' })).queryByRole(
                'alert',
            ),
        ).toBeNull();
        // The same mistake again moves focus to it again.
        await user.click(draft);
        expect(second.getByLabelText('Description')).toHaveFocus();

        await user.keyboard('Synthetic support');
        await user.type(second.getByLabelText('Price each (USD)'), '5');
        const quantity = second.getByLabelText('Quantity');
        await user.clear(quantity);
        await user.type(quantity, '20000');
        const refusal = 'The quantity field must not be greater than 10000.';
        inertia.respond(422, {
            message: refusal,
            errors: { 'items.1.quantity': [refusal] },
        });
        await user.click(draft);
        await waitFor(() => expect(quantity).toHaveFocus());
        expect(quantity).toBeInvalid();
        expect(quantity).toHaveAccessibleDescription(refusal);
        // Said once, by its field.
        expect(screen.getAllByText(refusal)).toHaveLength(1);

        await user.click(screen.getByRole('button', { name: 'Remove item 1' }));
        expect(
            within(
                screen.getByRole('group', { name: 'Item 1' }),
            ).getByLabelText('Quantity'),
        ).toHaveAccessibleDescription(refusal);
    });

    it("starts from the retainer's hourly rate and sends the rate on screen", async () => {
        const user = userEvent.setup();
        const destinations = where().destinations.map((row, index) => ({
            ...row,
            proposal_rate: index === 0 ? null : 12500,
        }));
        const rate = () => screen.getByLabelText('Hourly rate (USD, optional)');
        dialog(where({ proposal_rate: 17500, destinations }));

        // Extra work on a project starts from that project's retainer, a new engagement from the client's.
        await user.click(screen.getByRole('combobox', { name: 'Project' }));
        await user.click(
            await screen.findByRole('option', {
                name: formOptions().projects[1].label,
            }),
        );
        await user.click(
            screen.getByRole('button', {
                name: 'Send a proposal for the extra work',
            }),
        );
        expect(rate()).toHaveValue('125.00');
        await user.click(
            screen.getByRole('radio', { name: 'Add to existing work' }),
        );
        await user.click(
            screen.getByRole('radio', {
                name: 'New engagement — send a proposal',
            }),
        );
        expect(rate()).toHaveValue('175.00');
        expect(
            screen.getByText(/This is the client's retainer rate/),
        ).toBeInTheDocument();

        // A mistyped rate is refused here, never read as none.
        await user.type(screen.getByLabelText('Price each (USD)'), '900');
        await user.clear(rate());
        expect(screen.queryByText(/retainer rate/)).toBeNull();
        await user.type(rate(), '15O');
        const draft = screen.getByRole('button', { name: 'Draft proposal' });
        await user.click(draft);
        expect(rate()).toHaveAccessibleDescription(
            'Enter an amount like 150 or 150.50, or clear it for no rate.',
        );
        expect(rate()).toHaveFocus();
        // The same mistake twice still moves focus to it.
        await user.click(draft);
        expect(rate()).toHaveFocus();
        expect(inertia.visits).toHaveLength(0);

        // The server's own refusal lands under the field too.
        await user.clear(rate());
        await user.type(rate(), '150.5');
        inertia.respond(422, {
            message: 'Synthetic rate refusal.',
            errors: { hourly_rate_amount: ['Synthetic rate refusal.'] },
        });
        await user.click(draft);
        expect(inertia.visits[0].data).toMatchObject({
            hourly_rate_amount: 15050,
        });
        await waitFor(() =>
            expect(rate()).toHaveAccessibleDescription(
                'Synthetic rate refusal.',
            ),
        );

        // Cleared, it says so: left out, the server would put the retainer's back.
        await user.clear(rate());
        await user.click(draft);
        await waitFor(() => expect(inertia.reloads).toBe(1));
        expect(inertia.visits[1].data).toMatchObject({
            hourly_rate_amount: null,
        });
    });

    it('still says what no field shows', async () => {
        const user = userEvent.setup();
        await openDraft(user);
        await user.type(screen.getByLabelText('Price each (USD)'), '10');
        inertia.respond(422, {
            message: 'Settle the proposal that is out first.',
            errors: {
                proposal: ['Settle the proposal that is out first.'],
                'items.0.quantity': ['Synthetic quantity refusal.'],
            },
        });
        await user.click(
            screen.getByRole('button', { name: 'Draft proposal' }),
        );
        expect(
            await screen.findAllByText(
                'Settle the proposal that is out first.',
            ),
        ).not.toHaveLength(0);
        expect(screen.getByLabelText('Quantity')).toHaveAccessibleDescription(
            'Synthetic quantity refusal.',
        );
    });

    it('keeps an oversized draft inside the window', async () => {
        const user = userEvent.setup();
        const { container } = await openDraft(user, where(), {
            title: UNBROKEN_TITLE,
        });
        await user.type(
            screen.getByLabelText('Price each (USD)'),
            '9000000000',
        );

        expect(horizontalOverflowRisks(container)).toEqual([]);
        expect(horizontalOverflowRisks(screen.getByRole('dialog'))).toEqual([]);
    });

    it('says why a proposal cannot be drafted, and offers no draft', async () => {
        const user = userEvent.setup();
        dialog(where({ proposal_url: null }));

        expect(
            screen.getByRole('radio', {
                name: 'New engagement — send a proposal',
            }),
        ).toBeDisabled();
        expect(
            screen.getByText(
                'This request already has a proposal out. Settle that one first.',
            ),
        ).toBeInTheDocument();
        // The agreement still reads, but nothing offers a second proposal.
        expect(screen.getByTestId('destination-terms')).toHaveTextContent(
            'Support retainer',
        );
        expect(
            within(screen.getByRole('dialog')).getByRole('button', {
                name: 'Approve',
            }),
        ).toBeEnabled();
        await chooseOption(user, 'Project', 'Synthetic storefront');
        expect(
            screen.getByText(/A fixed fee pays for the work/),
        ).toBeInTheDocument();
        expect(
            screen.queryByRole('button', {
                name: 'Send a proposal for the extra work',
            }),
        ).toBeNull();
    });

    it('keeps oversized agreement words inside the window', () => {
        const long = 'Retainer'.repeat(30);
        const { container } = dialog(
            where({
                destinations: [
                    {
                        project: 'project-public-id-1',
                        agreement: long,
                        terms: `${'9'.repeat(60)} of ${'9'.repeat(60)} h left this month`,
                        hourly_rate: null,
                        not_covered: 'No'.repeat(120),
                        proposal_rate: null,
                    },
                ],
            }),
        );

        expect(horizontalOverflowRisks(container)).toEqual([]);
    });
});

describe('request proposal card', () => {
    it('shows the client what it comes to and where to accept it', () => {
        render(<RequestProposalCard proposal={proposal()} side="client" />);

        expect(screen.getByText('Sent')).toBeInTheDocument();
        expect(
            screen.getAllByRole('listitem').map((row) => row.textContent),
        ).toEqual(['$12,000.00 one-time', '$550.00 per month']);
        // Never the two kinds of money as one figure.
        expect(document.body).not.toHaveTextContent('12,550');
        expect(
            screen.getByRole('link', { name: 'Review and accept' }),
        ).toHaveAttribute('href', '/portal/company-1/proposals/proposal-1');
        expect(
            screen.queryByRole('button', { name: 'Send proposal' }),
        ).toBeNull();
    });

    it('shows the hourly rate only when the proposal states one', () => {
        const { rerender } = render(
            <RequestProposalCard proposal={proposal()} side="client" />,
        );
        expect(screen.queryByText('Hourly rate')).toBeNull();

        for (const [rate, words] of [
            [15000, '$150.00 per hour'],
            [0, '$0.00 per hour'],
        ] as const) {
            rerender(
                <RequestProposalCard
                    proposal={proposal({ hourly_rate_amount: rate })}
                    side="client"
                />,
            );
            expect(screen.getByText('Hourly rate')).toBeInTheDocument();
            expect(screen.getByText(words)).toBeInTheDocument();
        }
    });

    it('gives the team its proposal page and the send for a draft', async () => {
        const user = userEvent.setup();
        render(
            <RequestProposalCard
                proposal={proposal({
                    status: 'draft',
                    totals_by_cadence: mixedTotals().slice(1),
                    url: '/workspaces/workspace-1/clients/company-1/proposals/proposal-1',
                    send: {
                        url: '/api/v1/workspaces/workspace-1/proposals/proposal-1/send',
                        version: 'c'.repeat(64),
                    },
                })}
                side="workspace"
            />,
        );

        expect(screen.getByText('Draft')).toBeInTheDocument();
        // One cadence is a phrase, not a list of one.
        expect(screen.getByText('Price').nextSibling).toHaveTextContent(
            /^\$550\.00 per month$/,
        );
        expect(screen.queryByRole('list')).toBeNull();
        expect(
            screen.getByRole('link', { name: 'Open proposal' }),
        ).toHaveAttribute(
            'href',
            '/workspaces/workspace-1/clients/company-1/proposals/proposal-1',
        );

        await user.click(screen.getByRole('button', { name: 'Send proposal' }));
        const confirm = await screen.findByRole('dialog');
        await user.click(
            within(confirm).getByRole('button', { name: 'Send proposal' }),
        );
        await waitFor(() => expect(inertia.visits).toHaveLength(1));
        expect(inertia.visits[0]).toMatchObject({
            method: 'post',
            url: '/api/v1/workspaces/workspace-1/proposals/proposal-1/send',
            data: { expected_version: 'c'.repeat(64), confirm: true },
        });
    });

    it('lets a manager withdraw one the client has not answered', async () => {
        const user = userEvent.setup();
        render(
            <RequestProposalCard
                proposal={proposal({
                    withdraw: {
                        href: '/api/v1/workspaces/workspace-1/proposals/proposal-1/withdraw',
                        version: 'c'.repeat(64),
                    },
                })}
                side="workspace"
            />,
        );

        await user.click(
            screen.getByRole('button', { name: 'Withdraw proposal' }),
        );
        const confirm = await screen.findByRole('dialog');
        expect(inertia.visits).toHaveLength(0);
        await user.click(
            within(confirm).getByRole('button', { name: 'Withdraw proposal' }),
        );
        await waitFor(() => expect(inertia.visits).toHaveLength(1));
        expect(inertia.visits[0]).toMatchObject({
            method: 'post',
            url: '/api/v1/workspaces/workspace-1/proposals/proposal-1/withdraw',
            data: { expected_version: 'c'.repeat(64), confirm: true },
        });
    });

    it('shows why the client declined, without a word too long to fit', () => {
        const { container } = render(
            <RequestProposalCard
                proposal={proposal({
                    status: 'declined',
                    declined_at: '2026-12-13T10:00:00Z',
                    decline_reason: 'SyntheticReason'.repeat(30),
                })}
                side="workspace"
            />,
        );

        expect(screen.getByText('Declined')).toBeInTheDocument();
        expect(screen.getByText('Declined because:')).toBeInTheDocument();
        expect(
            screen.queryByRole('button', { name: 'Withdraw proposal' }),
        ).toBeNull();
        expect(horizontalOverflowRisks(container)).toEqual([]);
    });

    it('draws nothing without a proposal, and no link without a URL', () => {
        const { container } = render(
            <RequestProposalCard proposal={null} side="client" />,
        );
        expect(container).toBeEmptyDOMElement();

        render(
            <RequestProposalCard
                proposal={proposal({ url: null, status: 'accepted' })}
                side="workspace"
            />,
        );
        expect(screen.getByText('Accepted')).toBeInTheDocument();
        expect(screen.queryByRole('link')).toBeNull();
    });

    it('keeps an unbroken title inside the window', () => {
        const { container } = render(
            <RequestProposalCard
                proposal={proposal({ title: UNBROKEN_TITLE })}
                side="client"
            />,
        );

        expect(horizontalOverflowRisks(container)).toEqual([]);
    });
});
