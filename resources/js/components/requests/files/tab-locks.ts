/**
 * Which tab is sending an upload, so two tabs of one browser never send the
 * same file at once: a Web Lock per upload, which the browser drops when the
 * tab closes or reloads. Where the browser has no Web Locks (a page that is
 * not served securely) there are none, and the uploader's own checks still
 * keep a mixed-up file from being finished.
 */
export interface TabLocks {
    /** The upload is this tab's until the answer is called; null when another tab holds it. */
    acquire: (uploadId: string) => Promise<(() => void) | null>;
    /** Uploads some tab, this one included, is sending. */
    held: () => Promise<Set<string>>;
}

const PREFIX = 'svc-request-upload:';

export function browserTabLocks(
    manager: LockManager | undefined = typeof navigator === 'undefined'
        ? undefined
        : navigator.locks,
): TabLocks | null {
    if (manager === undefined) {
        return null;
    }

    return {
        acquire: (uploadId) =>
            new Promise((resolve) => {
                manager
                    .request(
                        PREFIX + uploadId,
                        { ifAvailable: true },
                        (lock) => {
                            if (lock === null) {
                                resolve(null);

                                return;
                            }

                            return new Promise<void>((release) =>
                                resolve(() => release()),
                            );
                        },
                    )
                    // Locks refused altogether: go on without one.
                    .catch(() => resolve(() => {}));
            }),
        held: async () => {
            const { held } = await manager.query();

            return new Set(
                (held ?? []).flatMap(({ name }) =>
                    name?.startsWith(PREFIX) ? [name.slice(PREFIX.length)] : [],
                ),
            );
        },
    };
}
