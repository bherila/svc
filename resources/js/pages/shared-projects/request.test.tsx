import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { SharedRequestList } from '@/components/shared-projects/shared-request-list';
import SharedRequestShow from '@/pages/shared-projects/request';
import { horizontalOverflowRisks } from '@/test/horizontal-overflow';
import { comment } from '@/test/request-fixtures';
import { inertia } from '@/test/request-inertia';
import type {
    SharedRequestShowProps,
    SharedRequestSummary,
} from '@/types/shared-projects';

vi.mock('@inertiajs/react', async () =>
    (await import('@/test/request-inertia')).inertiaModule(),
);

const COMMENTS =
    '/api/v1/workspaces/w/shared-projects/p/requests/request-147/comments';
const LONG = 'Unbroken'.repeat(14);

function summary(
    overrides: Partial<SharedRequestSummary> = {},
): SharedRequestSummary {
    return {
        id: 'request-147',
        reference: 'REQ-0147',
        title: 'Synthetic partner sign-in',
        kind_label: 'Feature',
        status: 'in_progress',
        status_label: 'In progress',
        priority_label: 'Normal',
        project: { id: 'project-1', name: 'Synthetic Shared Project' },
        host_workspace_name: 'Host Studio',
        requested_by_name: 'Dana Synthetic',
        comment_count: 1,
        needed_by: '2027-02-01',
        submitted_at: '2026-12-20T10:00:00Z',
        updated_at: '2026-12-24T10:00:00Z',
        web_url: '/workspaces/w/shared-projects/p/requests/request-147',
        ...overrides,
    };
}

function props(
    overrides: Partial<SharedRequestShowProps> = {},
    request: Partial<SharedRequestShowProps['request']> = {},
): SharedRequestShowProps {
    return {
        request: {
            ...summary(),
            body: 'Partners should sign in with their own provider.',
            can_comment: true,
            comments_truncated: false,
            ...request,
        },
        timeline: [
            comment({
                id: 'comment-client',
                author_name: 'Dana Synthetic',
                author_side: 'client',
                body: 'Any update on this?',
            }),
            comment({
                id: 'comment-sub',
                author_name: 'Ana Example',
                author_workspace_name: 'Partner Alpha',
                body: 'Drawings are attached.',
            }),
        ],
        comment_url: COMMENTS,
        body_max: 20_000,
        files: null,
        interrupted_uploads: null,
        project_url: '/workspaces/w/shared-projects/p',
        ...overrides,
    };
}

beforeEach(() => inertia.reset());

describe('a request opened to a subcontractor', () => {
    it('shows what was asked, who said what, and the way back to the project', () => {
        render(<SharedRequestShow {...props()} />);

        expect(
            screen.getByRole('heading', { name: 'Synthetic partner sign-in' }),
        ).toBeInTheDocument();
        expect(
            screen.getByText(
                'Partners should sign in with their own provider.',
            ),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('link', { name: 'Synthetic Shared Project' }),
        ).toHaveAttribute('href', '/workspaces/w/shared-projects/p');
        const own = screen
            .getByText('Drawings are attached.')
            .closest('article');
        expect(within(own!).getByText(/Partner Alpha/)).toBeInTheDocument();
        const client = screen
            .getByText('Any update on this?')
            .closest('article');
        expect(within(client!).getByText(/Client/)).toBeInTheDocument();

        // Nothing the host keeps to itself has a place on this page.
        for (const word of [/budget/i, /proposal/i, /internal/i]) {
            expect(screen.queryByText(word)).not.toBeInTheDocument();
        }
    });

    it('replies through its own door', async () => {
        const user = userEvent.setup();
        render(<SharedRequestShow {...props()} />);

        expect(
            screen.getByText(
                'The client and Host Studio read your replies and files.',
            ),
        ).toBeInTheDocument();
        await user.type(
            screen.getByPlaceholderText('Reply to the client…'),
            'On it',
        );
        await user.click(screen.getByRole('button', { name: /send|reply/i }));

        await waitFor(() => expect(inertia.visits).toHaveLength(1));
        expect(inertia.visits[0]).toMatchObject({
            url: COMMENTS,
            data: { body: 'On it' },
        });
        await waitFor(() => expect(inertia.reloads).toBe(1));
    });

    it('closes the conversation of a finished request', () => {
        render(<SharedRequestShow {...props({ comment_url: null })} />);

        expect(
            screen.getByText(
                'This request is finished, so its conversation is closed.',
            ),
        ).toBeInTheDocument();
        expect(screen.queryByRole('textbox')).not.toBeInTheDocument();
    });

    it('says when older comments are left out', () => {
        render(
            <SharedRequestShow {...props({}, { comments_truncated: true })} />,
        );
        expect(
            screen.getByText('Only the newest 2 comments are shown.'),
        ).toBeInTheDocument();
    });

    it('gives unbroken names and titles somewhere to go', () => {
        const { container } = render(
            <SharedRequestShow
                {...props(
                    {},
                    {
                        title: LONG,
                        body: LONG,
                        host_workspace_name: LONG,
                        requested_by_name: LONG,
                        project: { id: 'p', name: LONG },
                    },
                )}
            />,
        );
        expect(horizontalOverflowRisks(container)).toEqual([]);
    });
});

describe('the requests of a shared project', () => {
    it('links each to its own page with what matters about it', () => {
        render(
            <SharedRequestList
                requests={[
                    summary(),
                    summary({
                        id: 'request-148',
                        reference: 'REQ-0148',
                        title: 'Second',
                        needed_by: null,
                        comment_count: 2,
                    }),
                    summary({
                        id: 'request-149',
                        title: 'Third',
                        comment_count: 0,
                    }),
                ]}
                olderUrl={null}
                newestUrl={null}
            />,
        );
        const [first, second, third] = screen.getAllByRole('listitem');
        expect(within(first!).getByRole('link')).toHaveAttribute(
            'href',
            '/workspaces/w/shared-projects/p/requests/request-147',
        );
        expect(first).toHaveTextContent(/needed by .*2027.* 1 comment$/);
        expect(second).toHaveTextContent(/2 comments$/);
        expect(second).not.toHaveTextContent('needed by');
        expect(third).not.toHaveTextContent('comment');
        expect(
            screen.queryByRole('navigation', { name: 'Client request pages' }),
        ).not.toBeInTheDocument();
    });

    it('leads to the older ones and back to the newest', () => {
        const { rerender } = render(
            <SharedRequestList
                requests={[summary()]}
                olderUrl="/p?requests_before=2"
                newestUrl={null}
            />,
        );
        expect(
            screen.getByRole('link', { name: 'Older requests' }),
        ).toHaveAttribute('href', '/p?requests_before=2');
        expect(
            screen.queryByRole('link', { name: 'Newest requests' }),
        ).not.toBeInTheDocument();

        rerender(
            <SharedRequestList requests={[]} olderUrl={null} newestUrl="/p" />,
        );
        expect(
            screen.getByRole('link', { name: 'Newest requests' }),
        ).toHaveAttribute('href', '/p');
        expect(
            screen.queryByRole('link', { name: 'Older requests' }),
        ).not.toBeInTheDocument();
    });
});
