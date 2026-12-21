import { useEffect, useMemo, useSyncExternalStore } from 'react';
import { refreshPageProps } from '@/lib/refresh-page-props';
import type {
    InterruptedUpload,
    InterruptedUploadsProps,
    RequestFileUploadCapability,
} from '@/types/request-files';
import { requestUploads } from './upload-store';
import type { ResumeNotice, UploadTarget, UploadView } from './upload-store';

/** Every upload the tray knows of, or only one request's. Re-renders as they move. */
export function useUploads(requestId?: string): UploadView[] {
    const engine = requestUploads();
    const all = useSyncExternalStore(
        engine.subscribe,
        engine.getSnapshot,
        engine.getSnapshot,
    );

    return useMemo(
        () =>
            requestId === undefined
                ? all
                : all.filter((upload) => upload.requestId === requestId),
        [all, requestId],
    );
}

/**
 * A request page announces where its files go (or, with null, that this
 * viewer may not add any), so files chosen before the request existed start,
 * and reloads its files and timeline as uploads finish. Pass a memoised
 * target (useUploadTargetOf): a new object is a new announcement.
 */
export function useUploadTarget(
    requestId: string,
    target: UploadTarget | null,
): void {
    useEffect(() => {
        requestUploads().attach(requestId, target);
    }, [requestId, target]);

    useEffect(
        () =>
            requestUploads().onFilesAdded(requestId, () => {
                void refreshPageProps({ only: ['files', 'timeline'] });
            }),
        [requestId],
    );
}

/** How often a page asks whether another tab has let go of an upload. */
const ELSEWHERE_POLL_MS = 5000;

/**
 * Of the unfinished uploads the server lists, the ones to offer here: not one
 * this tab is sending or has dealt with, and apart, the ones another tab of
 * this browser is sending. Once every listed one is dealt with and the server
 * had more than it listed, the next are asked for.
 */
export function useInterruptedUploads(
    requestId: string,
    interrupted: InterruptedUploadsProps | null | undefined,
): {
    offered: InterruptedUpload[];
    elsewhere: InterruptedUpload[];
    notices: readonly ResumeNotice[];
} {
    const engine = requestUploads();
    const state = useSyncExternalStore(
        engine.subscribe,
        engine.getResumeState,
        engine.getResumeState,
    );
    const result = useMemo(() => {
        const listed = (interrupted?.uploads ?? []).filter(
            (upload) => !state.claimed.has(upload.id),
        );

        return {
            offered: listed.filter((upload) => !state.elsewhere.has(upload.id)),
            elsewhere: listed.filter((upload) =>
                state.elsewhere.has(upload.id),
            ),
            notices: state.notices.filter(
                (notice) => notice.requestId === requestId,
            ),
        };
    }, [interrupted, state, requestId]);
    const listing = (interrupted?.uploads.length ?? 0) > 0;
    const waiting = result.elsewhere.length > 0;

    useEffect(() => {
        if (!listing) {
            return;
        }

        const refresh = () => void requestUploads().refreshElsewhere();
        refresh();
        window.addEventListener('focus', refresh);
        const poll = waiting
            ? window.setInterval(refresh, ELSEWHERE_POLL_MS)
            : null;

        return () => {
            window.removeEventListener('focus', refresh);

            if (poll !== null) {
                window.clearInterval(poll);
            }
        };
    }, [listing, waiting]);

    const more =
        (interrupted?.unlisted_count ?? 0) > 0 &&
        (interrupted?.uploads ?? []).every(
            (upload) => state.claimed.get(upload.id) === 'settled',
        );

    // Asked for once per listing: a listing that comes back unchanged is not asked for again.
    const listingKey = `${interrupted?.uploads[0]?.id ?? ''}:${interrupted?.unlisted_count ?? 0}`;

    useEffect(() => {
        if (more) {
            void refreshPageProps({ only: ['interrupted_uploads'] });
        }
    }, [more, listingKey]);

    return result;
}

/** Asks before the browser leaves the site while files are still going up: a File cannot follow it. */
export function useUploadLeaveGuard(): void {
    useEffect(() => {
        const guard = (event: BeforeUnloadEvent) => {
            if (requestUploads().hasActive()) {
                event.preventDefault();
                event.returnValue = '';
            }
        };
        window.addEventListener('beforeunload', guard);

        return () => window.removeEventListener('beforeunload', guard);
    }, []);
}

/** The upload target a files panel's capability names, kept stable across renders. */
export function useUploadTargetOf(
    requestId: string,
    label: string,
    upload: RequestFileUploadCapability | null | undefined,
): UploadTarget | null {
    return useMemo(
        () =>
            upload === null || upload === undefined
                ? null
                : {
                      requestId,
                      label,
                      declareUrl: upload.declare_url,
                      completeBatchUrl: upload.complete_batch_url,
                      resumeUrl: upload.resume_url,
                      limits: upload,
                  },
        [requestId, label, upload],
    );
}
