import { useEffect, useMemo, useSyncExternalStore } from 'react';
import { refreshPageProps } from '@/lib/refresh-page-props';
import type { RequestFileUploadCapability } from '@/types/request-files';
import { requestUploads } from './upload-store';
import type { UploadTarget, UploadView } from './upload-store';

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
                      limits: upload,
                  },
        [requestId, label, upload],
    );
}
