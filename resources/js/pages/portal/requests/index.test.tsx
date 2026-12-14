import { render, screen, within } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import PortalRequestsIndex from '@/pages/portal/requests/index';
import { horizontalOverflowRisks } from '@/test/horizontal-overflow';
import {
    summary,
    UNBROKEN_CLIENT,
    UNBROKEN_TITLE,
} from '@/test/request-fixtures';
import { inertia } from '@/test/request-inertia';
import { clientOption, workspaceNavigation } from '@/test/workspace-navigation';
import type { PortalRequestsIndexProps } from '@/types/requests';

vi.mock('@inertiajs/react', async () =>
    (await import('@/test/request-inertia')).inertiaModule(),
);

const TABS: PortalRequestsIndexProps['tabs'] = [
    {
        key: 'open',
        label: 'Open',
        count: 2,
        url: '/portal/company-1/requests?tab=open',
        active: true,
    },
    {
        key: 'waiting',
        label: 'Waiting on you',
        count: 1,
        url: '/portal/company-1/requests?tab=waiting',
        active: false,
    },
    {
        key: 'closed',
        label: 'Closed',
        count: 14,
        url: '/portal/company-1/requests?tab=closed',
        active: false,
    },
];

const WAITING = summary({
    id: 'request-151',
    reference: 'REQ-0151',
    title: 'Nightly inventory import from the synthetic ERP',
    kind: 'implementation',
    kind_label: 'Implementation',
    status: 'needs_info',
    status_label: 'Needs info',
    waiting_on: 'client',
    waiting_on_label: 'You',
    url: '/portal/company-1/requests/request-151',
});

function props(
    overrides: Partial<PortalRequestsIndexProps> = {},
): PortalRequestsIndexProps {
    return {
        requests: [WAITING, summary()],
        next_url: null,
        waiting_on_you: [WAITING],
        tabs: TABS,
        empty: null,
        create_url: '/portal/company-1/requests/new',
        workspace_name: 'Synthetic Studio',
        ...overrides,
    };
}

beforeEach(() => {
    inertia.reset();
    inertia.navigation = workspaceNavigation({
        clients: [
            clientOption('company-1', 'Synthetic Robotics', {
                home: '/portal/company-1',
                requests: '/portal/company-1/requests',
            }),
        ],
    });
});

describe('portal requests list', () => {
    it('leads with what waits on the client, then lists every request', () => {
        render(<PortalRequestsIndex {...props()} />);

        expect(
            screen.getByRole('heading', { level: 1, name: 'Requests' }),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('link', { name: 'New request' }),
        ).toHaveAttribute('href', '/portal/company-1/requests/new');

        const waiting = screen.getByRole('region', { name: /Waiting on you/ });
        expect(
            within(waiting).getByRole('link', {
                name: 'Answer: Nightly inventory import from the synthetic ERP',
            }),
        ).toHaveAttribute('href', '/portal/company-1/requests/request-151');
        expect(within(waiting).getByText('Needs info')).toBeInTheDocument();

        const table = screen.getByRole('table');
        expect(
            within(table).getByRole('link', {
                name: 'SSO for the synthetic partner portal',
            }),
        ).toHaveAttribute(
            'href',
            '/portal/company-1/requests/0193f0a0-0000-7000-8000-000000000147',
        );
        expect(within(table).getByText('Reviewing')).toBeInTheDocument();
        expect(within(table).getByText('You')).toBeInTheDocument();
        expect(
            within(table).getByText('REQ-0147 · New feature · 2 comments'),
        ).toBeInTheDocument();
        // A status is printed in the server's words, never as the enum.
        expect(screen.queryByText('needs_info')).not.toBeInTheDocument();
    });

    it('draws the tabs as links with their counts, the active one current', () => {
        render(<PortalRequestsIndex {...props()} />);

        const tabs = screen.getByRole('navigation', {
            name: 'Filter requests',
        });
        expect(
            within(tabs).getByRole('link', { name: 'Open · 2' }),
        ).toHaveAttribute('aria-current', 'page');
        expect(
            within(tabs).getByRole('link', { name: 'Closed · 14' }),
        ).toHaveAttribute('href', '/portal/company-1/requests?tab=closed');
    });

    it('shows the Requests tab in the client tier only when the server sends its URL', () => {
        const { unmount } = render(<PortalRequestsIndex {...props()} />);

        expect(screen.getByRole('link', { name: 'Requests' })).toHaveAttribute(
            'aria-current',
            'page',
        );
        unmount();

        inertia.navigation = workspaceNavigation({
            clients: [clientOption('company-1', 'Synthetic Robotics')],
        });
        render(<PortalRequestsIndex {...props()} />);

        expect(
            screen.queryByRole('link', { name: 'Requests' }),
        ).not.toBeInTheDocument();
    });

    it('invites a first request when there are none yet', () => {
        render(
            <PortalRequestsIndex
                {...props({
                    requests: [],
                    waiting_on_you: [],
                    empty: 'none_yet',
                })}
            />,
        );

        expect(
            screen.getByText(
                /You have not asked Synthetic Studio for anything yet/,
            ),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('link', { name: 'Start your first request' }),
        ).toHaveAttribute('href', '/portal/company-1/requests/new');
        expect(screen.queryByRole('table')).not.toBeInTheDocument();
        expect(
            screen.queryByRole('region', { name: /Waiting on you/ }),
        ).not.toBeInTheDocument();
    });

    it('says an empty tab is only this tab, without the invitation', () => {
        render(
            <PortalRequestsIndex
                {...props({ requests: [], empty: 'none_in_tab' })}
            />,
        );

        expect(screen.getByText(/No requests in this tab/)).toBeInTheDocument();
        expect(
            screen.queryByRole('link', { name: 'Start your first request' }),
        ).not.toBeInTheDocument();
    });

    it('offers no way to create when the server sends no create URL', () => {
        render(
            <PortalRequestsIndex
                {...props({
                    create_url: null,
                    empty: 'none_yet',
                    requests: [],
                })}
            />,
        );

        expect(
            screen.queryByRole('link', { name: 'New request' }),
        ).not.toBeInTheDocument();
        expect(
            screen.queryByRole('link', { name: 'Start your first request' }),
        ).not.toBeInTheDocument();
    });

    it('links the next page when there is one', () => {
        render(
            <PortalRequestsIndex
                {...props({
                    next_url: '/portal/company-1/requests?tab=open&cursor=abc',
                })}
            />,
        );

        expect(
            screen.getByRole('link', { name: 'More requests' }),
        ).toHaveAttribute(
            'href',
            '/portal/company-1/requests?tab=open&cursor=abc',
        );
    });

    it('keeps unbroken titles and names inside the window', () => {
        inertia.navigation = workspaceNavigation({
            clients: [
                clientOption('company-1', UNBROKEN_CLIENT, {
                    home: '/portal/company-1',
                    requests: '/portal/company-1/requests',
                }),
            ],
        });
        const long = summary({
            title: UNBROKEN_TITLE,
            reference: `REQ-${'9'.repeat(40)}`,
            project: { name: `Project${'Unbroken'.repeat(10)}`, url: null },
            status: 'needs_info',
            status_label: 'Needs info',
            waiting_on: 'client',
            waiting_on_label: 'You',
        });
        const { container } = render(
            <PortalRequestsIndex
                {...props({
                    requests: [long],
                    waiting_on_you: [long],
                    workspace_name: `Studio${'Unbroken'.repeat(10)}`,
                })}
            />,
        );

        expect(screen.getAllByText(UNBROKEN_TITLE)).toHaveLength(2);
        expect(horizontalOverflowRisks(container)).toEqual([]);
    });
});
