import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import PortalRequestShow from '@/pages/portal/requests/show';
import { horizontalOverflowRisks } from '@/test/horizontal-overflow';
import {
    action,
    comment,
    detail,
    event,
    UNBROKEN_TITLE,
} from '@/test/request-fixtures';
import { inertia } from '@/test/request-inertia';
import type { PortalRequestShowProps } from '@/types/requests';

vi.mock('@inertiajs/react', async () =>
    (await import('@/test/request-inertia')).inertiaModule(),
);

const COMMENTS =
    '/api/v1/workspaces/ws-1/requests/0193f0a0-0000-7000-8000-000000000147/comments?side=client';

function props(
    overrides: Partial<PortalRequestShowProps> = {},
): PortalRequestShowProps {
    return {
        request: detail(),
        timeline: [
            event(),
            comment(),
            comment({
                id: 'comment-2',
                author_name: 'Dana Synthetic',
                author_side: 'client',
                body: 'Yes, keep passwords as a fallback.\nSign-in only for now.',
                created_at: '2026-12-05T10:00:00Z',
            }),
        ],
        comment_url: COMMENTS,
        actions: [action()],
        files: null,
        interrupted_uploads: null,
        agent: null,
        workspace_name: 'Synthetic Studio',
        proposal: null,
        ...overrides,
    };
}

beforeEach(() => inertia.reset());

describe('portal request detail', () => {
    it('shows the request, its progress and its conversation', () => {
        render(<PortalRequestShow {...props()} />);

        expect(
            screen.getByRole('heading', {
                level: 1,
                name: 'SSO for the synthetic partner portal',
            }),
        ).toBeInTheDocument();
        expect(
            screen.getByText(
                /REQ-0147 · New feature · requested by Dana Synthetic/,
            ),
        ).toBeInTheDocument();
        expect(screen.getByText('Reviewing')).toBeInTheDocument();
        expect(
            screen.getByText('Waiting on Synthetic Studio'),
        ).toBeInTheDocument();

        const progress = screen.getByRole('list', { name: 'Progress' });
        expect(
            within(progress).getByText('Reviewed').closest('li'),
        ).toHaveAttribute('aria-current', 'step');

        const conversation = screen.getByRole('region', {
            name: 'Conversation',
        });
        expect(
            within(conversation).getByText(/Partners keep a separate password/),
        ).toBeInTheDocument();
        expect(
            within(conversation).getByText(
                /Sam Operator moved this to Reviewing/,
            ),
        ).toBeInTheDocument();
        expect(
            within(conversation).getByText(/Sign-in only for now/),
        ).toBeInTheDocument();
        expect(
            within(conversation).getAllByText(/Synthetic Studio/).length,
        ).toBeGreaterThan(0);
        expect(screen.queryByText('Internal note')).not.toBeInTheDocument();

        expect(screen.getByText('$1,000 – $5,000')).toBeInTheDocument();
        expect(
            screen.getByRole('link', { name: 'Synthetic partner portal' }),
        ).toHaveAttribute('href', '/portal/company-1/projects/project-1');
    });

    it('posts a reply with its body alone', async () => {
        const user = userEvent.setup();
        render(<PortalRequestShow {...props()} />);

        expect(
            screen.queryByRole('switch', { name: /Internal note/ }),
        ).not.toBeInTheDocument();
        await user.type(
            screen.getByPlaceholderText('Reply to Synthetic Studio…'),
            'The staging URL is staging.example.test.',
        );
        await user.click(screen.getByRole('button', { name: 'Send' }));

        await waitFor(() => expect(inertia.reloads).toBe(1));
        expect(inertia.visits).toEqual([
            expect.objectContaining({
                method: 'post',
                url: COMMENTS,
                data: { body: 'The staging URL is staging.example.test.' },
                key: expect.any(String),
            }),
        ]);
        // The reply box empties once the page shows the posted reply.
        expect(
            screen.getByPlaceholderText('Reply to Synthetic Studio…'),
        ).toHaveValue('');
    });

    it('keeps the reply and says why when the API refuses it', async () => {
        const user = userEvent.setup();
        inertia.respond(422, {
            message: 'The body field is required.',
            errors: { body: ['The body field is required.'] },
        });
        render(<PortalRequestShow {...props()} />);

        await user.type(
            screen.getByPlaceholderText('Reply to Synthetic Studio…'),
            'Draft.',
        );
        await user.click(screen.getByRole('button', { name: 'Send' }));

        expect(
            await screen.findByText('The body field is required.'),
        ).toBeInTheDocument();
        expect(inertia.reloads).toBe(0);
        expect(
            screen.getByPlaceholderText('Reply to Synthetic Studio…'),
        ).toHaveValue('Draft.');
    });

    it('has no composer when the server sends no comment URL', () => {
        render(<PortalRequestShow {...props({ comment_url: null })} />);

        expect(
            screen.queryByRole('form', { name: 'Reply' }),
        ).not.toBeInTheDocument();
    });

    it('asks before withdrawing, then posts the transition with the version', async () => {
        const user = userEvent.setup();
        render(<PortalRequestShow {...props()} />);

        await user.click(
            screen.getByRole('button', { name: 'Withdraw request' }),
        );
        const dialog = await screen.findByRole('dialog');
        expect(
            within(dialog).getByText(
                'Stop the request; Synthetic Studio is told.',
            ),
        ).toBeInTheDocument();
        expect(within(dialog).queryByRole('textbox')).not.toBeInTheDocument();
        await user.click(
            within(dialog).getByRole('button', { name: 'Withdraw request' }),
        );

        await waitFor(() => expect(inertia.reloads).toBe(1));
        expect(inertia.visits).toEqual([
            expect.objectContaining({
                method: 'post',
                url: action().url,
                data: {
                    transition: 'withdraw',
                    expected_version: detail().version,
                },
            }),
        ]);
    });

    it('opens a message dialog for an action that needs one', async () => {
        const user = userEvent.setup();
        render(
            <PortalRequestShow
                {...props({
                    actions: [
                        action({
                            needs_message: true,
                            message_label: 'Why are you withdrawing it?',
                        }),
                    ],
                })}
            />,
        );

        await user.click(
            screen.getByRole('button', { name: 'Withdraw request' }),
        );
        const dialog = await screen.findByRole('dialog');
        await user.type(
            within(dialog).getByLabelText('Why are you withdrawing it?'),
            'Budget moved to next year.',
        );
        await user.click(
            within(dialog).getByRole('button', { name: 'Withdraw request' }),
        );

        await waitFor(() => expect(inertia.visits).toHaveLength(1));
        expect(inertia.visits[0].data).toEqual({
            transition: 'withdraw',
            expected_version: detail().version,
            message: 'Budget moved to next year.',
        });
    });

    it('shows the reason a declined request was declined', () => {
        render(
            <PortalRequestShow
                {...props({
                    request: detail({
                        status: 'declined',
                        status_label: 'Declined',
                        waiting_on: null,
                        waiting_on_label: null,
                        decline_reason:
                            'This is outside what we support; try the vendor.',
                    }),
                    actions: [],
                })}
            />,
        );

        expect(
            screen.getByRole('note', { name: 'Reason for declining' }),
        ).toHaveTextContent('This is outside what we support; try the vendor.');
        expect(
            screen.queryByRole('button', { name: 'Withdraw request' }),
        ).not.toBeInTheDocument();
    });

    it("offers the request to the client's own agent, connected through the portal", () => {
        render(
            <PortalRequestShow
                {...props({
                    agent: {
                        reference: 'REQ-0147',
                        suggestion: 'Get request REQ-0147 from SVC',
                        setup_url: '/portal/company-1/mcp',
                    },
                })}
            />,
        );

        expect(
            screen.getByText(
                'Ask your agent: “Get request REQ-0147 from SVC.”',
            ),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('link', { name: 'Connect an agent to SVC' }),
        ).toHaveAttribute('href', '/portal/company-1/mcp');
        expect(
            screen.queryByRole('button', { name: 'Assign' }),
        ).not.toBeInTheDocument();
    });

    it('shows a sent proposal with the page the client accepts it on', () => {
        render(
            <PortalRequestShow
                {...props({
                    proposal: {
                        id: 'proposal-1',
                        title: UNBROKEN_TITLE,
                        status: 'sent',
                        totals_by_cadence: [
                            {
                                cadence: 'one_time',
                                label: 'one-time',
                                amount: 1200000,
                            },
                        ],
                        currency: 'USD',
                        hourly_rate_amount: 15000,
                        valid_until: null,
                        sent_at: '2026-12-12T10:00:00Z',
                        accepted_at: null,
                        declined_at: null,
                        decline_reason: null,
                        url: '/portal/company-1/proposals/proposal-1',
                        send: null,
                        withdraw: null,
                    },
                })}
            />,
        );

        expect(
            screen.getByRole('link', { name: 'Review and accept' }),
        ).toHaveAttribute('href', '/portal/company-1/proposals/proposal-1');
        expect(horizontalOverflowRisks(document.body as HTMLElement)).toEqual(
            [],
        );
    });

    it('keeps an unbroken title, body and comment inside the window', () => {
        const { container } = render(
            <PortalRequestShow
                {...props({
                    request: detail({
                        title: UNBROKEN_TITLE,
                        body: `See https://tracker.example.test/${'segment'.repeat(30)}`,
                        requested_by_name: `Dana${'Unbroken'.repeat(10)}`,
                        project: {
                            name: `Project${'Unbroken'.repeat(10)}`,
                            url: null,
                        },
                    }),
                    timeline: [
                        comment({ body: 'x'.repeat(300) }),
                        event({ summary: `Moved ${'y'.repeat(200)}` }),
                    ],
                    workspace_name: `Studio${'Unbroken'.repeat(10)}`,
                    agent: {
                        reference: `REQ-${'9'.repeat(40)}`,
                        suggestion: `Get request REQ-${'9'.repeat(40)} from SVC`,
                        setup_url: '/portal/company-1/mcp',
                    },
                })}
            />,
        );

        expect(horizontalOverflowRisks(container)).toEqual([]);
    });
});
