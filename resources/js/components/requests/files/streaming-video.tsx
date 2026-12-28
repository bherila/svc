import { useEffect, useState } from 'react';
import type { ReactNode } from 'react';
import { HlsVideo } from '@/components/requests/files/hls-video';
import { apiRequest } from '@/lib/api';
import type { RequestVideoStatus } from '@/types/request-files';

/** How often an open viewer asks again about a video that is being prepared. */
export const VIDEO_POLL_MS = 15_000;

type Stream =
    | { state: 'asking' | 'processing' | 'failed' }
    | { state: 'ready'; url: string };

/**
 * A video with a streaming version: that version once it is ready, and the
 * file as it was uploaded until then or if the stream will not play. A type
 * browsers cannot play (`original` null: a phone's .mov, an .mkv) waits here
 * instead, and starts by itself when the stream is ready.
 */
export function StreamingVideo({
    videoUrl,
    original,
}: {
    videoUrl: string;
    original: ReactNode | null;
}) {
    const [stream, setStream] = useState<Stream>({ state: 'asking' });
    const waits = original === null;

    useEffect(() => {
        let cancelled = false;
        let timer: ReturnType<typeof setTimeout> | undefined;

        const ask = async () => {
            const result = await apiRequest<RequestVideoStatus>(
                'GET',
                videoUrl,
                {},
            );

            if (cancelled) {
                return;
            }

            if (result.ok && result.data.playlist_url !== null) {
                setStream({ state: 'ready', url: result.data.playlist_url });

                return;
            }

            if (result.ok && result.data.state === 'processing') {
                setStream({ state: 'processing' });

                // The original is already playing for anyone who has one to watch.
                if (waits) {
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

    if (original !== null) {
        return original;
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
