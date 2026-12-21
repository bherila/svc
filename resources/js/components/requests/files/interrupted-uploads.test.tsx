import { act, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { InterruptedUploads } from '@/components/requests/files/interrupted-uploads';
import { resetRequestUploads } from '@/components/requests/files/upload-store';
import type { UploadTarget } from '@/components/requests/files/upload-store';
import { refreshPageProps } from '@/lib/refresh-page-props';
import { horizontalOverflowRisks } from '@/test/horizontal-overflow';
import type {
    InterruptedUpload,
    InterruptedUploadsProps,
} from '@/types/request-files';

vi.mock('@/lib/refresh-page-props', () => ({
    refreshPageProps: vi.fn(() => Promise.resolve()),
}));

const LONG = `Synthetic${'Unbroken'.repeat(30)}`;
const BASE = '/api/v1/workspaces/w/requests/r';

const target: UploadTarget = {
    requestId: 'r',
    label: 'REQ-0001',
    declareUrl: `${BASE}/uploads`,
    completeBatchUrl: `${BASE}/uploads/complete`,
    resumeUrl: `${BASE}/uploads/resume`,
    limits: {
        max_file_bytes: 10_000,
        max_files_per_declaration: 1000,
        max_files_per_completion: 100,
        api_calls_per_minute: 30,
        transfers_per_minute: 450,
    },
};

function upload(
    id: string,
    relativePath: string,
    overrides: Partial<InterruptedUpload> = {},
): InterruptedUpload {
    return {
        id,
        batch_id: `batch-${id}`,
        root_name: null,
        comment_id: null,
        relative_path: relativePath,
        name: relativePath.split('/').pop()!,
        bytes: 3,
        sha256: null,
        in_parts: true,
        resumable_until: '2026-12-22T12:00:00Z',
        abort_url: `${BASE}/uploads/${id}/abort`,
        ...overrides,
    };
}

function listing(...uploads: InterruptedUpload[]): InterruptedUploadsProps {
    return { uploads, unlisted_count: 0 };
}

function file(name: string, bytes = 3, folder?: string): File {
    const picked = new File([new Uint8Array(bytes)], name);

    if (folder !== undefined) {
        Object.defineProperty(picked, 'webkitRelativePath', {
            value: `${folder}/${name}`,
        });
    }

    return picked;
}

let held: Set<string>;
let fetchMock: ReturnType<typeof vi.fn>;

/** SVC's own answers: every abort is accepted, and nothing else is ever answered. */
function uploader() {
    fetchMock = vi.fn((url: string) =>
        url.endsWith('/abort')
            ? Promise.resolve(
                  new Response(JSON.stringify({ data: {} }), { status: 200 }),
              )
            : new Promise<Response>(() => undefined),
    );

    return resetRequestUploads({
        fetch: fetchMock as unknown as typeof fetch,
        createXhr: () => {
            throw new Error('No transfer expected');
        },
        now: () => Date.parse('2026-12-21T12:00:00Z'),
        random: () => 0.5,
        setTimeout: (callback) => window.setTimeout(callback, 0),
        newKey: () => 'key-synthetic',
        checkFile: () => Promise.reject(new Error('No check expected')),
        locks: {
            acquire: () => Promise.resolve(() => {}),
            held: () => Promise.resolve(new Set(held)),
        },
    });
}

const calls = () => fetchMock.mock.calls.map(([url]) => url as string);

beforeEach(() => {
    held = new Set();
    uploader();
    vi.mocked(refreshPageProps).mockClear();
});

afterEach(() => resetRequestUploads());

describe('unfinished uploads', () => {
    it('shows nothing when there are none', () => {
        const { container, rerender } = render(
            <InterruptedUploads target={target} interrupted={null} />,
        );
        expect(container).toBeEmptyDOMElement();
        rerender(
            <InterruptedUploads target={target} interrupted={listing()} />,
        );
        expect(container).toBeEmptyDOMElement();
    });

    it('lists each with what resuming will do, however long its name, and covers uploads from elsewhere', async () => {
        const { container } = render(
            <InterruptedUploads
                target={target}
                interrupted={{
                    uploads: [
                        upload('1', `${LONG}/${LONG}.mov`),
                        upload('2', 'small.txt', { in_parts: false }),
                        upload('3', `${LONG}/a.txt`, {
                            batch_id: 'b',
                            root_name: LONG,
                        }),
                        upload('4', `${LONG}/b.txt`, {
                            batch_id: 'b',
                            root_name: LONG,
                        }),
                    ],
                    unlisted_count: 2,
                }}
            />,
        );
        const region = screen.getByRole('region', {
            name: 'Unfinished uploads',
        });

        expect(region).toHaveTextContent('carries on from what was sent');
        expect(region).toHaveTextContent('sent again from the start');
        expect(region).toHaveTextContent('2 files more will be listed');
        expect(region).toHaveTextContent('another device or an agent');
        await userEvent.click(
            within(region).getByRole('button', { name: /2 files/ }),
        );
        expect(within(region).getByText(`${LONG}/b.txt`)).toBeVisible();
        expect(horizontalOverflowRisks(container)).toEqual([]);
    });

    it('takes up the file its row asked for, and stops offering it', async () => {
        render(
            <InterruptedUploads
                target={target}
                interrupted={listing(
                    upload('1', 'video.mov'),
                    upload('2', 'other.mov'),
                )}
            />,
        );
        await userEvent.click(
            screen.getByRole('button', { name: 'Resume video.mov' }),
        );
        await userEvent.upload(
            screen.getByTestId('resume-one'),
            file('video.mov'),
        );

        await waitFor(() => expect(calls()).toEqual([target.resumeUrl]));
        expect(JSON.parse(fetchMock.mock.calls[0][1].body as string)).toEqual({
            files: ['1'],
        });
        expect(
            screen.queryByRole('button', { name: 'Resume video.mov' }),
        ).toBeNull();
        expect(
            screen.getByRole('button', { name: 'Resume other.mov' }),
        ).toBeVisible();
    });

    it('refuses another file before asking anything of anyone, and goes on offering', async () => {
        render(
            <InterruptedUploads
                target={target}
                interrupted={listing(upload('1', 'video.mov'))}
            />,
        );
        await userEvent.click(
            screen.getByRole('button', { name: 'Resume video.mov' }),
        );
        await userEvent.upload(
            screen.getByTestId('resume-one'),
            file('video.mov', 4),
        );

        expect(await screen.findByRole('status')).toHaveTextContent(
            'video.mov: This file is 4 bytes',
        );
        expect(calls()).toEqual([]);
        expect(
            screen.getByRole('button', { name: 'Resume video.mov' }),
        ).toBeVisible();
    });

    it('resumes a whole folder at once, leaving out what is not among them', async () => {
        render(
            <InterruptedUploads
                target={target}
                interrupted={listing(
                    upload('1', 'site/a.txt', {
                        batch_id: 'b',
                        root_name: 'site',
                    }),
                    upload('2', 'site/b.txt', {
                        batch_id: 'b',
                        root_name: 'site',
                    }),
                    upload('3', 'site/c.txt', {
                        batch_id: 'b',
                        root_name: 'site',
                    }),
                )}
            />,
        );
        await userEvent.upload(screen.getByTestId('resume-folder'), [
            file('a.txt', 3, 'site'),
            file('b.txt', 3, 'site'),
            file('c.txt', 9, 'site'),
            file('new.txt', 3, 'site'),
        ]);

        await waitFor(() => expect(calls()).toEqual([target.resumeUrl]));
        expect(JSON.parse(fetchMock.mock.calls[0][1].body as string)).toEqual({
            files: ['1', '2'],
        });
        expect(screen.getByText(/1 file left out/)).toBeVisible();
        expect(screen.getByText(/site\/c\.txt: This file is/)).toBeVisible();
        expect(
            screen.getByRole('button', { name: 'Resume site/c.txt' }),
        ).toBeVisible();
    });

    it('discards only once that is confirmed', async () => {
        render(
            <InterruptedUploads
                target={target}
                interrupted={listing(upload('1', 'video.mov'))}
            />,
        );
        const discard = () =>
            userEvent.click(
                screen.getByRole('button', { name: 'Discard video.mov' }),
            );
        await discard();
        const dialog = await screen.findByRole('alertdialog');
        expect(dialog).toHaveTextContent('Your own copy is not touched');
        await userEvent.click(
            within(dialog).getByRole('button', { name: 'Keep' }),
        );
        expect(calls()).toEqual([]);

        await discard();
        await userEvent.click(
            within(await screen.findByRole('alertdialog')).getByRole('button', {
                name: 'Discard',
            }),
        );

        await waitFor(() =>
            expect(calls()).toEqual([`${BASE}/uploads/1/abort`]),
        );
        await waitFor(() =>
            expect(
                screen.queryByRole('region', { name: 'Unfinished uploads' }),
            ).toBeNull(),
        );
    });

    it('shows one another tab is sending without offering it, until that tab lets go', async () => {
        held = new Set(['1']);
        render(
            <InterruptedUploads
                target={target}
                interrupted={listing(upload('1', 'video.mov'))}
            />,
        );

        expect(
            await screen.findByText('Uploading in another tab'),
        ).toBeVisible();
        expect(
            screen.queryByRole('button', { name: 'Resume video.mov' }),
        ).toBeNull();

        held.clear();
        act(() => {
            window.dispatchEvent(new Event('focus'));
        });
        expect(
            await screen.findByRole('button', { name: 'Resume video.mov' }),
        ).toBeVisible();
    });

    it('asks for the next ones once every listed one is dealt with', async () => {
        render(
            <InterruptedUploads
                target={target}
                interrupted={{
                    uploads: [upload('1', 'video.mov')],
                    unlisted_count: 4,
                }}
            />,
        );
        expect(refreshPageProps).not.toHaveBeenCalled();
        await userEvent.click(
            screen.getByRole('button', { name: 'Discard video.mov' }),
        );
        await userEvent.click(
            within(await screen.findByRole('alertdialog')).getByRole('button', {
                name: 'Discard',
            }),
        );

        await waitFor(() =>
            expect(refreshPageProps).toHaveBeenCalledWith({
                only: ['interrupted_uploads'],
            }),
        );
        expect(refreshPageProps).toHaveBeenCalledOnce();
    });
});
