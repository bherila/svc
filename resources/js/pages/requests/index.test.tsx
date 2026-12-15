import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import RequestsIndex from '@/pages/requests/index';
import { horizontalOverflowRisks } from '@/test/horizontal-overflow';
import {
    formOptions,
    summary,
    UNBROKEN_CLIENT,
    UNBROKEN_TITLE,
} from '@/test/request-fixtures';
import { inertia, SAVED_URL } from '@/test/request-inertia';
import { chooseOption } from '@/test/select';
import { workspaceNavigation } from '@/test/workspace-navigation';
import type { RequestsIndexProps } from '@/types/requests';

vi.mock('@inertiajs/react', async () =>
    (await import('@/test/request-inertia')).inertiaModule(),
);

const BASE = '/workspaces/workspace-1';
const STORE =
    '/api/v1/workspaces/workspace-1/clients/company-1/requests?side=workspace';

const OPERATOR_ROW = summary({
    url: `${BASE}/clients/company-1/requests/request-147`,
    client: {
        name: 'Synthetic Robotics',
        url: `${BASE}/clients/company-1/requests`,
    },
    assignee_name: 'Sam Operator',
    priority: 'urgent',
    priority_label: 'Urgent',
    waiting_on_label: 'You',
});

function props(
    overrides: Partial<RequestsIndexProps> = {},
): RequestsIndexProps {
    return {
        scope: 'workspace',
        client: null,
        requests: [OPERATOR_ROW],
        next_url: null,
        tabs: [
            {
                key: 'needs_us',
                label: 'Needs us',
                count: 7,
                url: `${BASE}/requests?tab=needs_us`,
                active: true,
            },
            {
                key: 'waiting_on_client',
                label: 'Waiting on client',
                count: 5,
                url: `${BASE}/requests?tab=waiting_on_client`,
                active: false,
            },
        ],
        counts: {
            submitted: 3,
            waiting_on_us: 4,
            waiting_on_client: 5,
            in_progress: 7,
        },
        filters: { fields: [], clear_url: null },
        empty: null,
        create: null,
        ...overrides,
    };
}

beforeEach(() => {
    inertia.reset();
    inertia.navigation = workspaceNavigation({
        current_client_id: null,
        workspace_destinations: {
            ...workspaceNavigation().workspace_destinations!,
            requests: `${BASE}/requests`,
        },
    });
});

describe('operator requests list', () => {
    it('shows the counts, the tabs and a table with the client column at workspace scope', () => {
        render(<RequestsIndex {...props()} />);

        expect(
            screen.getByRole('heading', { level: 1, name: 'Requests' }),
        ).toBeInTheDocument();
        expect(screen.getByText('Across all clients.')).toBeInTheDocument();
        expect(
            screen.getByText('New, not triaged').parentElement,
        ).toHaveTextContent('3');
        expect(
            screen.getByText('Waiting on us').parentElement,
        ).toHaveTextContent('4');
        expect(
            screen.getByText('Waiting on the client').parentElement,
        ).toHaveTextContent('5');

        const table = screen.getByRole('table');
        expect(
            within(table).getByRole('columnheader', { name: 'Client' }),
        ).toBeInTheDocument();
        expect(
            within(table).getByRole('link', { name: 'Synthetic Robotics' }),
        ).toHaveAttribute('href', `${BASE}/clients/company-1/requests`);
        expect(
            within(table).getByRole('link', {
                name: 'SSO for the synthetic partner portal',
            }),
        ).toHaveAttribute(
            'href',
            `${BASE}/clients/company-1/requests/request-147`,
        );
        expect(within(table).getByText('Sam Operator')).toBeInTheDocument();
        expect(
            within(table).getByText(
                'REQ-0147 · New feature · Urgent · 2 comments',
            ),
        ).toBeInTheDocument();

        // The workspace tier's Requests tab is lit.
        expect(screen.getByRole('link', { name: 'Requests' })).toHaveAttribute(
            'aria-current',
            'page',
        );
        // No triage panel, and nothing to log a request with at this scope.
        expect(screen.queryByRole('complementary')).not.toBeInTheDocument();
        expect(
            screen.queryByRole('button', { name: 'Log a request' }),
        ).not.toBeInTheDocument();
    });

    it('drops the client column for one client and says whose requests these are', () => {
        render(
            <RequestsIndex
                {...props({
                    scope: 'client',
                    client: { name: 'Synthetic Robotics' },
                    requests: [{ ...OPERATOR_ROW, client: null }],
                })}
            />,
        );

        expect(
            screen.getByText('From Synthetic Robotics.'),
        ).toBeInTheDocument();
        expect(
            screen.queryByRole('columnheader', { name: 'Client' }),
        ).not.toBeInTheDocument();
    });

    it('distinguishes no requests at all from an empty tab', () => {
        const { unmount } = render(
            <RequestsIndex
                {...props({
                    scope: 'client',
                    client: { name: 'Synthetic Robotics' },
                    requests: [],
                    empty: 'none_yet',
                })}
            />,
        );

        expect(
            screen.getByText('No requests from Synthetic Robotics yet.'),
        ).toBeInTheDocument();
        unmount();

        render(
            <RequestsIndex
                {...props({ requests: [], empty: 'none_in_tab' })}
            />,
        );
        expect(
            screen.getByText(/Nothing in this tab right now/),
        ).toBeInTheDocument();
        expect(screen.queryByRole('table')).not.toBeInTheDocument();
    });

    it('logs a request for the client from a dialog', async () => {
        const user = userEvent.setup();
        render(
            <RequestsIndex
                {...props({
                    scope: 'client',
                    client: { name: 'Synthetic Robotics' },
                    create: {
                        url: STORE,
                        upload_limits: null,
                        options: formOptions(),
                    },
                })}
            />,
        );

        await user.click(screen.getByRole('button', { name: 'Log a request' }));
        const dialog = await screen.findByRole('dialog', {
            name: 'Log a request',
        });

        await chooseOption(user, 'Kind', 'Bug / support');
        expect(
            within(dialog).getByRole('combobox', { name: 'Kind' }),
        ).toHaveTextContent('Bug / support');
        expect(
            within(dialog).getByRole('combobox', { name: 'Kind' }),
        ).not.toHaveTextContent(/^support/);
        expect(
            within(dialog).getByRole('combobox', { name: 'Priority' }),
        ).toHaveTextContent('Normal');
        await chooseOption(user, 'Project', 'Synthetic partner portal');
        await user.type(
            within(dialog).getByLabelText('Title'),
            'Export times out for large orders',
        );
        await user.type(
            within(dialog).getByLabelText('Describe it'),
            'Phoned in by the client.',
        );
        await user.click(
            within(dialog).getByRole('button', { name: 'Log request' }),
        );

        await waitFor(() => expect(inertia.navigations).toEqual([SAVED_URL]));
        expect(inertia.visits).toEqual([
            expect.objectContaining({
                method: 'post',
                url: STORE,
                key: expect.any(String),
                data: {
                    kind: 'support',
                    title: 'Export times out for large orders',
                    body: 'Phoned in by the client.',
                    priority: 'normal',
                    project: 'project-public-id-1',
                    needed_by: null,
                    budget_band: null,
                },
            }),
        ]);
    });

    it('filters beside the tabs, and says when a filter matches nothing', async () => {
        const user = userEvent.setup();
        const filters: RequestsIndexProps['filters'] = {
            fields: [
                {
                    key: 'client',
                    label: 'Client',
                    value: '',
                    options: [
                        {
                            value: '',
                            label: 'All clients',
                            url: `${BASE}/requests`,
                        },
                        {
                            value: 'company-1',
                            label: UNBROKEN_CLIENT,
                            url: `${BASE}/requests?client=company-1`,
                        },
                    ],
                },
                {
                    key: 'priority',
                    label: 'Priority',
                    value: 'urgent',
                    options: [
                        {
                            value: '',
                            label: 'Any priority',
                            url: `${BASE}/requests`,
                        },
                        {
                            value: 'urgent',
                            label: 'Urgent',
                            url: `${BASE}/requests?priority=urgent`,
                        },
                    ],
                },
            ],
            clear_url: `${BASE}/requests`,
        };
        const { container } = render(
            <RequestsIndex
                {...props({ filters, requests: [], empty: 'none_matching' })}
            />,
        );

        expect(
            screen.getByRole('combobox', { name: 'Priority' }),
        ).toHaveTextContent('Urgent');
        expect(
            screen.getByText(/No requests match these filters/),
        ).toBeInTheDocument();
        expect(screen.queryByRole('table')).not.toBeInTheDocument();
        expect(screen.queryByText(/No requests yet/)).not.toBeInTheDocument();
        expect(
            screen.getByRole('link', { name: 'Clear filters' }),
        ).toHaveAttribute('href', `${BASE}/requests`);
        expect(horizontalOverflowRisks(container)).toEqual([]);

        await chooseOption(user, 'Client', UNBROKEN_CLIENT);
        expect(inertia.navigations).toEqual([
            `${BASE}/requests?client=company-1`,
        ]);
    });

    it('keeps unbroken titles and client names inside the window', () => {
        const { container } = render(
            <RequestsIndex
                {...props({
                    requests: [
                        {
                            ...OPERATOR_ROW,
                            title: UNBROKEN_TITLE,
                            client: { name: UNBROKEN_CLIENT, url: null },
                            assignee_name: `Sam${'Unbroken'.repeat(10)}`,
                        },
                    ],
                })}
            />,
        );

        expect(screen.getByText(UNBROKEN_TITLE)).toBeInTheDocument();
        expect(horizontalOverflowRisks(container)).toEqual([]);
    });
});
