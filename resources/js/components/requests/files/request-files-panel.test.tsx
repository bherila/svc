import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { RequestFilesPanel } from '@/components/requests/files/request-files-panel';
import { horizontalOverflowRisks } from '@/test/horizontal-overflow';
import type {
    RequestFileItem,
    RequestFilesPanelProps,
} from '@/types/request-files';

afterEach(() => vi.unstubAllGlobals());

function bodyOf(init: RequestInit | undefined): unknown {
    if (typeof init?.body !== 'string') {
        throw new TypeError('Expected a JSON request body');
    }

    return JSON.parse(init.body);
}

function item(
    id: string,
    relativePath: string,
    bytes: number,
    preview: RequestFileItem['preview'] = null,
): RequestFileItem {
    return {
        id,
        relative_path: relativePath,
        name: relativePath.split('/').pop() ?? relativePath,
        bytes,
        media_type:
            preview === 'image' ? 'image/png' : 'application/octet-stream',
        preview,
        uploaded_at: '2026-12-14T10:00:00Z',
        video_url: null,
    };
}

const panel: RequestFilesPanelProps = {
    files: [
        item('logo', 'brand-assets/logos/mark.png', 300, 'image'),
        item('guide', 'brand-assets/guide.pdf', 1_932_735_283, 'pdf'),
        item('video', 'partner-login-walkthrough.mov', 3_650_722_201),
        item('spec', 'partner-requirements.pdf', 2_202_009, 'pdf'),
    ],
    file_count: 4,
    total_bytes: 5_585_659_793,
    unlisted_count: 0,
    download_urls_url:
        '/portal/synthetic/requests/synthetic/files/download-urls',
    url_minutes: 15,
    upload: null,
};

describe('request files panel', () => {
    it('lists folders first, collapsed, with their counts and sizes, then the files', () => {
        vi.stubGlobal('fetch', vi.fn());
        render(
            <RequestFilesPanel
                requestId="request-synthetic"
                requestLabel="REQ-0001"
                panel={panel}
            />,
        );

        const card = screen
            .getByRole('heading', { name: 'Files' })
            .closest('[data-slot="card"]');
        expect(card).not.toBeNull();
        expect(screen.getByText('4 files · 5.2 GB')).toBeInTheDocument();

        const folder = screen.getByRole('button', { name: /brand-assets\// });
        expect(folder).toHaveAttribute('aria-expanded', 'false');
        expect(folder).toHaveTextContent('2 · 1.8 GB');
        expect(screen.queryByText('guide.pdf')).toBeNull();

        const rows = screen
            .getAllByRole('button')
            .map((button) => button.textContent);
        expect(rows).toEqual([
            'brand-assets/2 · 1.8 GB',
            'partner-login-walkthrough.mov3.4 GB',
            'partner-requirements.pdf2.1 MB',
        ]);
        expect(
            screen.getByText(/links that expire after 15 minutes/),
        ).toBeInTheDocument();
        expect(fetch).not.toHaveBeenCalled();
    });

    it('opens a folder, and a folder inside it', async () => {
        render(
            <RequestFilesPanel
                requestId="request-synthetic"
                requestLabel="REQ-0001"
                panel={panel}
            />,
        );

        await userEvent.click(
            screen.getByRole('button', { name: /brand-assets\// }),
        );
        expect(
            screen.getByRole('button', { name: /brand-assets\// }),
        ).toHaveAttribute('aria-expanded', 'true');
        expect(
            screen.getByRole('button', { name: /guide\.pdf/ }),
        ).toBeInTheDocument();

        await userEvent.click(screen.getByRole('button', { name: /logos\// }));
        expect(
            screen.getByRole('button', { name: /mark\.png/ }),
        ).toHaveTextContent('300 B');

        await userEvent.click(
            screen.getByRole('button', { name: /brand-assets\// }),
        );
        expect(screen.queryByRole('button', { name: /guide\.pdf/ })).toBeNull();
    });

    it('opens a file in the viewer, fetching its signed URL only then', async () => {
        const fetchMock = vi.fn(
            (_input: RequestInfo | URL, init?: RequestInit) => {
                const body = bodyOf(init) as {
                    files: string[];
                };

                return Promise.resolve(
                    new Response(
                        JSON.stringify({
                            data: [
                                {
                                    id: body.files[0],
                                    url: 'https://storage.example.test/signed',
                                },
                            ],
                            missing: [],
                        }),
                    ),
                );
            },
        );
        vi.stubGlobal('fetch', fetchMock);
        render(
            <RequestFilesPanel
                requestId="request-synthetic"
                requestLabel="REQ-0001"
                panel={panel}
            />,
        );

        await userEvent.click(
            screen.getByRole('button', { name: /brand-assets\// }),
        );
        await userEvent.click(screen.getByRole('button', { name: /logos\// }));
        await userEvent.click(
            screen.getByRole('button', { name: /mark\.png/ }),
        );

        const dialog = await screen.findByRole('dialog');
        expect(
            within(dialog).getByRole('heading', { name: 'mark.png' }),
        ).toBeInTheDocument();
        await waitFor(() =>
            expect(
                within(dialog).getByRole('img', { name: 'mark.png' }),
            ).toHaveAttribute('src', 'https://storage.example.test/signed'),
        );
        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(fetchMock.mock.calls[0][0]).toBe(panel.download_urls_url);
        expect(bodyOf(fetchMock.mock.calls[0][1])).toEqual({
            files: ['logo'],
            disposition: 'inline',
        });
    });

    it('says when there are no files yet, and when some are not listed', () => {
        const { rerender } = render(
            <RequestFilesPanel
                requestId="request-synthetic"
                requestLabel="REQ-0001"
                panel={{ ...panel, files: [], file_count: 0, total_bytes: 0 }}
            />,
        );
        expect(screen.getByText('No files yet.')).toBeInTheDocument();
        expect(screen.queryByText(/expire after/)).toBeNull();

        rerender(
            <RequestFilesPanel
                requestId="request-synthetic"
                requestLabel="REQ-0001"
                panel={{ ...panel, file_count: 2004, unlisted_count: 2000 }}
            />,
        );
        expect(screen.getByText('2,004 files · 5.2 GB')).toBeInTheDocument();
        expect(
            screen.getByText(/2,000 files more are not listed here/),
        ).toBeInTheDocument();
    });

    it('renders nothing while request files are off', () => {
        const { container } = render(
            <RequestFilesPanel
                requestId="request-synthetic"
                requestLabel="REQ-0001"
                panel={null}
            />,
        );

        expect(container).toBeEmptyDOMElement();
    });

    it('gives long unbroken names and paths somewhere to go', async () => {
        const long = 'SyntheticUnbrokenFolderName'.repeat(20);
        const name = `${'synthetic_unbroken_file_name_'.repeat(20)}.png`;
        render(
            <RequestFilesPanel
                requestId="request-synthetic"
                requestLabel="REQ-0001"
                panel={{
                    ...panel,
                    files: [
                        item('long', `${long}/${long}/${name}`, 1, 'image'),
                        item('top', name, 1),
                    ],
                    file_count: 2,
                }}
            />,
        );
        await userEvent.click(
            screen.getAllByRole('button', { name: new RegExp(long) })[0],
        );
        await userEvent.click(
            screen.getAllByRole('button', { name: new RegExp(long) })[1],
        );
        expect(horizontalOverflowRisks(document.body)).toEqual([]);

        // The viewer names the file and its folder in full, wrapped.
        vi.stubGlobal(
            'fetch',
            vi.fn(() => new Promise<Response>(() => undefined)),
        );
        await userEvent.click(
            screen.getAllByRole('button', {
                name: new RegExp(name.slice(0, 40)),
            })[0],
        );
        expect(await screen.findByRole('dialog')).toBeInTheDocument();
        expect(horizontalOverflowRisks(document.body)).toEqual([]);
    });
});
