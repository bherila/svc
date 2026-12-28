import { useEffect, useRef } from 'react';

/**
 * A video element playing an HLS stream, after Vora's `HlsVideoPlayer`
 * (bherila/vora). hls.js is fetched only when a stream is opened, and is
 * preferred to a browser's own HLS because Chromium can claim support and then
 * fail on valid streams; Safari on an iPhone without media source support plays
 * the playlist itself.
 *
 * `src` is a playlist on this origin: SVC authorizes it and each segment, then
 * redirects a segment to storage.
 */
export function HlsVideo({
    src,
    className,
    autoPlay = false,
    onError,
}: {
    src: string;
    className?: string;
    /** Start without a click. A browser that refuses leaves the controls to press. */
    autoPlay?: boolean;
    /** The stream cannot play, and nothing more will be tried. */
    onError: () => void;
}) {
    const videoRef = useRef<HTMLVideoElement>(null);
    // The latest callback, so a new one each render does not attach the stream again.
    const onErrorRef = useRef(onError);
    useEffect(() => {
        onErrorRef.current = onError;
    });

    useEffect(() => {
        const video = videoRef.current;

        if (video === null) {
            return;
        }

        let stopped = false;
        let detach: (() => void) | undefined;
        const stop = () => {
            stopped = true;
            detach?.();
            detach = undefined;
        };
        const fail = () => {
            if (!stopped) {
                stop();
                onErrorRef.current();
            }
        };

        void import('hls.js/light')
            .then(({ default: Hls }) => {
                if (stopped) {
                    return;
                }

                if (Hls.isSupported()) {
                    // No worker: it would run from a blob: script, which the content policy refuses.
                    const hls = new Hls({ enableWorker: false });
                    detach = () => hls.destroy();
                    hls.on(Hls.Events.ERROR, (_event, data) => {
                        if (data.fatal) {
                            fail();
                        }
                    });
                    hls.loadSource(src);
                    hls.attachMedia(video);

                    return;
                }

                if (video.canPlayType('application/vnd.apple.mpegurl') === '') {
                    fail();

                    return;
                }

                video.addEventListener('error', fail);
                detach = () => {
                    video.removeEventListener('error', fail);
                    video.removeAttribute('src');
                    video.load();
                };
                video.src = src;
            })
            .catch(fail);

        return stop;
    }, [src]);

    return (
        <video
            ref={videoRef}
            controls
            playsInline
            autoPlay={autoPlay}
            className={className}
        >
            <track kind="captions" />
        </video>
    );
}
