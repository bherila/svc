import { useEffect, useState } from 'react';
import type { ReactNode } from 'react';
import { HlsVideo } from '@/components/requests/files/hls-video';
import { apiRequest } from '@/lib/api';
import type { RequestVideoStatus } from '@/types/request-files';

/** How often an open viewer asks again about a video that is being prepared. */
export const VIDEO_POLL_MS = 15_000;

/** How long the question may hold back an original the browser can play. */
export const VIDEO_ASK_MS = 4_000;

type Stream =
    | { state: 'asking' | 'processing' | 'failed' }
    | { state: 'ready'; url: string; waited: boolean };

/**
 * A video with a streaming version: that version once it is ready, and the
 * file as it was uploaded until then or if the stream will not play. A type
 * browsers cannot play (`original` null: a phone's .mov, an .mkv), or an
 * original this browser turns out not to play (a codec it lacks), waits here
 * instead, and starts by itself when the stream is ready.
 */
export function StreamingVideo({
    videoUrl,
    original,
}: {
    videoUrl: string;
    /** The file as it was uploaded, saying when it will not play; null for a type browsers cannot play. */
    original: ((onUnplayable: () => void) => ReactNode) | null;
}) {
    const [stream, setStream] = useState<Stream>({ state: 'asking' });
    const [unplayable, setUnplayable] = useState(false);
    const waits = original === null || unplayable;

    useEffect(() => {
        let cancelled = false;
        let waited = false;
        // An answer that is slow to come does not keep someone from an original they can watch.
        let timer: ReturnType<typeof setTimeout> | undefined = waits
            ? undefined
            : setTimeout(() => {
                  cancelled = true;
                  setStream({ state: 'processing' });
              }, VIDEO_ASK_MS);

        const ask = async () => {
            const result = await apiRequest<RequestVideoStatus>(
                'GET',
                videoUrl,
                {},
            );

            if (cancelled) {
                return;
            }

            clearTimeout(timer);

            if (result.ok && result.data.playlist_url !== null) {
                setStream({
                    state: 'ready',
                    url: result.data.playlist_url,
                    waited,
                });

                return;
            }

            if (result.ok && result.data.state === 'processing') {
                setStream({ state: 'processing' });

                // The original is already playing for anyone who has one to watch.
                if (waits) {
                    waited = true;
                    timer = setTimeout(() => void ask(), VIDEO_POLL_MS);
                }

                return;
            }

            setStream({ state: 'failed' });
        };

        void ask();

        return () => {
            cancelled = true;
            clearTimeout(timer);
        };
    }, [videoUrl, waits]);

    if (stream.state === 'ready') {
        return (
            <HlsVideo
                src={stream.url}
                autoPlay={stream.waited}
                className="max-h-[70vh] w-full rounded-md bg-black"
                onError={() => setStream({ state: 'failed' })}
            />
        );
    }

    if (stream.state === 'asking') {
        return (
            <p role="status" className="text-sm text-muted-foreground">
                Opening…
            </p>
        );
    }

    if (original !== null && !unplayable) {
        return original(() => setUnplayable(true));
    }

    return stream.state === 'processing' ? (
        <p role="status" className="text-sm text-muted-foreground">
            Preparing this video to play here. It starts by itself when it is
            ready; until then you can download it.
        </p>
    ) : (
        <p className="text-sm text-muted-foreground">
            This video cannot be played here. Download it to watch it.
        </p>
    );
}
