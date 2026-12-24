import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { SubcontractorsCard } from '@/components/requests/subcontractors-card';
import { horizontalOverflowRisks } from '@/test/horizontal-overflow';
import { inertia } from '@/test/request-inertia';
import { chooseOption } from '@/test/select';
import type { RequestSubcontractors } from '@/types/requests';

vi.mock('@inertiajs/react', async () =>
    (await import('@/test/request-inertia')).inertiaModule(),
);

const GRANT = '/api/v1/workspaces/w/requests/r/participants';
const LONG = 'Unbroken'.repeat(14);

function access(
    overrides: Partial<RequestSubcontractors> = {},
): RequestSubcontractors {
    return {
        participants: [
            {
                id: 'grant-1',
                workspace_name: 'Partner Alpha',
                person_name: null,
                granted_at: '2026-12-24T10:00:00Z',
                revoke_url: `${GRANT}/grant-1/revoke`,
            },
            {
                id: 'grant-2',
                workspace_name: 'Partner Beta',
                person_name: 'Boris Example',
                granted_at: '2026-12-24T10:00:00Z',
                revoke_url: `${GRANT}/grant-2/revoke`,
            },
        ],
        options: [
            {
                participant_workspace_id: 'workspace-a',
                workspace_name: 'Partner Alpha',
                people: [{ user_id: 'user-1', name: 'Ana Example' }],
            },
            {
                participant_workspace_id: 'workspace-b',
                workspace_name: 'Partner Beta',
                people: [{ user_id: 'user-2', name: 'Boris Example' }],
            },
        ],
        grant_url: GRANT,
        ...overrides,
    };
}

function open(overrides: Partial<RequestSubcontractors> = {}) {
    return render(
        <SubcontractorsCard access={access(overrides)} reference="REQ-0147" />,
    );
}

beforeEach(() => inertia.reset());

describe('subcontractors on a request', () => {
    it('says who has access, a whole business apart from one person', () => {
        open();

        const rows = screen.getAllByRole('listitem');
        expect(within(rows[0]!).getByText('Partner Alpha')).toBeVisible();
        expect(within(rows[0]!).getByText(/^Everyone there/)).toBeVisible();
        expect(within(rows[1]!).getByText('Boris Example')).toBeVisible();
        expect(within(rows[1]!).getByText(/^Partner Beta/)).toBeVisible();
    });

    it('gives access to one person at the chosen business', async () => {
        const user = userEvent.setup();
        open({ participants: [] });
        expect(
            screen.getByText('Only your team and the client see this request.'),
        ).toBeInTheDocument();

        await user.click(screen.getByRole('button', { name: 'Give access' }));
        const dialog = await screen.findByRole('dialog');
        await chooseOption(user, 'Who there', 'Ana Example');
        // Another business has other people: the person chosen at the first one is dropped.
        await chooseOption(user, 'Business', 'Partner Beta');
        expect(within(dialog).getByLabelText('Who there')).toHaveTextContent(
            'Everyone there',
        );
        await chooseOption(user, 'Who there', 'Boris Example');
        await user.click(
            within(dialog).getByRole('button', { name: 'Give access' }),
        );

        await waitFor(() =>
            expect(screen.queryByRole('dialog')).not.toBeInTheDocument(),
        );
        expect(inertia.visits).toHaveLength(1);
        expect(inertia.visits[0]).toMatchObject({
            method: 'post',
            url: GRANT,
            data: {
                participant_workspace_id: 'workspace-b',
                user_id: 'user-2',
            },
        });
        expect(inertia.reloads).toBe(1);
    });

    it('keeps the dialog open on a refusal and repeats a choice under one key', async () => {
        const user = userEvent.setup();
        const refusal = {
            message: 'They can already open this request.',
            errors: {
                participant_workspace_id: [
                    'They can already open this request.',
                ],
            },
        };
        inertia.respond(422, refusal);
        inertia.respond(500, { message: 'Server error' });
        open();

        await user.click(screen.getByRole('button', { name: 'Give access' }));
        const dialog = await screen.findByRole('dialog');
        const submit = within(dialog).getByRole('button', {
            name: 'Give access',
        });
        await user.click(submit);
        expect(
            await within(dialog).findByText(
                'They can already open this request.',
            ),
        ).toBeInTheDocument();
        await user.click(submit);
        expect(await within(dialog).findByRole('alert')).toBeInTheDocument();
        await user.click(submit);

        await waitFor(() =>
            expect(screen.queryByRole('dialog')).not.toBeInTheDocument(),
        );
        // Everyone there is no person, and the same choice keeps its key.
        expect(inertia.visits.map((visit) => visit.data.user_id)).toEqual([
            null,
            null,
            null,
        ]);
        expect(new Set(inertia.visits.map((visit) => visit.key)).size).toBe(1);
        expect(inertia.reloads).toBe(1);
    });

    it('drops a refusal once another business or person is chosen', async () => {
        const user = userEvent.setup();
        inertia.respond(422, {
            message: 'Refused',
            errors: { participant_workspace_id: ['Refused business.'] },
        });
        inertia.respond(500, { message: 'Server error' });
        open();

        await user.click(screen.getByRole('button', { name: 'Give access' }));
        const dialog = await screen.findByRole('dialog');
        const submit = within(dialog).getByRole('button', {
            name: 'Give access',
        });
        await user.click(submit);
        await within(dialog).findByText('Refused business.');
        await chooseOption(user, 'Business', 'Partner Beta');
        expect(
            within(dialog).queryByText('Refused business.'),
        ).not.toBeInTheDocument();

        await user.click(submit);
        await within(dialog).findByRole('alert');
        await chooseOption(user, 'Who there', 'Boris Example');
        expect(within(dialog).queryByRole('alert')).not.toBeInTheDocument();
    });

    it('removes access only after confirming', async () => {
        const user = userEvent.setup();
        open();

        await user.click(
            screen.getByRole('button', { name: 'Remove Boris Example' }),
        );
        expect(inertia.visits).toHaveLength(0);
        await user.click(await screen.findByRole('button', { name: 'Remove' }));

        await waitFor(() => expect(inertia.reloads).toBe(1));
        expect(inertia.visits[0]).toMatchObject({
            method: 'post',
            url: `${GRANT}/grant-2/revoke`,
        });
    });

    it('finishes a saved change when the page cannot refresh', async () => {
        const user = userEvent.setup();
        inertia.refusesReloads = true;
        open();

        await user.click(screen.getByRole('button', { name: 'Give access' }));
        await user.click(
            within(await screen.findByRole('dialog')).getByRole('button', {
                name: 'Give access',
            }),
        );
        await waitFor(() =>
            expect(screen.queryByRole('dialog')).not.toBeInTheDocument(),
        );

        await user.click(
            screen.getByRole('button', { name: 'Remove Boris Example' }),
        );
        expect(
            screen.getByText(/by name or through their business, keeps that/),
        ).toBeInTheDocument();
        await user.click(await screen.findByRole('button', { name: 'Remove' }));
        await waitFor(() =>
            expect(
                screen.queryByRole('button', { name: 'Remove' }),
            ).not.toBeInTheDocument(),
        );
        expect(screen.queryByRole('alert')).not.toBeInTheDocument();
        expect(inertia.visits).toHaveLength(2);
        expect(inertia.reloads).toBe(2);
    });

    it('offers nothing to change to a member who may only read it', () => {
        open({
            grant_url: null,
            options: [],
            participants: access().participants.map((participant) => ({
                ...participant,
                revoke_url: null,
            })),
        });
        expect(screen.queryByRole('button')).not.toBeInTheDocument();
    });

    it('gives long names somewhere to go', () => {
        const { container } = open({
            participants: [
                {
                    ...access().participants[1]!,
                    workspace_name: LONG,
                    person_name: LONG,
                },
            ],
        });
        expect(horizontalOverflowRisks(container)).toEqual([]);
    });
});
