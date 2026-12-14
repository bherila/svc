import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { SHELL_CONTAINER } from '@/lib/layout';
import { sharedPageProps } from '@/test/shared-page-props';
import { clientOption, workspaceNavigation } from '@/test/workspace-navigation';
import type { RelyingApplication } from '@/types/auth';
import type { WorkspaceNavigation } from '@/types/navigation';
import WorkspaceShell from './workspace-shell';

const visit = vi.fn();

let navigation: WorkspaceNavigation | null = null;
let applications: RelyingApplication[] = [];

beforeEach(() => {
    applications = [];
    visit.mockClear();
});

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    // `method` and `as` are Inertia's own props rather than DOM attributes, and
    // `as` changes the element - a non-GET Link renders a button, not an
    // anchor. Honoured here rather than forwarded, so the sign-out item is the
    // element the real one would be.
    Link: ({
        href,
        children,
        method,
        as,
        ...rest
    }: {
        href: string;
        children: ReactNode;
        method?: string;
        as?: string;
    }) =>
        as === 'button' ? (
            <button type="button" data-method={method} {...rest}>
                {children}
            </button>
        ) : (
            <a href={href} {...rest}>
                {children}
            </a>
        ),
    router: {
        visit: (...args: unknown[]) => visit(...args),
        post: vi.fn(),
    },
    usePage: () => ({
        props: sharedPageProps({
            workspaceNavigation: navigation,
            applications,
        }),
    }),
}));

/** The bar, in document order, as a reader scans it left to right. */
function navbarText(): string[] {
    const bar = screen.getByRole('banner');

    return Array.from(bar.querySelectorAll('a, button, [role="combobox"]')).map(
        (element) => (element.textContent ?? '').trim(),
    );
}

describe('workspace shell', () => {
    it('reads left to right: leave, the workspace, the client, then its modules', () => {
        navigation = workspaceNavigation();

        render(
            <WorkspaceShell activeModule="home">
                <p>Body</p>
            </WorkspaceShell>,
        );

        const order = navbarText();

        // The exit button carries an icon and no text, so its entry is empty.
        expect(order[0]).toBe('');
        expect(order[1]).toBe('Synthetic Workspace');
        expect(order[2]).toBe('Aa Synthetic Client');
        // The overflow menu on the client's name is an icon button.
        expect(order[3]).toBe('');
        expect(order.slice(4, 10)).toEqual([
            'Overview',
            'Agreements',
            'Invoices',
            'Time',
            'Tasks',
            'Files',
        ]);
    });

    it('sends the exit control to the workspace selector rather than the public home', () => {
        navigation = workspaceNavigation();

        render(
            <WorkspaceShell>
                <p>Body</p>
            </WorkspaceShell>,
        );

        expect(
            screen.getByRole('link', { name: 'Leave this workspace' }),
        ).toHaveAttribute('href', '/app');
    });

    it('puts search, appearance and the account menu after the tabs', () => {
        navigation = workspaceNavigation();

        render(
            <WorkspaceShell activeModule="home">
                <p>Body</p>
            </WorkspaceShell>,
        );

        const order = navbarText();

        expect(order.indexOf('Files')).toBeLessThan(
            order.findIndex((label) => label.startsWith('Search')),
        );
        expect(
            screen.getByRole('combobox', { name: 'Appearance' }),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('button', { name: 'Account and settings' }),
        ).toBeInTheDocument();
    });

    /**
     * The bar names the workspace and the client, and nothing else navigational.
     * The directory and the operations screen were each a second route to what
     * the tabs already reach, and having two of everything is what made getting
     * anywhere take four clicks and a guess.
     */
    it('names the workspace and offers no directory or operations screen', () => {
        navigation = workspaceNavigation();

        render(
            <WorkspaceShell activeModule="home">
                <p>Body</p>
            </WorkspaceShell>,
        );

        expect(screen.getByTitle('Synthetic Workspace')).toHaveTextContent(
            'Synthetic Workspace',
        );

        for (const label of ['Manage', 'Operations']) {
            expect(screen.queryByText(label)).not.toBeInTheDocument();
        }
    });

    it.each([
        ['home', 'Overview'],
        ['invoices', 'Invoices'],
        ['time', 'Time'],
        ['tasks', 'Tasks'],
    ] as const)('marks %s as the current page', (module, label) => {
        navigation = workspaceNavigation();

        render(
            <WorkspaceShell activeModule={module}>
                <p>Body</p>
            </WorkspaceShell>,
        );

        expect(screen.getByRole('link', { name: label })).toHaveAttribute(
            'aria-current',
            'page',
        );
        expect(
            screen
                .getAllByRole('link')
                .filter((link) => link.getAttribute('aria-current') === 'page'),
        ).toHaveLength(1);
    });

    /**
     * A module with no destination is a module this viewer has no page for -
     * expenses everywhere for now, and every module but Home on the portal
     * until its own screens land. Hidden rather than disabled: a tab that
     * cannot be opened is a promise the bar cannot keep.
     */
    it('hides a module the viewer has no destination for', () => {
        navigation = workspaceNavigation();

        render(
            <WorkspaceShell activeModule="home">
                <p>Body</p>
            </WorkspaceShell>,
        );

        expect(
            screen.queryByRole('link', { name: 'Expenses' }),
        ).not.toBeInTheDocument();
    });

    it('[ACC-8] shows the portal Services tab only when the server sends the destination', () => {
        navigation = workspaceNavigation({
            clients: [
                clientOption('company-1', 'Aa Synthetic Client', {
                    services: '/portal/company-1/services',
                }),
            ],
        });

        const { unmount } = render(
            <WorkspaceShell activeModule="services">
                <p>Body</p>
            </WorkspaceShell>,
        );

        expect(screen.getByRole('link', { name: 'Services' })).toHaveAttribute(
            'href',
            '/portal/company-1/services',
        );
        expect(screen.getByRole('link', { name: 'Services' })).toHaveAttribute(
            'aria-current',
            'page',
        );
        unmount();

        navigation = workspaceNavigation();
        render(
            <WorkspaceShell activeModule="home">
                <p>Body</p>
            </WorkspaceShell>,
        );

        expect(
            screen.queryByRole('link', { name: 'Services' }),
        ).not.toBeInTheDocument();
    });

    it('keeps the current module when the client changes', async () => {
        navigation = workspaceNavigation();

        render(
            <WorkspaceShell activeModule="invoices">
                <p>Body</p>
            </WorkspaceShell>,
        );

        await userEvent.click(
            screen.getByRole('button', { name: /^Current client/ }),
        );
        await userEvent.click(
            screen.getByRole('link', { name: 'Bb Synthetic Client' }),
        );

        expect(visit).toHaveBeenCalledWith(
            '/workspaces/workspace-1/clients/company-2/invoices',
        );
    });

    /**
     * Switching to a client whose route family has no such module lands on its
     * home rather than on a URL assembled in the browser. This is the portal
     * case: the same person can be an operator of one company and a client of
     * another.
     */
    it('falls back to client home when the new client has no such module', async () => {
        navigation = workspaceNavigation({
            clients: [
                clientOption('company-1', 'Aa Synthetic Client'),
                {
                    id: 'company-2',
                    name: 'Bb Synthetic Client',
                    destinations: {
                        home: '/portal/company-2',
                        agreements: null,
                        invoices: null,
                        time: null,
                        files: null,
                        settings: null,
                        expenses: null,
                        tasks: null,
                        notes: null,
                        discussions: null,
                        billing: null,
                        services: null,
                        requests: null,
                    },
                },
            ],
        });

        render(
            <WorkspaceShell activeModule="invoices">
                <p>Body</p>
            </WorkspaceShell>,
        );

        await userEvent.click(
            screen.getByRole('button', { name: /^Current client/ }),
        );
        await userEvent.click(
            screen.getByRole('link', { name: 'Bb Synthetic Client' }),
        );

        expect(visit).toHaveBeenCalledWith('/portal/company-2');
    });

    it('filters the client list as you type', async () => {
        navigation = workspaceNavigation();

        render(
            <WorkspaceShell activeModule="home">
                <p>Body</p>
            </WorkspaceShell>,
        );

        await userEvent.click(
            screen.getByRole('button', { name: /^Current client/ }),
        );
        await userEvent.type(
            screen.getByRole('textbox', { name: 'Filter clients' }),
            'Bb',
        );

        expect(
            screen.getByRole('link', { name: 'Bb Synthetic Client' }),
        ).toBeInTheDocument();
        expect(
            screen.queryByRole('link', { name: 'Aa Synthetic Client' }),
        ).not.toBeInTheDocument();
    });

    /**
     * The screen that asks the reader to choose a client is the screen that
     * most needs the switcher. Its predecessor rendered the page bare here,
     * which is exactly backwards.
     */
    it('still renders the bar when no client is selected', () => {
        navigation = workspaceNavigation({
            current_client_id: null,
            // No workspace tier (a portal user), so the switcher is the way in.
            workspace_destinations: null,
        });

        render(
            <WorkspaceShell>
                <p>Choose a client company to continue</p>
            </WorkspaceShell>,
        );

        expect(
            screen.getByRole('link', { name: 'Leave this workspace' }),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('button', { name: /^Current client/ }),
        ).toHaveTextContent('Select a client');
        expect(
            screen.queryByRole('link', { name: 'Invoices' }),
        ).not.toBeInTheDocument();
    });

    /**
     * The bar and the page have to be drawn in the same column.
     *
     * They were not: the bar spanned the viewport while each page centred a
     * column of whatever width it had picked, so on a wide screen the wordmark
     * sat hard against the left edge and the account menu hard against the
     * right, lining up with nothing below them. Asserted against the shared
     * constant rather than a copied class string, so this fails if the two ever
     * stop sharing one definition.
     */
    it('draws its row in the same column the page uses', () => {
        navigation = workspaceNavigation();

        render(
            <WorkspaceShell activeModule="home">
                <p>Body</p>
            </WorkspaceShell>,
        );

        const row = screen.getByRole('banner').firstElementChild;

        for (const token of SHELL_CONTAINER.split(' ')) {
            expect(row).toHaveClass(token);
        }
    });

    /**
     * The row must not wrap, and the strip's fallback when squeezed was worse
     * than wrapping: between the switcher and the account menu it collapsed to
     * nothing, and a phone had no way to reach Invoices, Time or Tasks at all.
     */
    it('offers the same modules through the narrow-width menu', async () => {
        navigation = workspaceNavigation();

        render(
            <WorkspaceShell activeModule="time">
                <p>Body</p>
            </WorkspaceShell>,
        );

        const trigger = screen.getByRole('button', {
            name: /Client sections$/,
        });

        // The trigger names where the reader is, so the bar still answers
        // "which section" when the strip is not on screen.
        expect(trigger).toHaveTextContent('Time');

        await userEvent.click(trigger);

        const menu = await screen.findAllByRole('menuitem');

        expect(menu.map((item) => item.textContent)).toEqual([
            'Overview',
            'Agreements',
            'Invoices',
            'Time',
            'Tasks',
            'Files',
            // Not tabs: a phone has no room for the menu beside the client's
            // name, so they follow the tabs here.
            'Client settings',
            'Notes',
            'Discussions',
        ]);
    });

    /**
     * A control that can never answer is worse than a missing one: the palette
     * searches the workspaces this person is a member of, and a portal user is
     * deliberately a member of none, so on the client's own screen the trigger
     * promised a search that would always come back empty.
     */
    it('offers search only to a viewer whose search can return something', () => {
        navigation = workspaceNavigation({
            permissions: {
                manage_workspace: false,
                create_client: false,
                manage_current_client: false,
                search: false,
            },
        });

        render(
            <WorkspaceShell activeModule="home">
                <p>Body</p>
            </WorkspaceShell>,
        );

        expect(
            screen.queryByRole('button', { name: /Search/ }),
        ).not.toBeInTheDocument();

        // The controls that do mean something for every viewer stay.
        expect(
            screen.getByRole('combobox', { name: 'Appearance' }),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('button', { name: 'Account and settings' }),
        ).toBeInTheDocument();
    });

    it('renders nothing but the page off a workspace route', () => {
        navigation = null;

        render(
            <WorkspaceShell>
                <p>Body</p>
            </WorkspaceShell>,
        );

        expect(screen.queryByRole('banner')).not.toBeInTheDocument();
        expect(screen.getByText('Body')).toBeInTheDocument();
    });

    it('signs out with a POST, and offers the provider’s other apps', async () => {
        navigation = workspaceNavigation();
        applications = [
            {
                key: 'other',
                name: 'Synthetic Sibling App',
                url: 'https://example.test/app',
            },
        ];

        render(
            <WorkspaceShell activeModule="home">
                <p>Body</p>
            </WorkspaceShell>,
        );

        await userEvent.click(
            screen.getByRole('button', { name: 'Account and settings' }),
        );

        expect(
            await screen.findByRole('menuitem', { name: 'Sign out' }),
        ).toHaveAttribute('data-method', 'post');
        expect(
            screen.getByRole('menuitem', { name: 'Synthetic Sibling App' }),
        ).toHaveAttribute('href', 'https://example.test/app');
    });

    it('offers workspace settings only to a viewer who may manage the workspace', async () => {
        navigation = workspaceNavigation({
            workspace_settings_href: '/workspaces/workspace-1/settings',
            permissions: {
                manage_workspace: false,
                create_client: false,
                manage_current_client: false,
                search: true,
            },
        });

        render(
            <WorkspaceShell activeModule="home">
                <p>Body</p>
            </WorkspaceShell>,
        );

        await userEvent.click(
            screen.getByRole('button', { name: 'Account and settings' }),
        );

        expect(
            await screen.findByRole('menuitem', { name: 'Sign out' }),
        ).toBeInTheDocument();
        expect(
            screen.queryByRole('menuitem', { name: 'Workspace settings' }),
        ).not.toBeInTheDocument();
        expect(
            screen.getByRole('menuitem', { name: 'MCP setup guide' }),
        ).toHaveAttribute('href', '/workspaces/workspace-1/mcp');
    });

    it('offers Payments from the server-sent URL, and only when there is one', async () => {
        navigation = workspaceNavigation({
            payments_href: '/workspaces/workspace-1/payments',
        });

        const { unmount } = render(
            <WorkspaceShell activeModule="home">
                <p>Body</p>
            </WorkspaceShell>,
        );

        await userEvent.click(
            screen.getByRole('button', { name: 'Account and settings' }),
        );

        expect(
            await screen.findByRole('menuitem', { name: 'Payments' }),
        ).toHaveAttribute('href', '/workspaces/workspace-1/payments');

        unmount();
        navigation = workspaceNavigation({ payments_href: null });

        render(
            <WorkspaceShell activeModule="home">
                <p>Body</p>
            </WorkspaceShell>,
        );

        await userEvent.click(
            screen.getByRole('button', { name: 'Account and settings' }),
        );

        expect(
            await screen.findByRole('menuitem', { name: 'Sign out' }),
        ).toBeInTheDocument();
        expect(
            screen.queryByRole('menuitem', { name: 'Payments' }),
        ).not.toBeInTheDocument();
    });

    it('offers adding a client only to a viewer who may create one', async () => {
        navigation = workspaceNavigation({
            permissions: {
                manage_workspace: false,
                create_client: false,
                manage_current_client: false,
                search: true,
            },
        });

        render(
            <WorkspaceShell activeModule="home">
                <p>Body</p>
            </WorkspaceShell>,
        );

        await userEvent.click(
            screen.getByRole('button', { name: /^Current client/ }),
        );

        expect(
            screen.queryByRole('button', { name: 'Add client' }),
        ).not.toBeInTheDocument();
    });
    describe('workspace tier', () => {
        it('shows the workspace tabs, and no switcher, while no client is selected', () => {
            navigation = workspaceNavigation({ current_client_id: null });

            render(
                <WorkspaceShell activeSection="invoices">
                    <p>Body</p>
                </WorkspaceShell>,
            );

            const strip = screen.getByRole('navigation', {
                name: 'Workspace sections',
            });

            expect(
                within(strip)
                    .getAllByRole('link')
                    .map((link) => link.textContent),
            ).toEqual(['Dashboard', 'Clients', 'Invoices', 'Time', 'Finance']);
            expect(
                within(strip).getByRole('link', { name: 'Invoices' }),
            ).toHaveAttribute('aria-current', 'page');
            expect(
                screen.queryByRole('button', { name: /^Current client/ }),
            ).not.toBeInTheDocument();
        });

        it('renders only the tabs the server sent a URL for', () => {
            navigation = workspaceNavigation({
                current_client_id: null,
                workspace_destinations: {
                    my_work: null,
                    submissions: null,
                    timesheet: null,
                    dashboard: '/workspaces/workspace-1/dashboard',
                    clients: '/workspaces/workspace-1/clients',
                    invoices: null,
                    time: null,
                    finance: null,
                    requests: null,
                },
            });

            render(
                <WorkspaceShell activeSection="dashboard">
                    <p>Body</p>
                </WorkspaceShell>,
            );

            const strip = screen.getByRole('navigation', {
                name: 'Workspace sections',
            });

            expect(
                within(strip)
                    .getAllByRole('link')
                    .map((link) => link.textContent),
            ).toEqual(['Dashboard', 'Clients']);
        });

        it('collapses the workspace tabs into a menu naming the section', async () => {
            navigation = workspaceNavigation({ current_client_id: null });

            render(
                <WorkspaceShell activeSection="dashboard">
                    <p>Body</p>
                </WorkspaceShell>,
            );

            const trigger = screen.getByRole('button', {
                name: /Workspace sections$/,
            });

            expect(trigger).toHaveTextContent('Dashboard');

            await userEvent.click(trigger);

            expect(
                (await screen.findAllByRole('menuitem')).map(
                    (item) => item.textContent,
                ),
            ).toEqual(['Dashboard', 'Clients', 'Invoices', 'Time', 'Finance']);
        });

        it('offers All clients in the switcher, going back to the dashboard', async () => {
            navigation = workspaceNavigation();

            render(
                <WorkspaceShell activeModule="home">
                    <p>Body</p>
                </WorkspaceShell>,
            );

            await userEvent.click(
                screen.getByRole('button', { name: /^Current client/ }),
            );

            expect(
                screen.getByRole('link', { name: 'All clients' }),
            ).toHaveAttribute('href', '/workspaces/workspace-1/dashboard');
        });

        it('puts settings and the other modules in the menu on the client name', async () => {
            navigation = workspaceNavigation();

            render(
                <WorkspaceShell activeModule="home">
                    <p>Body</p>
                </WorkspaceShell>,
            );

            await userEvent.click(
                screen.getByRole('button', {
                    name: 'More for Aa Synthetic Client',
                }),
            );

            expect(
                (await screen.findAllByRole('menuitem')).map(
                    (item) => item.textContent,
                ),
            ).toEqual(['Client settings', 'Notes', 'Discussions']);
        });

        it('opens help from the bar', async () => {
            navigation = workspaceNavigation();

            render(
                <WorkspaceShell activeModule="home">
                    <p>Body</p>
                </WorkspaceShell>,
            );

            await userEvent.click(screen.getByRole('button', { name: 'Help' }));

            expect(
                await screen.findByRole('dialog', { name: 'Help' }),
            ).toBeInTheDocument();
        });
    });
});
