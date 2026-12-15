import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import PortalRequestCreate from '@/pages/portal/requests/create';
import { horizontalOverflowRisks } from '@/test/horizontal-overflow';
import { formOptions } from '@/test/request-fixtures';
import { inertia, SAVED_URL } from '@/test/request-inertia';
import { chooseOption } from '@/test/select';

vi.mock('@inertiajs/react', async () =>
    (await import('@/test/request-inertia')).inertiaModule(),
);

const STORE = '/api/v1/workspaces/ws-1/clients/company-1/requests?side=client';

beforeEach(() => inertia.reset());

describe('portal new request', () => {
    it('offers every kind as a card and every limit from the server', () => {
        render(
            <PortalRequestCreate
                store_url={STORE}
                upload_limits={null}
                options={formOptions()}
                workspace_name="Synthetic Studio"
            />,
        );

        expect(
            screen.getByRole('heading', { level: 1, name: 'New request' }),
        ).toBeInTheDocument();
        const kinds = screen.getByRole('group', {
            name: 'What kind of request is it?',
        });
        expect(within(kinds).getAllByRole('button')).toHaveLength(6);
        expect(
            within(kinds).getByRole('button', { name: /Proposal/ }),
        ).toHaveAttribute('aria-pressed', 'false');
        expect(screen.queryByText(/quote/i)).not.toBeInTheDocument();
        expect(screen.getByLabelText('Title')).toHaveAttribute(
            'maxlength',
            '200',
        );
        expect(screen.getByLabelText('Describe it')).toHaveAttribute(
            'maxlength',
            '20000',
        );
        const neededBy = screen.getByLabelText('Needed by (optional)');
        expect(neededBy).toHaveAttribute('min', '2026-12-15');
        expect(neededBy).toHaveAttribute('max', '2031-12-14');
        expect(screen.getByRole('button', { name: 'Normal' })).toHaveAttribute(
            'aria-pressed',
            'true',
        );
    });

    it('posts the request with nulls for what was left out', async () => {
        const user = userEvent.setup();
        render(
            <PortalRequestCreate
                store_url={STORE}
                upload_limits={null}
                options={formOptions()}
                workspace_name="Synthetic Studio"
            />,
        );

        await user.click(screen.getByRole('button', { name: /Proposal/ }));
        expect(
            screen.getByRole('button', { name: /Proposal/ }),
        ).toHaveAttribute('aria-pressed', 'true');
        await user.type(screen.getByLabelText('Title'), 'Rebuild the map');
        await user.type(
            screen.getByLabelText('Describe it'),
            'Search by postcode.',
        );
        await user.click(screen.getByRole('button', { name: 'Urgent' }));
        await user.click(
            screen.getByRole('button', { name: 'Submit request' }),
        );

        // The new request's own page opens once the API has recorded it.
        await waitFor(() => expect(inertia.navigations).toEqual([SAVED_URL]));
        expect(inertia.visits).toEqual([
            expect.objectContaining({
                method: 'post',
                url: STORE,
                key: expect.any(String),
                data: {
                    kind: 'proposal',
                    title: 'Rebuild the map',
                    body: 'Search by postcode.',
                    priority: 'urgent',
                    project: null,
                    needed_by: null,
                    budget_band: null,
                },
            }),
        ]);
    });

    it('shows the label of a chosen project and budget, and sends their values', async () => {
        const user = userEvent.setup();
        render(
            <PortalRequestCreate
                store_url={STORE}
                upload_limits={null}
                options={formOptions()}
                workspace_name="Synthetic Studio"
            />,
        );

        expect(
            screen.getByRole('combobox', { name: 'Project' }),
        ).toHaveTextContent('No project yet');
        await chooseOption(user, 'Project', 'Synthetic storefront');
        await chooseOption(user, 'Budget (optional)', '$1,000 – $5,000');

        expect(
            screen.getByRole('combobox', { name: 'Project' }),
        ).toHaveTextContent('Synthetic storefront');
        expect(
            screen.getByRole('combobox', { name: 'Project' }),
        ).not.toHaveTextContent('project-public-id-2');
        expect(
            screen.getByRole('combobox', { name: 'Budget (optional)' }),
        ).toHaveTextContent('$1,000 – $5,000');

        await user.type(screen.getByLabelText('Title'), 'Storefront tweak');
        await user.type(screen.getByLabelText('Describe it'), 'Small one.');
        await user.click(
            screen.getByRole('button', { name: 'Submit request' }),
        );
        await waitFor(() => expect(inertia.visits).toHaveLength(1));
        expect(inertia.visits[0].data).toMatchObject({
            project: 'project-public-id-2',
            budget_band: '1k_5k',
        });
    });

    it('shows each validation error beside its field', async () => {
        const user = userEvent.setup();
        inertia.respond(422, {
            message: 'Choose what kind of request this is.',
            errors: {
                kind: ['Choose what kind of request this is.'],
                title: ['Give the request a title.'],
                needed_by: ['Choose a date within the next five years.'],
            },
        });
        render(
            <PortalRequestCreate
                store_url={STORE}
                upload_limits={null}
                options={formOptions()}
                workspace_name="Synthetic Studio"
            />,
        );

        await user.type(screen.getByLabelText('Title'), 'x');
        await user.type(screen.getByLabelText('Describe it'), 'y');
        await user.click(
            screen.getByRole('button', { name: 'Submit request' }),
        );

        expect(
            await screen.findByText('Choose what kind of request this is.'),
        ).toHaveAttribute('role', 'alert');
        expect(inertia.navigations).toEqual([]);
        expect(screen.getByLabelText('Title')).toHaveAttribute(
            'aria-invalid',
            'true',
        );
        expect(screen.getByLabelText('Title')).toHaveAccessibleDescription(
            'Give the request a title.',
        );
        expect(
            screen.getByLabelText('Needed by (optional)'),
        ).toHaveAccessibleDescription(
            'Choose a date within the next five years.',
        );
    });

    it('keeps an unbroken workspace name inside the window', () => {
        const name = `Studio${'Unbroken'.repeat(10)}`;
        const { container } = render(
            <PortalRequestCreate
                store_url={STORE}
                upload_limits={null}
                options={{
                    ...formOptions(),
                    projects: [
                        {
                            value: 'project-long',
                            label: `Project${'Unbroken'.repeat(10)}`,
                            description: null,
                        },
                    ],
                }}
                workspace_name={name}
            />,
        );

        expect(horizontalOverflowRisks(container)).toEqual([]);
    });
});
