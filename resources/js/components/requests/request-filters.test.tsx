import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import {
    filterUrl,
    RequestFilters,
} from '@/components/requests/request-filters';
import { horizontalOverflowRisks } from '@/test/horizontal-overflow';
import { UNBROKEN_CLIENT } from '@/test/request-fixtures';
import { inertia } from '@/test/request-inertia';
import { chooseOption } from '@/test/select';
import type {
    RequestInboxFilterField,
    RequestInboxFilters,
} from '@/types/requests';

vi.mock('@inertiajs/react', async () =>
    (await import('@/test/request-inertia')).inertiaModule(),
);

const BASE = '/workspaces/workspace-1/requests';

function field(
    key: RequestInboxFilterField['key'],
    label: string,
    options: [string, string][],
    value = '',
): RequestInboxFilterField {
    return {
        key,
        label,
        value,
        options: options.map(([optionValue, optionLabel]) => ({
            value: optionValue,
            label: optionLabel,
            url:
                optionValue === ''
                    ? BASE
                    : `${BASE}?${key}=${encodeURIComponent(optionValue)}`,
        })),
    };
}

function filters(
    overrides: Partial<RequestInboxFilters> = {},
    client = 'Synthetic Robotics',
): RequestInboxFilters {
    return {
        fields: [
            field('client', 'Client', [
                ['', 'All clients'],
                ['company-1', client],
            ]),
            field(
                'kind',
                'Type',
                [
                    ['', 'Any type'],
                    ['feature', 'New feature'],
                    ['support', 'Bug / support'],
                ],
                'feature',
            ),
            field('assignee', 'Assignee', [
                ['', 'Anyone'],
                ['unassigned', 'Unassigned'],
                ['member-1', 'Sam Operator'],
            ]),
            field('priority', 'Priority', [
                ['', 'Any priority'],
                ['urgent', 'Urgent'],
            ]),
        ],
        clear_url: BASE,
        ...overrides,
    };
}

beforeEach(() => {
    inertia.reset();
});

describe('request inbox filters', () => {
    it('shows each filter by its label with the current choice in words', () => {
        render(<RequestFilters filters={filters()} />);

        expect(
            screen.getByRole('group', { name: 'Filter requests by' }),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('combobox', { name: 'Client' }),
        ).toHaveTextContent('All clients');
        expect(
            screen.getByRole('combobox', { name: 'Type' }),
        ).toHaveTextContent('New feature');
        expect(
            screen.getByRole('combobox', { name: 'Assignee' }),
        ).toHaveTextContent('Anyone');
        expect(
            screen.getByRole('combobox', { name: 'Priority' }),
        ).toHaveTextContent('Any priority');
        expect(
            screen.getByRole('link', { name: 'Clear filters' }),
        ).toHaveAttribute('href', BASE);
    });

    it('goes to the URL the server sent for the option chosen', async () => {
        const user = userEvent.setup();
        render(<RequestFilters filters={filters()} />);

        await chooseOption(user, 'Assignee', 'Unassigned');

        expect(inertia.navigations).toEqual([`${BASE}?assignee=unassigned`]);
    });

    it('offers no clear link while nothing is filtered, and no client filter on one client', () => {
        const all = filters();
        render(
            <RequestFilters
                filters={{
                    fields: all.fields.filter((item) => item.key !== 'client'),
                    clear_url: null,
                }}
            />,
        );

        expect(
            screen.queryByRole('combobox', { name: 'Client' }),
        ).not.toBeInTheDocument();
        expect(
            screen.queryByRole('link', { name: 'Clear filters' }),
        ).not.toBeInTheDocument();
    });

    it('draws nothing without fields', () => {
        const { container } = render(
            <RequestFilters filters={{ fields: [], clear_url: null }} />,
        );

        expect(container).toBeEmptyDOMElement();
    });

    it('finds the URL for a choice, and none for the current one or a stranger', () => {
        const kind = filters().fields[1]!;

        expect(filterUrl(kind, 'support')).toBe(`${BASE}?kind=support`);
        expect(filterUrl(kind, '')).toBe(BASE);
        expect(filterUrl(kind, 'feature')).toBeNull();
        expect(filterUrl(kind, 'nonsense')).toBeNull();
    });

    it('keeps an unbroken client name inside the window', () => {
        const chosen = filters({}, UNBROKEN_CLIENT);
        chosen.fields[0] = { ...chosen.fields[0]!, value: 'company-1' };
        const { container } = render(<RequestFilters filters={chosen} />);

        expect(
            screen.getByRole('combobox', { name: 'Client' }),
        ).toHaveTextContent(UNBROKEN_CLIENT);
        expect(horizontalOverflowRisks(container)).toEqual([]);
    });
});
