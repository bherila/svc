import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vitest';
import {
    RequestFileViewer,
    TEXT_PREVIEW_MAX_BYTES,
} from '@/components/requests/files/request-file-viewer';
import type { RequestFileItem } from '@/types/request-files';

const ENDPOINT = '/portal/synthetic/requests/synthetic/files/download-urls';
const SIGNED = 'https://storage.example.test/object?signature=synthetic';

afterEach(() => vi.unstubAllGlobals());

function urlOf(input: RequestInfo | URL): string {
    if (typeof input === 'string') {
        return input;
    }

    return input instanceof URL ? input.href : input.url;
}

function bodyOf(init: RequestInit | undefined): unknown {
    if (typeof init?.body !== 'string') {
        throw new TypeError('Expected a JSON request body');
    }

    return JSON.parse(init.body);
}

function item(overrides: Partial<RequestFileItem>): RequestFileItem {
    return {
        id: 'file-synthetic',
        relative_path: 'brand-assets/logos/mark.png',
        name: 'mark.png',
        bytes: 2048,
        media_type: 'image/png',
        preview: 'image',
        uploaded_at: null,
        video_url: null,
        ...overrides,
    };
}

/** The download-urls endpoint answers one signed URL; storage answers `text`. */
function serve(text = 'plain text body', signedStatus = 200) {
    const fetchMock = vi.fn((input: RequestInfo | URL, init?: RequestInit) => {
        const url = urlOf(input);

        if (url.includes('/files/download-urls')) {
            const body = bodyOf(init) as {
                files: string[];
                disposition: string;
            };

            return Promise.resolve(
                new Response(
                    JSON.stringify(
                        signedStatus === 200
                            ? {
                                  data: body.files.map((id) => ({
                                      id,
                                      url: `${SIGNED}&disposition=${body.disposition}`,
                                  })),
                                  missing: [],
                              }
                            : { message: 'Not found.' },
                    ),
                    { status: signedStatus },
                ),
            );
        }

        return Promise.resolve(new Response(text, { status: 200 }));
    });
    vi.stubGlobal('fetch', fetchMock);

    return fetchMock;
}

function requestBodies(fetchMock: ReturnType<typeof serve>) {
    return fetchMock.mock.calls
        .filter(([input]) => urlOf(input).includes('/files/download-urls'))
        .map(([, init]) => bodyOf(init));
}

function open(file: RequestFileItem, navigate = vi.fn()) {
    render(
        <RequestFileViewer
            file={file}
            downloadUrlsUrl={ENDPOINT}
            open
            onOpenChange={() => undefined}
            navigate={navigate}
        />,
    );

    return navigate;
}

describe('request file viewer', () => {
    it('shows an image from a signed inline URL fetched when it opens', async () => {
        const fetchMock = serve();
        open(item({}));

        expect(
            screen.getByRole('heading', { name: 'mark.png' }),
        ).toBeInTheDocument();
        expect(
            screen.getByText('brand-assets/logos/ · 2.0 KB'),
        ).toBeInTheDocument();
        expect(screen.getByRole('status')).toHaveTextContent('Opening…');

        const image = await screen.findByRole('img', { name: 'mark.png' });
        expect(image).toHaveAttribute('src', `${SIGNED}&disposition=inline`);
        expect(requestBodies(fetchMock)).toEqual([
            { files: ['file-synthetic'], disposition: 'inline' },
        ]);
        expect(fetchMock.mock.calls[0][0]).toBe(ENDPOINT);
    });

    it('plays video and audio from the signed URL', async () => {
        serve();
        const { container, unmount } = render(
            <RequestFileViewer
                file={item({
                    name: 'walkthrough.mp4',
                    relative_path: 'walkthrough.mp4',
                    preview: 'video',
                })}
                downloadUrlsUrl={ENDPOINT}
                open
                onOpenChange={() => undefined}
            />,
        );
        await waitFor(() =>
            expect(document.querySelector('video')).toHaveAttribute(
                'src',
                `${SIGNED}&disposition=inline`,
            ),
        );
        expect(document.querySelector('video')).toHaveAttribute('controls');
        expect(container).toBeDefined();
        unmount();

        serve();
        open(
            item({
                name: 'call.mp3',
                relative_path: 'call.mp3',
                preview: 'audio',
            }),
        );
        await waitFor(() =>
            expect(document.querySelector('audio')).toHaveAttribute(
                'src',
                `${SIGNED}&disposition=inline`,
            ),
        );
    });

    it('opens a PDF in a tab of its own rather than embedding it', async () => {
        serve();
        open(
            item({
                name: 'brief.pdf',
                relative_path: 'brief.pdf',
                preview: 'pdf',
            }),
        );

        const link = await screen.findByRole('link', {
            name: 'Open the PDF in a new tab',
        });
        expect(link).toHaveAttribute('href', `${SIGNED}&disposition=inline`);
        expect(link).toHaveAttribute('target', '_blank');
        expect(link).toHaveAttribute('rel', 'noopener noreferrer');
        expect(document.querySelector('object, embed, iframe')).toBeNull();
    });

    it('shows a small text file as text, never as markup', async () => {
        const fetchMock = serve(
            '<script>alert("synthetic")</script>\nline two',
        );
        open(
            item({
                name: 'page.html',
                relative_path: 'page.html',
                media_type: 'text/html',
                preview: 'text',
                bytes: 60,
            }),
        );

        await waitFor(() =>
            expect(document.querySelector('pre')).toHaveTextContent(
                '<script>alert("synthetic")</script> line two',
            ),
        );
        expect(document.querySelector('script')).toBeNull();
        const storageCall = fetchMock.mock.calls.find(([input]) =>
            urlOf(input).startsWith(SIGNED),
        );
        expect(storageCall?.[1]).toEqual({ credentials: 'omit' });
    });

    it('does not fetch a text file too large to show', async () => {
        const fetchMock = serve();
        open(
            item({
                name: 'huge.log',
                relative_path: 'huge.log',
                media_type: 'text/plain',
                preview: 'text',
                bytes: TEXT_PREVIEW_MAX_BYTES + 1,
            }),
        );

        expect(screen.getByText(/too large to show here/)).toBeInTheDocument();
        await Promise.resolve();
        expect(fetchMock).not.toHaveBeenCalled();
    });

    it('offers only Download for a file it cannot show, and downloads an attachment', async () => {
        const fetchMock = serve();
        const navigate = open(
            item({
                name: 'bundle.zip',
                relative_path: 'bundle.zip',
                media_type: 'application/zip',
                preview: null,
            }),
        );

        expect(screen.getByText(/cannot be shown here/)).toBeInTheDocument();
        expect(fetchMock).not.toHaveBeenCalled();

        await userEvent.click(screen.getByRole('button', { name: 'Download' }));

        await waitFor(() =>
            expect(navigate).toHaveBeenCalledWith(
                `${SIGNED}&disposition=attachment`,
            ),
        );
        expect(requestBodies(fetchMock)).toEqual([
            { files: ['file-synthetic'], disposition: 'attachment' },
        ]);
    });

    it('says so when the file is gone', async () => {
        serve('', 404);
        const navigate = open(item({}));

        expect(await screen.findByRole('alert')).toBeInTheDocument();
        await userEvent.click(screen.getByRole('button', { name: 'Download' }));
        await waitFor(() =>
            expect(screen.getAllByRole('alert')).toHaveLength(2),
        );
        expect(navigate).not.toHaveBeenCalled();
    });

    it('renders nothing without a file', () => {
        vi.stubGlobal('fetch', vi.fn());
        render(
            <RequestFileViewer
                file={null}
                downloadUrlsUrl={ENDPOINT}
                open
                onOpenChange={() => undefined}
            />,
        );

        expect(screen.queryByRole('dialog')).toBeNull();
    });
});
