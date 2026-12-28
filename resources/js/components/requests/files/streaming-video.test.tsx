import { act, render, screen, waitFor } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { RequestFileViewer } from '@/components/requests/files/request-file-viewer';
import {
    VIDEO_ASK_MS,
    VIDEO_POLL_MS,
} from '@/components/requests/files/streaming-video';
import { horizontalOverflowRisks } from '@/test/horizontal-overflow';
import type {
    RequestFileItem,
    RequestVideoStatus,
} from '@/types/request-files';

const VIDEO = '/portal/synthetic/requests/synthetic/files/f1/video';
const PLAYLIST = `${VIDEO}/master.m3u8`;
const SIGNED = 'https://storage.example.test/original?signature=synthetic';

/** hls.js, as far as the player uses it. */
const hls = vi.hoisted(() => {
    return {
        supported: true,
        players: [] as {
            config: unknown;
            source: string | null;
            media: unknown;
            destroyed: boolean;
            emit: (fatal: boolean) => void;
        }[],
    };
});

vi.mock('hls.js/light', () => ({
    default: class {
        static Events = { ERROR: 'hlsError' };
        static isSupported = () => hls.supported;
        private readonly player;
        private listener: ((event: string, data: unknown) => void) | undefined;

        constructor(config: unknown) {
            this.player = {
                config,
                source: null as string | null,
                media: null as unknown,
                destroyed: false,
                emit: (fatal: boolean) =>
                    this.listener?.('hlsError', { fatal }),
            };
            hls.players.push(this.player);
        }
        on(_event: string, listener: (event: string, data: unknown) => void) {
            this.listener = listener;
        }
        loadSource(source: string) {
            this.player.source = source;
        }
        attachMedia(media: unknown) {
            this.player.media = media;
        }
        destroy() {
            this.player.destroyed = true;
        }
    },
}));

const mov: RequestFileItem = {
    id: 'f1',
    relative_path: 'clips/walkthrough.mov',
    name: 'walkthrough.mov',
    bytes: 2048,
    media_type: 'video/quicktime',
    preview: null,
    uploaded_at: null,
    video_url: VIDEO,
};
const mp4: RequestFileItem = {
    ...mov,
    name: 'walkthrough.mp4',
    media_type: 'video/mp4',
    preview: 'video',
};

const status = (
    state: RequestVideoStatus['state'],
    playlistUrl: string | null = null,
) => ({ data: { state, playlist_url: playlistUrl } });

/** Each question about the video is answered by the next of `answers`; the last one repeats. */
function serve(...answers: (ReturnType<typeof status> | number | 'never')[]) {
    const asked: string[] = [];
    vi.stubGlobal(
        'fetch',
        vi.fn((input: RequestInfo | URL) => {
            const url = input instanceof Request ? input.url : String(input);
            asked.push(url);

            if (!url.endsWith('/video')) {
                return Promise.resolve(
                    Response.json({
                        data: [{ id: 'f1', url: SIGNED }],
                        missing: [],
                    }),
                );
            }

            const answer = answers.length > 1 ? answers.shift() : answers[0];

            if (answer === 'never') {
                return new Promise<Response>(() => undefined);
            }

            return Promise.resolve(
                typeof answer === 'number'
                    ? Response.json({ message: 'No.' }, { status: answer })
                    : Response.json(answer),
            );
        }),
    );

    return {
        questions: () => asked.filter((url) => url.endsWith('/video')).length,
        originals: () => asked.filter((url) => !url.endsWith('/video')).length,
    };
}

const show = (file: RequestFileItem) =>
    render(
        <RequestFileViewer
            file={file}
            downloadUrlsUrl="/portal/synthetic/requests/synthetic/files/download-urls"
            open
            onOpenChange={() => undefined}
        />,
    );
const video = () => document.querySelector('video');

beforeEach(() => {
    hls.supported = true;
    hls.players.length = 0;
    // jsdom implements neither.
    vi.spyOn(HTMLMediaElement.prototype, 'load').mockImplementation(
        () => undefined,
    );
    vi.spyOn(HTMLMediaElement.prototype, 'canPlayType').mockReturnValue('');
});
afterEach(() => {
    vi.useRealTimers();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

describe('a video with a streaming version', () => {
    it('plays the stream once it is ready, with no worker, and stops when closed', async () => {
        const server = serve(status('ready', PLAYLIST));
        const { unmount } = show(mov);

        await waitFor(() => expect(hls.players).toHaveLength(1));
        const [player] = hls.players;
        expect(player.config).toEqual({ enableWorker: false });
        expect(player.source).toBe(PLAYLIST);
        expect(player.media).toBe(video());
        expect(video()?.autoplay).toBe(false);
        expect(server.originals()).toBe(0);
        expect(horizontalOverflowRisks(document.body)).toEqual([]);

        act(() => player.emit(false));
        expect(player.destroyed).toBe(false);
        unmount();
        expect(player.destroyed).toBe(true);
    });

    it('waits for a type browsers cannot play, asking again until it is ready', async () => {
        vi.useFakeTimers({ shouldAdvanceTime: true });
        const server = serve(status('processing'), status('ready', PLAYLIST));
        show(mov);

        await screen.findByText(/Preparing this video to play here/);
        expect(server.questions()).toBe(1);
        await act(() => vi.advanceTimersByTimeAsync(VIDEO_POLL_MS));
        await waitFor(() => expect(hls.players).toHaveLength(1));
        expect(server.questions()).toBe(2);
        // As the message promised.
        expect(video()?.autoplay).toBe(true);
    });

    it('waits for the stream when the original turns out not to play', async () => {
        vi.useFakeTimers({ shouldAdvanceTime: true });
        const server = serve(
            status('processing'),
            status('processing'),
            status('ready', PLAYLIST),
        );
        show(mp4);
        await waitFor(() => expect(video()?.getAttribute('src')).toBe(SIGNED));

        act(() => void video()?.dispatchEvent(new Event('error')));
        await screen.findByText(/Preparing this video to play here/);
        await waitFor(() => expect(server.questions()).toBe(2));
        await act(() => vi.advanceTimersByTimeAsync(VIDEO_POLL_MS));
        await waitFor(() => expect(hls.players).toHaveLength(1));
        expect(server.questions()).toBe(3);
        expect(video()?.autoplay).toBe(true);
    });

    it('offers the download when neither the original nor a stream plays', async () => {
        serve(status('failed'));
        show(mp4);
        await waitFor(() => expect(video()?.getAttribute('src')).toBe(SIGNED));

        act(() => void video()?.dispatchEvent(new Event('error')));
        await screen.findByText(/cannot be played here/);
        expect(video()).toBeNull();
    });

    it('plays the original when the question goes unanswered', async () => {
        vi.useFakeTimers({ shouldAdvanceTime: true });
        const server = serve('never');
        show(mp4);
        await screen.findByText('Opening…');
        expect(server.originals()).toBe(0);

        await act(() => vi.advanceTimersByTimeAsync(VIDEO_ASK_MS));
        await waitFor(() => expect(video()?.getAttribute('src')).toBe(SIGNED));
    });

    it('stops asking when the viewer closes', async () => {
        vi.useFakeTimers({ shouldAdvanceTime: true });
        const server = serve(status('processing'));
        const { unmount } = show(mov);
        await screen.findByText(/Preparing this video to play here/);

        unmount();
        await act(() => vi.advanceTimersByTimeAsync(VIDEO_POLL_MS * 3));
        expect(server.questions()).toBe(1);
    });

    it('plays the original meanwhile where the browser can, and leaves it playing', async () => {
        vi.useFakeTimers({ shouldAdvanceTime: true });
        const server = serve(status('processing'), status('ready', PLAYLIST));
        show(mp4);

        await waitFor(() => expect(video()?.getAttribute('src')).toBe(SIGNED));
        await act(() => vi.advanceTimersByTimeAsync(VIDEO_POLL_MS * 2));
        expect(server.questions()).toBe(1);
        expect(hls.players).toHaveLength(0);
    });

    it('falls back to the original when the stream will not play', async () => {
        serve(status('ready', PLAYLIST));
        show(mp4);
        await waitFor(() => expect(hls.players).toHaveLength(1));

        act(() => hls.players[0].emit(true));
        await waitFor(() => expect(video()?.getAttribute('src')).toBe(SIGNED));
        expect(hls.players[0].destroyed).toBe(true);
    });

    it.each([
        ['the transcoder failed', status('failed')],
        ['the question is refused', 404],
    ])('offers the download when %s', async (_case, answer) => {
        serve(answer);
        show(mov);

        await screen.findByText(/cannot be played here/);
        expect(
            screen.getByRole('button', { name: 'Download' }),
        ).toBeInTheDocument();
        expect(video()).toBeNull();
    });

    it('gives the playlist to a browser that plays HLS itself, and reports its failure', async () => {
        hls.supported = false;
        vi.mocked(HTMLMediaElement.prototype.canPlayType).mockReturnValue(
            'maybe',
        );
        serve(status('ready', PLAYLIST));
        show(mov);

        await waitFor(() =>
            expect(video()?.getAttribute('src')).toBe(PLAYLIST),
        );
        act(() => void video()?.dispatchEvent(new Event('error')));
        await screen.findByText(/cannot be played here/);
    });

    it('says so where nothing can play HLS', async () => {
        hls.supported = false;
        serve(status('ready', PLAYLIST));
        show(mov);

        await screen.findByText(/cannot be played here/);
        expect(hls.players).toHaveLength(0);
    });
});
