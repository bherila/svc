import { render, screen } from '@testing-library/react';
import type { ReactNode } from 'react';
import { describe, expect, it, vi } from 'vitest';
import ClientAgreementDetail from '@/pages/clients/agreement';
import ClientProjectDetail from '@/pages/clients/project';

vi.mock('@/layouts/workspace-shell', () => ({
    default: ({ children }: { children: ReactNode }) => <>{children}</>,
}));
vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: ({
        href,
        children,
        ...props
    }: {
        href: string;
        children: ReactNode;
    }) => (
        <a href={href} {...props}>
            {children}
        </a>
    ),
    router: { visit: vi.fn(), reload: vi.fn() },
}));

const NOTICE = {
    agreement: 'Synthetic hosting',
    href: '/workspaces/workspace-1/clients/company-1/agreements/agreement-1?edit=terms#hourly-rate',
};

type AgreementProps = Parameters<typeof ClientAgreementDetail>[0];

function agreementProps(overrides: Partial<AgreementProps>) {
    return {
        audience: 'operator',
        actions: { update: '/update', activate_enrollment: null },
        company: { id: 'company-1', name: 'Synthetic client' },
        home_href: '/workspaces/workspace-1/clients/company-1',
        files: [],
        agreement: {
            id: 'agreement-1',
            title: 'Synthetic hosting',
            status: 'active',
            is_recurring: true,
            currency: 'USD',
            starts_on: '2026-01-01',
            ends_on: null,
            billing_cadence: 'monthly',
            hourly_rate_amount: null,
            version: 'v-agreement',
        },
        recurring_items: [],
        deferred_backlog: null,
        ...overrides,
    } as unknown as AgreementProps;
}

function renderProject(notice: typeof NOTICE | null) {
    render(
        <ClientProjectDetail
            workspace={{ id: 'workspace-1' }}
            company={{ id: 'company-1', name: 'Synthetic client' }}
            project={{
                id: 'project-1',
                name: 'Synthetic project',
                description: null,
                status: 'active',
                is_visible_to_client: true,
            }}
            tasks={[]}
            time={[]}
            agreements={[]}
            unpriced_time={notice}
        />,
    );
}

/** Billable time that cannot be priced is said where the rate can be set (#819). */
describe('unpriced time', () => {
    it('tells the operator on the project, with the server’s link to the rate', () => {
        renderProject(NOTICE);

        expect(
            screen.getByText(/Synthetic hosting states no hourly rate/),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('link', { name: 'Set the hourly rate' }),
        ).toHaveAttribute('href', NOTICE.href);
    });

    it('says nothing on a project whose time has a price', () => {
        renderProject(null);

        expect(
            screen.queryByRole('link', { name: 'Set the hourly rate' }),
        ).toBeNull();
    });

    it('tells the operator on the agreement and keeps the terms closed until asked', () => {
        render(
            <ClientAgreementDetail
                {...agreementProps({ unpriced_time: NOTICE })}
            />,
        );

        expect(
            screen.getByRole('link', { name: 'Set the hourly rate' }),
        ).toHaveAttribute('href', NOTICE.href);
        expect(screen.queryByLabelText('Hourly rate')).toBeNull();
    });

    it('opens the terms at the rate when the link was followed', () => {
        render(
            <ClientAgreementDetail
                {...agreementProps({
                    unpriced_time: NOTICE,
                    editing_terms: true,
                })}
            />,
        );

        expect(screen.getByLabelText('Hourly rate')).toHaveAttribute(
            'id',
            'hourly-rate',
        );
    });

    it('never says it to a client, whatever arrives', () => {
        render(
            <ClientAgreementDetail
                {...agreementProps({
                    audience: 'client',
                    actions: {
                        update: null,
                        activate_enrollment: null,
                    } as AgreementProps['actions'],
                    unpriced_time: NOTICE,
                    editing_terms: true,
                })}
            />,
        );

        expect(screen.queryByText(/no hourly rate/)).toBeNull();
        expect(screen.queryByLabelText('Hourly rate')).toBeNull();
    });
});
