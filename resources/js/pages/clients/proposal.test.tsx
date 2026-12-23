import { fireEvent, render, screen, within } from '@testing-library/react';
import type { ComponentProps, ReactNode } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import ClientProposalDetail from '@/pages/clients/proposal';
import { mixedTotals } from '@/test/proposal-fixtures';

const { apiRequest, formErrors } = vi.hoisted(() => ({
    apiRequest: vi.fn(),
    formErrors: { current: {} as Record<string, string> },
}));

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: ({ href, children }: { href: string; children: ReactNode }) => (
        <a href={href}>{children}</a>
    ),
    useForm: () => ({
        data: { signer_name: '', signer_title: '' },
        errors: formErrors.current,
        processing: false,
        post: vi.fn(),
        setData: vi.fn(),
    }),
}));

vi.mock('@/lib/api', () => ({
    apiRequest,
    newIdempotencyKey: () => 'synthetic-key',
}));

vi.mock('@/lib/refresh-page-props', () => ({ refreshPageProps: vi.fn() }));

vi.mock('@/layouts/workspace-shell', () => ({
    default: ({ children }: { children: ReactNode }) => <>{children}</>,
}));

type Props = ComponentProps<typeof ClientProposalDetail>;

const VERSION = 'p'.repeat(64);

function page(
    proposal: Partial<Props['proposal']> = {},
    overrides: Partial<Props> = {},
) {
    return render(
        <ClientProposalDetail
            company={{ id: 'company-1', name: 'Synthetic Client' }}
            home_href="/portal/company-1"
            proposal={{
                id: 'proposal-1',
                title: 'Synthetic Proposal',
                summary: null,
                terms: null,
                status: 'sent',
                currency: 'USD',
                hourly_rate_amount: null,
                valid_until: null,
                sent_at: '2026-09-01T12:00:00Z',
                accepted_at: null,
                declined_at: null,
                decline_reason: null,
                withdrawn_at: null,
                totals_by_cadence: [
                    { cadence: 'one_time', label: 'one-time', amount: 10000 },
                ],
                ...proposal,
            }}
            items={[]}
            accept_href="/portal/company-1/proposals/proposal-1/accept"
            decline={{ href: '/api/v1/synthetic/decline', version: VERSION }}
            withdraw={null}
            {...overrides}
        />,
    );
}

const closed = { accept_href: null, decline: null } as const;

describe('client proposal detail', () => {
    beforeEach(() => {
        formErrors.current = {};
        apiRequest.mockReset().mockResolvedValue({ ok: true, data: {} });
    });

    it('shows a form-level acceptance refusal returned by the server', () => {
        formErrors.current = {
            engagement:
                'This proposal cannot be accepted automatically. Ask an operator to verify its agreement link.',
        };
        page();

        expect(screen.getByRole('alert')).toHaveTextContent(
            'This proposal cannot be accepted automatically. Ask an operator to verify its agreement link.',
        );
    });

    it('totals each cadence apart, and one cadence as a phrase', () => {
        const items = [
            {
                id: 'item-1',
                description: 'Synthetic support',
                quantity: '1.000',
                unit_amount: 55000,
                cadence: 'semi_annual',
            },
        ];
        const { unmount } = page(
            { totals_by_cadence: mixedTotals(), valid_until: '2027-01-31' },
            { items },
        );
        expect(
            screen.getAllByRole('listitem').map((row) => row.textContent),
        ).toEqual(['$12,000.00 one-time', '$550.00 per month']);
        expect(document.body).not.toHaveTextContent('12,550');
        expect(screen.queryByText(/^Total/)).toBeNull();
        expect(screen.getByText('Valid until 2027-01-31')).toBeInTheDocument();
        // The stored enum is never printed.
        expect(
            screen.getByRole('cell', { name: 'Semi annual' }),
        ).toBeInTheDocument();
        unmount();

        const single = page({ totals_by_cadence: mixedTotals().slice(1) });
        expect(screen.getByText(/^Total/)).toHaveTextContent(
            /^Total \$550\.00 per month$/,
        );
        expect(screen.queryByRole('listitem')).toBeNull();
        single.unmount();

        page({ totals_by_cadence: [] });
        expect(screen.getByText(/^Total/)).toHaveTextContent(/^Total \$0\.00$/);
    });

    it('says what an hour costs only when the proposal states a rate', () => {
        const without = page();
        expect(screen.queryByText(/billed by the hour/)).toBeNull();
        without.unmount();

        page({ hourly_rate_amount: 15000 });
        expect(screen.getByText(/^Time billed by the hour/)).toHaveTextContent(
            /^Time billed by the hour \$150\.00 per hour$/,
        );
    });

    it.each([
        ['  Too much for this quarter.  ', 'Too much for this quarter.'],
        ['   ', undefined],
    ])(
        'declines after a confirmation, with the reason only when there is one',
        async (typed, reason) => {
            page();
            fireEvent.click(
                screen.getByRole('button', { name: 'Decline proposal' }),
            );
            const dialog = await screen.findByRole('dialog');
            const note = within(dialog).getByRole('textbox', {
                name: /Reason/,
            });
            expect(note).toHaveAttribute('maxlength', '1000');
            fireEvent.change(note, { target: { value: typed } });
            expect(apiRequest).not.toHaveBeenCalled();

            fireEvent.click(
                within(dialog).getByRole('button', {
                    name: 'Decline proposal',
                }),
            );
            await vi.waitFor(() => expect(apiRequest).toHaveBeenCalledOnce());
            expect(apiRequest).toHaveBeenCalledWith(
                'POST',
                '/api/v1/synthetic/decline',
                {
                    expected_version: VERSION,
                    confirm: true,
                    ...(reason === undefined ? {} : { reason }),
                },
                'synthetic-key',
            );
        },
    );

    it('offers a manager the withdrawal and neither answer', async () => {
        page(
            {},
            {
                ...closed,
                withdraw: {
                    href: '/api/v1/synthetic/withdraw',
                    version: VERSION,
                },
            },
        );

        expect(screen.queryByRole('button', { name: 'Accept' })).toBeNull();
        expect(
            screen.queryByRole('button', { name: 'Decline proposal' }),
        ).toBeNull();
        fireEvent.click(
            screen.getByRole('button', { name: 'Withdraw proposal' }),
        );
        const dialog = await screen.findByRole('dialog');
        expect(within(dialog).queryByRole('textbox')).toBeNull();
        fireEvent.click(
            within(dialog).getByRole('button', { name: 'Withdraw proposal' }),
        );
        await vi.waitFor(() =>
            expect(apiRequest).toHaveBeenCalledWith(
                'POST',
                '/api/v1/synthetic/withdraw',
                { expected_version: VERSION, confirm: true },
                'synthetic-key',
            ),
        );
    });

    it('says how a proposal ended, and offers nothing more', () => {
        const { unmount } = page(
            {
                status: 'declined',
                declined_at: '2026-09-02T12:00:00Z',
                decline_reason: 'Synthetic reason',
            },
            closed,
        );
        expect(screen.getByText(/^Declined .*2026/)).toBeInTheDocument();
        expect(
            screen.getByText('Reason: Synthetic reason'),
        ).toBeInTheDocument();
        expect(screen.queryByRole('button')).toBeNull();
        unmount();

        const expired = page(
            { status: 'expired', valid_until: '2026-09-10' },
            closed,
        );
        expect(
            screen.getByText(/was open until .*can no longer be accepted/),
        ).toBeInTheDocument();
        expired.unmount();

        page(
            { status: 'withdrawn', withdrawn_at: '2026-09-02T12:00:00Z' },
            closed,
        );
        expect(screen.getByText(/^Withdrawn .*2026/)).toBeInTheDocument();
    });
});
