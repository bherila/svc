import { rootNameOf } from './upload-plan';
import type { PickedFile } from './upload-plan';
import { requestUploads } from './upload-store';

/**
 * Hands files chosen on a new-request form to the uploader once the request
 * exists: `saved` is the created request as the API answered it. The files
 * wait until the request's page says where they go (its files panel), then
 * go up from there. Returns whether they were handed over.
 */
export function queueForNewRequest(
    saved: object,
    files: readonly PickedFile[],
): boolean {
    if (files.length === 0) {
        return false;
    }

    const { id, reference } = saved as { id?: unknown; reference?: unknown };

    if (typeof id !== 'string' || id === '') {
        return false;
    }

    requestUploads().awaitRequest(
        id,
        typeof reference === 'string' && reference !== '' ? reference : id,
        files,
        rootNameOf(files.map((entry) => entry.relativePath)),
    );

    return true;
}
