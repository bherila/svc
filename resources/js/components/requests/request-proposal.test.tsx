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
        total_amount: 1255000,
        currency: 'USD',
        valid_until: '2027-01-31',
        sent_at: '2026-12-12T10:00:00Z',
        accepted_at: null,
        declined_at: null,
        decline_reason: null,
        billing: [
            { label: 'Monthly', amount: 55000 },
            { label: 'Fixed fee', amount: 1200000 },
        ],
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
            },
            {
                project: 'project-public-id-2',
                agreement: 'Launch build',
                terms: 'Fixed fee — out of scope',
                hourly_rate: null,
                not_covered:
                    'A fixed fee pays for the work it was sold for. Send a proposal for this extra work.',
            },
        ],
        proposal_url: PROPOSAL_URL,
        currency: 'USD',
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
        await user.type(screen.getByLabelText('Price (USD)'), '1250.50');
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
            await screen.findByText('Enter what this work costs.'),
        ).toBeInTheDocument();
        expect(inertia.visits).toHaveLength(0);

        await user.type(screen.getByLabelText('Price (USD)'), '900');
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
        expect(screen.getByText('$550.00')).toBeInTheDocument();
        expect(screen.getByText('$12,000.00')).toBeInTheDocument();
        expect(screen.getByText('$12,550.00')).toBeInTheDocument();
        expect(
            screen.getByRole('link', { name: 'Review and accept' }),
        ).toHaveAttribute('href', '/portal/company-1/proposals/proposal-1');
        expect(
            screen.queryByRole('button', { name: 'Send proposal' }),
        ).toBeNull();
    });

    it('gives the team its proposal page and the send for a draft', async () => {
        const user = userEvent.setup();
        render(
            <RequestProposalCard
                proposal={proposal({
                    status: 'draft',
                    billing: [{ label: 'Fixed fee', amount: 1200000 }],
                    total_amount: 1200000,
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
        // One cadence is its own total.
        expect(screen.queryByText('Total')).toBeNull();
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
