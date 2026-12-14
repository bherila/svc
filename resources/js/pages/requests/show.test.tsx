import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import RequestShow from '@/pages/requests/show';
import { horizontalOverflowRisks } from '@/test/horizontal-overflow';
import {
    action,
    comment,
    detail,
    event,
    formOptions,
    UNBROKEN_CLIENT,
    UNBROKEN_TITLE,
} from '@/test/request-fixtures';
import { inertia } from '@/test/request-inertia';
import { chooseOption } from '@/test/select';
import type { RequestShowProps } from '@/types/requests';

vi.mock('@inertiajs/react', async () =>
    (await import('@/test/request-inertia')).inertiaModule(),
);

const BASE = '/workspaces/workspace-1/clients/company-1/requests/request-147';
const TRANSITIONS = `${BASE}/transitions`;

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
        comment_url: `${BASE}/comments`,
        can_comment_internally: true,
        files: null,
        actions: ACTIONS,
        update_url: BASE,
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

        expect(inertia.visits).toEqual([
            expect.objectContaining({
                method: 'post',
                url: `${BASE}/comments`,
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

        expect(inertia.visits).toEqual([
            expect.objectContaining({
                method: 'post',
                url: TRANSITIONS,
                data: {
                    transition: 'ask',
                    version: 7,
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
        expect(inertia.visits).toEqual([
            expect.objectContaining({
                method: 'post',
                url: TRANSITIONS,
                data: { transition: 'start', version: 7 },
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
        expect(inertia.visits).toEqual([
            expect.objectContaining({
                method: 'post',
                url: TRANSITIONS,
                data: { transition: 'approve', version: 7 },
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

        expect(inertia.visits).toHaveLength(1);
        expect(inertia.visits[0]).toMatchObject({
            method: 'patch',
            url: BASE,
            data: {
                kind: 'feature',
                title: 'SSO for the synthetic partner portal',
                priority: 'normal',
                project: 'project-public-id-2',
                needed_by: '2027-02-26',
                budget_band: '1k_5k',
                assignee: 'member-1',
                version: 7,
            },
        });

        inertia.visits[0].options.onSuccess?.({
            props: { request: { version: 8 } },
        });

        expect(inertia.visits[1]).toMatchObject({
            method: 'post',
            url: TRANSITIONS,
            data: { transition: 'approve', version: 8 },
        });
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

        expect(inertia.visits).toEqual([
            expect.objectContaining({
                method: 'patch',
                url: BASE,
                data: expect.objectContaining({
                    assignee: 'member-2',
                    priority: 'urgent',
                    version: 7,
                }),
            }),
        ]);
    });

    it('offers no editing when the server sends no update URL', () => {
        render(<RequestShow {...props({ update_url: null })} />);

        expect(
            screen.queryByRole('button', { name: 'Edit details' }),
        ).not.toBeInTheDocument();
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
                })}
            />,
        );

        expect(horizontalOverflowRisks(container)).toEqual([]);
    });
});
