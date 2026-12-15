import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { copyMessage, OpenInAgent } from '@/components/requests/open-in-agent';
import { horizontalOverflowRisks } from '@/test/horizontal-overflow';
import type { RequestAgentHandoff } from '@/types/requests';

vi.mock('@inertiajs/react', async () =>
    (await import('@/test/request-inertia')).inertiaModule(),
);

const AGENT: RequestAgentHandoff = {
    reference: 'REQ-0147',
    suggestion: 'Get request REQ-0147 from SVC and download its files',
    setup_url: '/workspaces/workspace-1/mcp',
};

function clipboard(writeText: (text: string) => Promise<void>) {
    Object.defineProperty(navigator, 'clipboard', {
        configurable: true,
        value: { writeText },
    });
}

afterEach(() => {
    Object.defineProperty(navigator, 'clipboard', {
        configurable: true,
        value: undefined,
    });
});

describe('open in an agent', () => {
    it('draws nothing while SVC serves no MCP', () => {
        const { container } = render(<OpenInAgent agent={null} />);

        expect(container).toBeEmptyDOMElement();
    });

    it('shows the reference, what to ask, and where to connect an agent', () => {
        render(<OpenInAgent agent={AGENT} />);

        expect(
            screen.getByRole('heading', { name: 'Open in an agent' }),
        ).toBeInTheDocument();
        expect(screen.getByText('REQ-0147')).toBeInTheDocument();
        expect(
            screen.getByText(
                'Ask your agent: “Get request REQ-0147 from SVC and download its files.”',
            ),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('link', { name: 'Connect an agent to SVC' }),
        ).toHaveAttribute('href', '/workspaces/workspace-1/mcp');
    });

    it('copies the reference and says so', async () => {
        const user = userEvent.setup();
        const writeText = vi.fn(async () => undefined);
        clipboard(writeText);
        render(<OpenInAgent agent={AGENT} />);

        await user.click(screen.getByRole('button', { name: 'Copy REQ-0147' }));

        expect(writeText).toHaveBeenCalledWith('REQ-0147');
        await waitFor(() =>
            expect(screen.getByRole('status')).toHaveTextContent('Copied'),
        );
    });

    it('asks the reader to select the reference when the browser refuses', async () => {
        const user = userEvent.setup();
        clipboard(async () => {
            throw new Error('denied');
        });
        render(<OpenInAgent agent={AGENT} />);

        await user.click(screen.getByRole('button', { name: 'Copy REQ-0147' }));

        await waitFor(() =>
            expect(screen.getByRole('status')).toHaveTextContent(
                'Could not copy; select the reference instead',
            ),
        );
    });

    it('asks the same when there is no clipboard at all', async () => {
        const user = userEvent.setup();
        // user-event installs a clipboard of its own; take it away again.
        Object.defineProperty(navigator, 'clipboard', {
            configurable: true,
            value: undefined,
        });
        render(<OpenInAgent agent={AGENT} />);

        await user.click(screen.getByRole('button', { name: 'Copy REQ-0147' }));

        expect(screen.getByRole('status')).toHaveTextContent(
            'Could not copy; select the reference instead',
        );
    });

    it('words each copy state', () => {
        expect(copyMessage('idle')).toBe('');
        expect(copyMessage('copied')).toBe('Copied');
        expect(copyMessage('failed')).toBe(
            'Could not copy; select the reference instead',
        );
    });

    it('keeps an unbroken reference and suggestion inside the window', () => {
        const reference = `REQ-${'9'.repeat(80)}`;
        const { container } = render(
            <OpenInAgent
                agent={{
                    reference,
                    suggestion: `Get request ${reference} from SVC and download its files`,
                    setup_url: `/portal/${'company'.repeat(20)}/mcp`,
                }}
            />,
        );

        expect(screen.getByText(reference)).toBeInTheDocument();
        expect(horizontalOverflowRisks(container)).toEqual([]);
    });
});
