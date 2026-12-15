import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import {
    AssignRequest,
    assignPayload,
} from '@/components/requests/assign-request';
import { horizontalOverflowRisks } from '@/test/horizontal-overflow';
import { inertia } from '@/test/request-inertia';
import { chooseOption } from '@/test/select';

vi.mock('@inertiajs/react', async () =>
    (await import('@/test/request-inertia')).inertiaModule(),
);

const UPDATE =
    '/api/v1/workspaces/workspace-1/requests/request-147?side=workspace';
const VERSION = 'a'.repeat(64);
const ASSIGNEES = [
    { value: 'member-1', label: 'Sam Operator', description: null },
    { value: 'member-2', label: 'Priya Synthetic', description: null },
];

function renderAssign(
    overrides: { url?: string | null; assignee?: string | null } = {},
) {
    return render(
        <AssignRequest
            url={overrides.url === undefined ? UPDATE : overrides.url}
            reference="REQ-0147"
            version={VERSION}
            assignees={ASSIGNEES}
            assignee={
                overrides.assignee === undefined
                    ? 'member-1'
                    : overrides.assignee
            }
        />,
    );
}

beforeEach(() => {
    inertia.reset();
});

describe('assign a request', () => {
    it('is not offered once the request is finished', () => {
        renderAssign({ url: null });

        expect(
            screen.queryByRole('button', { name: 'Assign' }),
        ).not.toBeInTheDocument();
    });

    it('saves only the assignee, against the version the dialog opened on', async () => {
        const user = userEvent.setup();
        renderAssign();

        await user.click(screen.getByRole('button', { name: 'Assign' }));
        const dialog = await screen.findByRole('dialog', { name: 'Assign' });
        const select = within(dialog).getByRole('combobox', {
            name: 'Assignee',
        });
        expect(select).toHaveTextContent('Sam Operator');
        expect(
            within(dialog).getByRole('button', { name: 'Save assignee' }),
        ).toBeDisabled();

        await chooseOption(user, 'Assignee', 'Priya Synthetic');
        expect(select).toHaveTextContent('Priya Synthetic');
        await user.click(
            within(dialog).getByRole('button', { name: 'Save assignee' }),
        );

        await waitFor(() => expect(inertia.reloads).toBe(1));
        expect(inertia.visits).toEqual([
            expect.objectContaining({
                method: 'patch',
                url: UPDATE,
                key: expect.any(String),
                data: { assignee: 'member-2', expected_version: VERSION },
            }),
        ]);
        await waitFor(() =>
            expect(screen.queryByRole('dialog')).not.toBeInTheDocument(),
        );
    });

    it('takes a request off everyone with Nobody', async () => {
        const user = userEvent.setup();
        renderAssign();

        await user.click(screen.getByRole('button', { name: 'Assign' }));
        await screen.findByRole('dialog', { name: 'Assign' });
        await chooseOption(user, 'Assignee', 'Nobody');
        await user.click(screen.getByRole('button', { name: 'Save assignee' }));

        await waitFor(() => expect(inertia.visits).toHaveLength(1));
        expect(inertia.visits[0]?.data).toEqual({
            assignee: null,
            expected_version: VERSION,
        });
    });

    it('starts from Nobody when no one holds it', async () => {
        const user = userEvent.setup();
        renderAssign({ assignee: null });

        await user.click(screen.getByRole('button', { name: 'Assign' }));
        const dialog = await screen.findByRole('dialog', { name: 'Assign' });

        expect(
            within(dialog).getByRole('combobox', { name: 'Assignee' }),
        ).toHaveTextContent('Nobody');
    });

    it('says when the request changed since the dialog opened, and stays open', async () => {
        const user = userEvent.setup();
        inertia.respond(409, {
            message: 'This request changed since you opened it.',
            errors: {
                expected_version: [
                    'This request changed since you opened it. Reload to see the change.',
                ],
            },
        });
        renderAssign();

        await user.click(screen.getByRole('button', { name: 'Assign' }));
        const dialog = await screen.findByRole('dialog', { name: 'Assign' });
        await chooseOption(user, 'Assignee', 'Priya Synthetic');
        await user.click(
            within(dialog).getByRole('button', { name: 'Save assignee' }),
        );

        expect(await within(dialog).findByRole('alert')).toHaveTextContent(
            'This request changed since you opened it. Reload to see the change.',
        );
        expect(inertia.reloads).toBe(0);
        expect(
            screen.getByRole('dialog', { name: 'Assign' }),
        ).toBeInTheDocument();
    });

    it('names a refused assignee on its field', async () => {
        const user = userEvent.setup();
        inertia.respond(422, {
            message: 'Choose someone on the team who works with this client.',
            errors: {
                assignee: [
                    'Choose someone on the team who works with this client.',
                ],
            },
        });
        renderAssign();

        await user.click(screen.getByRole('button', { name: 'Assign' }));
        const dialog = await screen.findByRole('dialog', { name: 'Assign' });
        await chooseOption(user, 'Assignee', 'Priya Synthetic');
        await user.click(
            within(dialog).getByRole('button', { name: 'Save assignee' }),
        );

        await waitFor(() =>
            expect(
                within(dialog).getByRole('combobox', { name: 'Assignee' }),
            ).toHaveAttribute('aria-invalid', 'true'),
        );
        expect(
            within(dialog).getByText(
                'Choose someone on the team who works with this client.',
            ),
        ).toBeInTheDocument();
    });

    it('builds the update body', () => {
        expect(assignPayload('member-2', VERSION)).toEqual({
            assignee: 'member-2',
            expected_version: VERSION,
        });
        expect(assignPayload('', VERSION)).toEqual({
            assignee: null,
            expected_version: VERSION,
        });
    });

    it('keeps unbroken names inside the dialog', async () => {
        const user = userEvent.setup();
        const name = `Priya${'Unbroken'.repeat(12)}`;
        render(
            <AssignRequest
                url={UPDATE}
                reference={`REQ-${'9'.repeat(60)}`}
                version={VERSION}
                assignees={[
                    { value: 'member-2', label: name, description: null },
                ]}
                assignee="member-2"
            />,
        );

        await user.click(screen.getByRole('button', { name: 'Assign' }));
        const dialog = await screen.findByRole('dialog', { name: 'Assign' });

        expect(within(dialog).getByRole('combobox')).toHaveTextContent(name);
        expect(horizontalOverflowRisks(dialog)).toEqual([]);
    });
});
