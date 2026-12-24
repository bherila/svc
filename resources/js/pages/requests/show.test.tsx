import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import RequestShow from '@/pages/requests/show';
import { horizontalOverflowRisks } from '@/test/horizontal-overflow';
import { itemOptions } from '@/test/proposal-fixtures';
import {
    action,
    comment,
    detail,
    event,
    formOptions,
    UNBROKEN_CLIENT,
    UNBROKEN_TITLE,
} from '@/test/request-fixtures';
import { inertia, SAVED_VERSION } from '@/test/request-inertia';
import { chooseOption } from '@/test/select';
import type { RequestShowProps } from '@/types/requests';

vi.mock('@inertiajs/react', async () =>
    (await import('@/test/request-inertia')).inertiaModule(),
);

const BASE = '/workspaces/workspace-1/clients/company-1/requests/request-147';
const API = '/api/v1/workspaces/workspace-1/requests/request-147';
const TRANSITIONS = `${API}/transition?side=workspace`;
const COMMENTS = `${API}/comments?side=workspace`;
const UPDATE = `${API}?side=workspace`;

const ACTIONS = [
    action({
        key: 'approve',
        label: 'Approve',
        description: 'Approve the work and choose where it goes.',
        url: TRANSITIONS,
        tone: 'primary',
    }),
    action({
        key: 'ask',
        label: 'Ask the client',
        description: 'Status becomes Needs info; the client is told.',
        url: TRANSITIONS,
        tone: 'default',
        needs_message: true,
        message_label: 'Your question for the client',
    }),
    action({
        key: 'decline',
        label: 'Decline',
        description: 'With a reason the client reads as written.',
        url: TRANSITIONS,
        tone: 'destructive',
        needs_message: true,
        message_label: 'Reason the client reads',
    }),
];

function props(overrides: Partial<RequestShowProps> = {}): RequestShowProps {
    return {
        request: detail({
            url: BASE,
            client: { name: 'Synthetic Robotics', url: null },
            assignee_name: 'Sam Operator',
            project: {
                name: 'Synthetic partner portal',
                url: '/workspaces/workspace-1/projects/project-1',
            },
        }),
        timeline: [
            event(),
            comment({
                id: 'comment-internal',
                body: 'Check capacity on the retainer before we answer.',
                internal: true,
            }),
            comment({
                id: 'comment-client',
                author_name: 'Dana Synthetic',
                author_side: 'client',
                body: 'Any update on this?',
            }),
        ],
        comment_url: COMMENTS,
        can_comment_internally: true,
        subcontractors: null,
        files: null,
        interrupted_uploads: null,
        agent: null,
        actions: ACTIONS,
        update_url: UPDATE,
        options: {
            ...formOptions(),
            assignees: [
                { value: 'member-1', label: 'Sam Operator', description: null },
                {
                    value: 'member-2',
                    label: 'Priya Synthetic',
                    description: null,
                },
            ],
        },
        assignee: 'member-1',
        project_value: 'project-public-id-1',
        proposal: null,
        where_work_goes: null,
        ...overrides,
    };
}

beforeEach(() => inertia.reset());

describe('operator request detail', () => {
    it('marks internal notes as internal and client comments as not', () => {
        render(<RequestShow {...props()} />);

        const internal = screen
            .getByText('Check capacity on the retainer before we answer.')
            .closest('article');
        expect(internal).toHaveAttribute('data-internal', 'true');
        expect(
            within(internal!).getByText('Internal note'),
        ).toBeInTheDocument();
        expect(
            within(internal!).getByText(/the client does not/),
        ).toBeInTheDocument();

        const fromClient = screen
            .getByText('Any update on this?')
            .closest('article');
        expect(fromClient).not.toHaveAttribute('data-internal');
        expect(
            within(fromClient!).queryByText('Internal note'),
        ).not.toBeInTheDocument();
        expect(
            within(fromClient!).getByText(/Synthetic Robotics/),
        ).toBeInTheDocument();
    });

    it('posts an internal note when the toggle is on', async () => {
        const user = userEvent.setup();
        render(<RequestShow {...props()} />);

        await user.click(screen.getByRole('switch', { name: /Internal note/ }));
        await user.type(
            screen.getByLabelText('Internal note'),
            'Priya can take this.',
        );
        await user.click(
            screen.getByRole('button', { name: 'Add internal note' }),
        );

        await waitFor(() => expect(inertia.reloads).toBe(1));
        expect(inertia.visits).toEqual([
            expect.objectContaining({
                method: 'post',
                url: COMMENTS,
                data: { body: 'Priya can take this.', internal: true },
            }),
        ]);
    });

    it('offers no internal toggle to a viewer who may not write internal notes', () => {
        render(<RequestShow {...props({ can_comment_internally: false })} />);

        expect(
            screen.queryByRole('switch', { name: /Internal note/ }),
        ).not.toBeInTheDocument();
    });

    it('lists the next steps the server allows as buttons', () => {
        render(<RequestShow {...props()} />);

        const next = screen.getByRole('group', { name: 'Next step' });
        expect(
            within(next)
                .getAllByRole('button')
                .map((button) => button.textContent),
        ).toEqual(['Approve', 'Ask the client', 'Decline']);
    });

    it('opens a message dialog for an action that needs one and posts the message', async () => {
        const user = userEvent.setup();
        render(<RequestShow {...props()} />);

        await user.click(
            screen.getByRole('button', { name: 'Ask the client' }),
        );
        const dialog = await screen.findByRole('dialog', {
            name: 'Ask the client',
        });
        await user.type(
            within(dialog).getByLabelText('Your question for the client'),
            'Which staging URL should the importer target?',
        );
        await user.click(
            within(dialog).getByRole('button', { name: 'Ask the client' }),
        );

        await waitFor(() => expect(inertia.reloads).toBe(1));
        expect(inertia.visits).toEqual([
            expect.objectContaining({
                method: 'post',
                url: TRANSITIONS,
                data: {
                    transition: 'ask',
                    expected_version: detail().version,
                    message: 'Which staging URL should the importer target?',
                },
            }),
        ]);
    });

    it('posts an action that needs no message and ends nothing straight away', async () => {
        const user = userEvent.setup();
        render(
            <RequestShow
                {...props({
                    actions: [
                        action({
                            key: 'start',
                            label: 'Start work',
                            description: 'Work begins.',
                            url: TRANSITIONS,
                            tone: 'default',
                        }),
                    ],
                })}
            />,
        );

        await user.click(screen.getByRole('button', { name: 'Start work' }));

        expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
        await waitFor(() => expect(inertia.reloads).toBe(1));
        expect(inertia.visits).toEqual([
            expect.objectContaining({
                method: 'post',
                url: TRANSITIONS,
                data: {
                    transition: 'start',
                    expected_version: detail().version,
                },
            }),
        ]);
    });

    it('approves from a dialog that asks where the work goes, showing the project by name', async () => {
        const user = userEvent.setup();
        render(<RequestShow {...props()} />);

        await user.click(screen.getByRole('button', { name: 'Approve' }));
        const dialog = await screen.findByRole('dialog', {
            name: 'Approve request',
        });
        expect(
            within(dialog).getByRole('group', {
                name: 'Where does this work go?',
            }),
        ).toBeInTheDocument();
        expect(
            within(dialog).getByText('Add to existing work'),
        ).toBeInTheDocument();
        const project = within(dialog).getByRole('combobox', {
            name: 'Project',
        });
        expect(project).toHaveTextContent('Synthetic partner portal');
        expect(project).not.toHaveTextContent('project-public-id-1');

        await user.click(
            within(dialog).getByRole('button', { name: 'Approve' }),
        );

        // The project is unchanged, so nothing is saved first.
        await waitFor(() => expect(inertia.reloads).toBe(1));
        expect(inertia.visits).toEqual([
            expect.objectContaining({
                method: 'post',
                url: TRANSITIONS,
                data: {
                    transition: 'approve',
                    expected_version: detail().version,
                },
            }),
        ]);
    });

    it('saves a changed project first, then approves against the saved version', async () => {
        const user = userEvent.setup();
        render(<RequestShow {...props()} />);

        await user.click(screen.getByRole('button', { name: 'Approve' }));
        const dialog = await screen.findByRole('dialog', {
            name: 'Approve request',
        });
        await chooseOption(user, 'Project', 'Synthetic storefront');
        expect(
            within(dialog).getByRole('combobox', { name: 'Project' }),
        ).toHaveTextContent('Synthetic storefront');
        await user.click(
            within(dialog).getByRole('button', { name: 'Approve' }),
        );

        await waitFor(() => expect(inertia.reloads).toBe(1));
        expect(inertia.visits).toHaveLength(2);
        expect(inertia.visits[0]).toMatchObject({
            method: 'patch',
            url: UPDATE,
            data: {
                kind: 'feature',
                title: 'SSO for the synthetic partner portal',
                priority: 'normal',
                project: 'project-public-id-2',
                needed_by: '2027-02-26',
                budget_band: '1k_5k',
                assignee: 'member-1',
                expected_version: detail().version,
            },
        });
        expect(inertia.visits[1]).toMatchObject({
            method: 'post',
            url: TRANSITIONS,
            data: { transition: 'approve', expected_version: SAVED_VERSION },
        });
        expect(inertia.visits[1].key).not.toBe(inertia.visits[0].key);
    });

    it('keeps the saved project when the approval is refused, and retries only the approval', async () => {
        const user = userEvent.setup();
        render(<RequestShow {...props()} />);

        await user.click(screen.getByRole('button', { name: 'Approve' }));
        const dialog = await screen.findByRole('dialog', {
            name: 'Approve request',
        });
        await chooseOption(user, 'Project', 'Synthetic storefront');
        inertia.respond(200, {
            data: { version: SAVED_VERSION, web_url: BASE },
        });
        inertia.respond(503, { message: 'Try again shortly.' });
        await user.click(
            within(dialog).getByRole('button', { name: 'Approve' }),
        );

        expect(
            await within(dialog).findByText('Try again shortly.'),
        ).toBeInTheDocument();
        await user.click(
            within(dialog).getByRole('button', { name: 'Approve' }),
        );

        await waitFor(() => expect(inertia.reloads).toBe(1));
        expect(inertia.visits.map((visit) => visit.method)).toEqual([
            'patch',
            'post',
            'post',
        ]);
        // The retry is the same approval: same key, same saved version.
        expect(inertia.visits[2].key).toBe(inertia.visits[1].key);
        expect(inertia.visits[2].data).toEqual(inertia.visits[1].data);
    });

    it('edits the details in a dialog whose selects show labels', async () => {
        const user = userEvent.setup();
        render(<RequestShow {...props()} />);

        await user.click(screen.getByRole('button', { name: 'Edit details' }));
        const dialog = await screen.findByRole('dialog', {
            name: 'Edit details',
        });
        expect(
            within(dialog).getByRole('combobox', { name: 'Kind' }),
        ).toHaveTextContent('New feature');
        expect(
            within(dialog).getByRole('combobox', { name: 'Assignee' }),
        ).toHaveTextContent('Sam Operator');
        expect(
            within(dialog).getByRole('combobox', { name: 'Budget (optional)' }),
        ).toHaveTextContent('$1,000 – $5,000');
        expect(within(dialog).queryByText('member-1')).not.toBeInTheDocument();
        expect(within(dialog).queryByText('1k_5k')).not.toBeInTheDocument();

        await chooseOption(user, 'Assignee', 'Priya Synthetic');
        await chooseOption(user, 'Priority', 'Urgent');
        await user.click(
            within(dialog).getByRole('button', { name: 'Save details' }),
        );

        await waitFor(() => expect(inertia.reloads).toBe(1));
        expect(inertia.visits).toEqual([
            expect.objectContaining({
                method: 'patch',
                url: UPDATE,
                data: expect.objectContaining({
                    assignee: 'member-2',
                    priority: 'urgent',
                    expected_version: detail().version,
                }),
            }),
        ]);
    });

    it('says the request changed when the API refuses a stale edit', async () => {
        const user = userEvent.setup();
        inertia.respond(409, {
            message: 'This request changed since it was read.',
        });
        render(<RequestShow {...props()} />);

        await user.click(screen.getByRole('button', { name: 'Edit details' }));
        const dialog = await screen.findByRole('dialog', {
            name: 'Edit details',
        });
        await user.click(
            within(dialog).getByRole('button', { name: 'Save details' }),
        );

        expect(
            await within(dialog).findByText(
                'This request changed since it was read.',
            ),
        ).toHaveAttribute('role', 'alert');
        expect(inertia.reloads).toBe(0);
    });

    it('offers no editing when the server sends no update URL', () => {
        render(<RequestShow {...props({ update_url: null })} />);

        expect(
            screen.queryByRole('button', { name: 'Edit details' }),
        ).not.toBeInTheDocument();
        expect(
            screen.queryByRole('button', { name: 'Assign' }),
        ).not.toBeInTheDocument();
    });

    it('assigns the request from its own dialog through requests.update', async () => {
        const user = userEvent.setup();
        render(<RequestShow {...props()} />);

        await user.click(screen.getByRole('button', { name: 'Assign' }));
        const dialog = await screen.findByRole('dialog', { name: 'Assign' });
        await chooseOption(user, 'Assignee', 'Priya Synthetic');
        await user.click(
            within(dialog).getByRole('button', { name: 'Save assignee' }),
        );

        await waitFor(() => expect(inertia.reloads).toBe(1));
        expect(inertia.visits).toEqual([
            expect.objectContaining({
                method: 'patch',
                url: UPDATE,
                data: {
                    assignee: 'member-2',
                    expected_version: props().request.version,
                },
            }),
        ]);
    });

    it('offers the request to an agent, with where to connect one', () => {
        render(
            <RequestShow
                {...props({
                    agent: {
                        reference: 'REQ-0147',
                        suggestion:
                            'Get request REQ-0147 from SVC and download its files',
                        setup_url: '/workspaces/workspace-1/mcp',
                    },
                })}
            />,
        );

        expect(
            screen.getByRole('heading', { name: 'Open in an agent' }),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('link', { name: 'Connect an agent to SVC' }),
        ).toHaveAttribute('href', '/workspaces/workspace-1/mcp');
    });

    it('shows the proposal with its page and passes where the work goes to the approval', async () => {
        const user = userEvent.setup();
        render(
            <RequestShow
                {...props({
                    proposal: {
                        id: 'proposal-1',
                        title: UNBROKEN_TITLE,
                        status: 'accepted',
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
                        accepted_at: '2026-12-13T10:00:00Z',
                        declined_at: null,
                        decline_reason: null,
                        url: '/workspaces/workspace-1/clients/company-1/proposals/proposal-1',
                        send: null,
                        withdraw: null,
                    },
                    where_work_goes: {
                        destinations: [
                            {
                                project: 'project-public-id-1',
                                agreement: 'Hourly terms',
                                terms: null,
                                hourly_rate: { amount: 15000, currency: 'USD' },
                                not_covered: null,
                                proposal_rate: null,
                            },
                        ],
                        proposal_url: `${API}/proposal?side=workspace`,
                        currency: 'USD',
                        proposal_rate: null,
                        proposal_items: itemOptions(),
                    },
                })}
            />,
        );

        expect(screen.getByText('Accepted')).toBeInTheDocument();
        expect(
            screen.getByRole('link', { name: 'Open proposal' }),
        ).toHaveAttribute(
            'href',
            '/workspaces/workspace-1/clients/company-1/proposals/proposal-1',
        );
        expect(horizontalOverflowRisks(document.body as HTMLElement)).toEqual(
            [],
        );

        await user.click(screen.getByRole('button', { name: 'Approve' }));
        const dialog = await screen.findByRole('dialog', {
            name: 'Approve request',
        });
        expect(
            within(dialog).getByText('Hourly at $150.00'),
        ).toBeInTheDocument();
    });

    it('keeps an unbroken title, client and note inside the window', () => {
        const { container } = render(
            <RequestShow
                {...props({
                    request: detail({
                        title: UNBROKEN_TITLE,
                        reference: `REQ-${'9'.repeat(40)}`,
                        client: { name: UNBROKEN_CLIENT, url: null },
                        assignee_name: `Sam${'Unbroken'.repeat(10)}`,
                    }),
                    timeline: [
                        comment({ internal: true, body: 'z'.repeat(300) }),
                    ],
                    agent: {
                        reference: `REQ-${'9'.repeat(40)}`,
                        suggestion: `Get request REQ-${'9'.repeat(40)} from SVC and download its files`,
                        setup_url: '/workspaces/workspace-1/mcp',
                    },
                })}
            />,
        );

        expect(horizontalOverflowRisks(container)).toEqual([]);
    });
});
