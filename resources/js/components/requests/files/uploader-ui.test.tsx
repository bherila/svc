import { act, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { AttachmentPicker } from '@/components/requests/files/attachment-picker';
import { CommentAttachments } from '@/components/requests/files/comment-attachments';
import { queueForNewRequest } from '@/components/requests/files/new-request-uploads';
import { RequestFilesPanel } from '@/components/requests/files/request-files-panel';
import type { PickedFile } from '@/components/requests/files/upload-plan';
import {
    requestUploads,
    resetRequestUploads,
} from '@/components/requests/files/upload-store';
import type {
    UploadTarget,
    UploadView,
} from '@/components/requests/files/upload-store';
import {
    UploadTray,
    uploadSummary,
} from '@/components/requests/files/upload-tray';
import { RequestComposer } from '@/components/requests/request-composer';
import { horizontalOverflowRisks } from '@/test/horizontal-overflow';
import type {
    RequestFileUploadCapability,
    RequestFilesPanelProps,
} from '@/types/request-files';

const LONG = `Synthetic${'Unbroken'.repeat(30)}`;
const BASE = '/api/v1/workspaces/w/requests/r';

const capability: RequestFileUploadCapability = {
    declare_url: `${BASE}/uploads`,
    complete_batch_url: `${BASE}/uploads/complete`,
    resume_url: `${BASE}/uploads/resume`,
    max_file_bytes: 100,
    max_files_per_declaration: 1000,
    max_files_per_completion: 100,
    api_calls_per_minute: 30,
    transfers_per_minute: 450,
};

const target: UploadTarget = {
    requestId: 'r',
    label: 'REQ-0001',
    declareUrl: capability.declare_url,
    completeBatchUrl: capability.complete_batch_url,
    resumeUrl: capability.resume_url,
    limits: capability,
};

function picked(relativePath: string, bytes = 10): PickedFile {
    return {
        file: new File([new Uint8Array(bytes)], relativePath.split('/').pop()!),
        relativePath,
    };
}

/** An uploader whose API never answers: files stay where they are put. */
function quietUploader() {
    const fetchMock = vi.fn(() => new Promise<Response>(() => undefined));

    return {
        fetchMock,
        engine: resetRequestUploads({
            fetch: fetchMock as unknown as typeof fetch,
            createXhr: () => {
                throw new Error('No transfer expected');
            },
            now: () => Date.parse('2026-12-15T12:00:00Z'),
            random: () => 0.5,
            setTimeout: () => 0,
            newKey: () => 'key-synthetic',
            checkFile: () => Promise.reject(new Error('No check expected')),
            locks: null,
        }),
    };
}

beforeEach(() => {
    quietUploader();
});

afterEach(() => {
    resetRequestUploads();
    vi.unstubAllGlobals();
});

function view(overrides: Partial<UploadView>): UploadView {
    return {
        id: 'u',
        requestId: 'r',
        requestLabel: 'REQ-0001',
        name: 'a.txt',
        relativePath: 'a.txt',
        bytes: 100,
        loaded: 0,
        percent: 0,
        state: 'queued',
        error: null,
        canPause: true,
        canResume: false,
        canRetry: false,
        canCancel: true,
        ...overrides,
    };
}

describe('uploadSummary', () => {
    it('counts what is going, paused, failed and done', () => {
        expect(
            uploadSummary([
                view({ state: 'uploading', bytes: 1000, loaded: 250 }),
                view({ state: 'queued', bytes: 1000, loaded: 0 }),
                view({ state: 'paused' }),
                view({ state: 'failed' }),
                view({ state: 'failed' }),
                view({ state: 'done' }),
            ]),
        ).toBe(
            'Uploading 2 files (12% of 2.0 KB) · 1 paused · 2 failed · 1 uploaded',
        );
        expect(uploadSummary([view({ state: 'canceled' })])).toBe(
            'Uploads canceled',
        );
    });
});

describe('upload tray', () => {
    it('renders nothing without uploads', () => {
        const { container } = render(<UploadTray />);
        expect(container).toBeEmptyDOMElement();
    });

    it('lists every upload with its state and controls, without widening the page', () => {
        const engine = requestUploads();
        act(() => {
            engine.add(target, [picked(`${LONG}/${LONG}.pdf`)]);
            engine.awaitRequest('other', LONG, [picked('waiting.txt')], null);
            engine.attach('other', null);
        });
        render(<UploadTray />);

        const tray = screen.getByRole('region', { name: 'Uploads' });
        expect(within(tray).getByRole('status')).toHaveTextContent(
            'Uploading 1 file (0% of 10 B) · 1 failed',
        );
        expect(within(tray).getByText(`${LONG}/${LONG}.pdf`)).toBeVisible();
        expect(
            within(tray).getByText('Files cannot be added to this request.'),
        ).toBeVisible();
        expect(
            within(tray).getByRole('button', {
                name: `Pause ${LONG}/${LONG}.pdf`,
            }),
        ).toBeVisible();
        expect(
            within(tray).getByRole('button', {
                name: `Cancel ${LONG}/${LONG}.pdf`,
            }),
        ).toBeVisible();
        // A file whose request cannot take it offers no retry.
        expect(
            within(tray).queryByRole('button', { name: /Retry/ }),
        ).toBeNull();
        expect(
            within(tray).getByRole('region', { name: 'Files being uploaded' }),
        ).toHaveAttribute('tabindex', '0');
        expect(horizontalOverflowRisks(document.body)).toEqual([]);
    });

    it('pauses, resumes and clears through the engine', async () => {
        const user = userEvent.setup();
        const engine = requestUploads();
        act(() => engine.add(target, [picked('a.txt')]));
        render(<UploadTray />);

        await user.click(screen.getByRole('button', { name: 'Pause all' }));
        expect(engine.getSnapshot()[0].state).toBe('paused');
        expect(screen.getByRole('status')).toHaveTextContent('1 paused');

        await user.click(screen.getByRole('button', { name: 'Resume a.txt' }));
        expect(engine.getSnapshot()[0].state).toBe('queued');

        await user.click(screen.getByRole('button', { name: 'Cancel a.txt' }));
        expect(engine.getSnapshot()[0].state).toBe('canceled');
        await user.click(
            screen.getByRole('button', { name: 'Clear finished' }),
        );
        expect(engine.getSnapshot()).toEqual([]);
        expect(screen.queryByRole('region', { name: 'Uploads' })).toBeNull();
    });
});

describe('attachment picker', () => {
    it('adds chosen files, refuses what is too large or chosen twice, and takes files back', async () => {
        const user = userEvent.setup({ applyAccept: false });
        const onChange = vi.fn();
        const { rerender } = render(
            <AttachmentPicker
                maxFileBytes={100}
                value={[]}
                onChange={onChange}
            />,
        );

        await user.upload(screen.getByTestId('choose-files'), [
            new File([new Uint8Array(10)], `${LONG}.txt`),
            new File([new Uint8Array(101)], 'huge.bin'),
        ]);
        const chosen = onChange.mock.calls[0][0] as PickedFile[];
        expect(chosen.map((entry) => entry.relativePath)).toEqual([
            `${LONG}.txt`,
        ]);
        expect(screen.getByRole('status')).toHaveTextContent(
            '1 file left out:huge.bin: Larger than a request file may be.',
        );

        rerender(
            <AttachmentPicker
                maxFileBytes={100}
                value={chosen}
                onChange={onChange}
            />,
        );
        expect(screen.getByText('Files: 1 file · 10 B')).toBeVisible();
        expect(horizontalOverflowRisks(document.body)).toEqual([]);

        await user.upload(screen.getByTestId('choose-files'), [
            new File([new Uint8Array(10)], `${LONG}.txt`),
        ]);
        expect(screen.getByRole('status')).toHaveTextContent('Already chosen.');

        await user.click(
            screen.getByRole('button', { name: `Remove ${LONG}.txt` }),
        );
        expect(onChange).toHaveBeenLastCalledWith([]);
    });

    it('marks the folder input as a directory picker', () => {
        render(
            <AttachmentPicker
                maxFileBytes={100}
                value={[]}
                onChange={vi.fn()}
            />,
        );
        expect(screen.getByTestId('choose-folder')).toHaveAttribute(
            'webkitdirectory',
        );
        expect(
            screen.getByRole('button', { name: 'Choose a folder' }),
        ).toBeVisible();
    });
});

describe('files panel uploads', () => {
    const panel: RequestFilesPanelProps = {
        files: [],
        file_count: 0,
        total_bytes: 0,
        unlisted_count: 0,
        download_urls_url: `${BASE}/files/download-urls`,
        url_minutes: 15,
        upload: capability,
    };

    it('offers Add files when the viewer may upload, and sends what is chosen', async () => {
        const user = userEvent.setup({ applyAccept: false });
        const { fetchMock } = quietUploader();
        render(
            <RequestFilesPanel
                panel={panel}
                requestId="r"
                requestLabel="REQ-0001"
            />,
        );

        await user.upload(screen.getByTestId('choose-files'), [
            new File([new Uint8Array(10)], 'brief.pdf'),
            new File([new Uint8Array(500)], 'huge.bin'),
        ]);

        expect(
            requestUploads()
                .getSnapshot()
                .map((upload) => upload.relativePath),
        ).toEqual(['brief.pdf']);
        expect(screen.getByRole('status')).toHaveTextContent(
            '1 file left out: huge.bin (Larger than a request file may be.)',
        );
        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect((fetchMock.mock.calls[0] as unknown as [string])[0]).toBe(
            capability.declare_url,
        );
    });

    it('offers no chooser without the capability, and fails files waiting for the request', () => {
        act(() => {
            queueForNewRequest({ id: 'r', reference: 'REQ-0001' }, [
                picked('waiting.txt'),
            ]);
        });
        render(
            <RequestFilesPanel
                panel={{ ...panel, upload: null }}
                requestId="r"
                requestLabel="REQ-0001"
            />,
        );

        expect(
            screen.queryByRole('button', { name: 'Choose files' }),
        ).toBeNull();
        expect(requestUploads().getSnapshot()[0]).toMatchObject({
            state: 'failed',
            requestLabel: 'REQ-0001',
        });
    });

    it('starts files chosen on the new-request form once the page says where they go', () => {
        const { fetchMock } = quietUploader();
        expect(queueForNewRequest({ id: 'r' }, [])).toBe(false);
        expect(
            queueForNewRequest({ reference: 'REQ-0001' }, [picked('a')]),
        ).toBe(false);
        expect(
            queueForNewRequest({ id: 'r', reference: 'REQ-0001' }, [
                picked('brand/a.txt'),
                picked('brand/b.txt'),
            ]),
        ).toBe(true);
        expect(requestUploads().getSnapshot()[0].state).toBe('waiting');
        expect(fetchMock).not.toHaveBeenCalled();

        render(
            <RequestFilesPanel
                panel={panel}
                requestId="r"
                requestLabel="REQ-0001"
            />,
        );

        expect(fetchMock).toHaveBeenCalledTimes(1);
        const init = fetchMock.mock.calls[0] as unknown as [
            string,
            RequestInit,
        ];
        expect(JSON.parse(init[1].body as string)).toMatchObject({
            root_name: 'brand',
            files: [
                { relative_path: 'brand/a.txt', bytes: 10 },
                { relative_path: 'brand/b.txt', bytes: 10 },
            ],
        });
    });
});

describe('comment attachments', () => {
    it('lists a reply’s files without widening the page', () => {
        render(
            <CommentAttachments
                downloadUrlsUrl={`${BASE}/files/download-urls`}
                files={[
                    {
                        id: 'f1',
                        relative_path: `${LONG}/${LONG}.pdf`,
                        name: `${LONG}.pdf`,
                        bytes: 2048,
                        media_type: 'application/pdf',
                        preview: 'pdf',
                        uploaded_at: '2026-12-15T12:00:00Z',
                        video_url: null,
                    },
                ]}
            />,
        );

        expect(
            screen.getByRole('list', { name: 'Attached files' }),
        ).toHaveTextContent(`${LONG}/${LONG}.pdf2.0 KB`);
        expect(horizontalOverflowRisks(document.body)).toEqual([]);
    });
});

describe('composer attachments', () => {
    it('posts the reply, then declares its files against the comment it made', async () => {
        const user = userEvent.setup({ applyAccept: false });
        const engine = requestUploads();
        const add = vi.spyOn(engine, 'add');
        const fetchMock = vi.fn(
            async () =>
                new Response(
                    JSON.stringify({
                        data: { id: 'r', version: 'v2', web_url: '/r' },
                        meta: { comment: { id: 'comment-synthetic' } },
                    }),
                    { status: 201 },
                ),
        );
        vi.stubGlobal('fetch', fetchMock);
        render(
            <RequestComposer
                url={`${BASE}/comments`}
                placeholder="Reply…"
                maxLength={100}
                upload={target}
            />,
        );

        await user.type(screen.getByRole('textbox'), 'Here are the logos.');
        await user.click(screen.getByRole('button', { name: 'Attach files' }));
        await user.upload(screen.getByTestId('choose-files'), [
            new File([new Uint8Array(10)], 'logo.png'),
        ]);
        await user.click(screen.getByRole('button', { name: 'Send' }));

        expect(fetchMock).toHaveBeenCalledTimes(1);
        const [url, init] = fetchMock.mock.calls[0] as unknown as [
            string,
            RequestInit,
        ];
        expect(url).toBe(`${BASE}/comments`);
        expect(JSON.parse(init.body as string)).toEqual({
            body: 'Here are the logos.',
        });
        expect(add).toHaveBeenCalledWith(
            target,
            [expect.objectContaining({ relativePath: 'logo.png' })],
            { commentId: 'comment-synthetic', rootName: null },
        );
        expect(screen.getByRole('textbox')).toHaveValue('');
    });

    it('keeps the reply and its key when the answer is lost, and sends it again as it was', async () => {
        const user = userEvent.setup({ applyAccept: false });
        const fetchMock = vi
            .fn()
            .mockRejectedValueOnce(new TypeError('offline'))
            .mockResolvedValueOnce(
                new Response(JSON.stringify({ message: 'Slow down.' }), {
                    status: 429,
                }),
            )
            .mockResolvedValueOnce(
                new Response(
                    JSON.stringify({
                        data: { id: 'r' },
                        meta: { comment: { id: 'comment-synthetic' } },
                    }),
                    { status: 201 },
                ),
            );
        vi.stubGlobal('fetch', fetchMock);
        render(
            <RequestComposer
                url={`${BASE}/comments`}
                placeholder="Reply…"
                maxLength={100}
                upload={target}
            />,
        );

        await user.type(screen.getByRole('textbox'), 'Files attached.');
        await user.click(screen.getByRole('button', { name: 'Attach files' }));
        await user.upload(screen.getByTestId('choose-files'), [
            new File([new Uint8Array(10)], 'logo.png'),
        ]);
        await user.click(screen.getByRole('button', { name: 'Send' }));
        expect(screen.getByText(/could not be reached/)).toBeVisible();
        expect(screen.getByRole('textbox')).toBeDisabled();

        // Too many calls says nothing about whether the first one was saved.
        await user.click(screen.getByRole('button', { name: 'Send' }));
        expect(fetchMock).toHaveBeenCalledTimes(2);
        expect(screen.getByRole('textbox')).toBeDisabled();

        await user.click(screen.getByRole('button', { name: 'Send' }));
        expect(fetchMock).toHaveBeenCalledTimes(3);
        const keys = fetchMock.mock.calls.map(
            ([, init]) =>
                (init as RequestInit & { headers: Record<string, string> })
                    .headers['Idempotency-Key'],
        );
        expect(new Set(keys).size).toBe(1);
        expect(
            requestUploads()
                .getSnapshot()
                .map((upload) => upload.relativePath),
        ).toEqual(['logo.png']);
    });
});
