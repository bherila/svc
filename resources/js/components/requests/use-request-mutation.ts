import { useRef, useState } from 'react';
import { useUnknownWriteGuard } from '@/hooks/use-unknown-write-guard';
import { apiRequest, newIdempotencyKey } from '@/lib/api';
import { refreshPageProps } from '@/lib/refresh-page-props';
import { visitPage } from '@/lib/visit-page';

/** What every request write answers: the request as it now stands. */
type SavedRequest = { version: string; web_url: string };
type Attempt = {
    method: 'POST' | 'PATCH';
    url: string;
    body: object;
    key: string;
    uncertain: boolean;
    saved?: SavedRequest;
    navigate: boolean;
    done?: (saved: SavedRequest) => void;
};

/** A refusal's first message for each field it named. */
export type RequestFieldErrors = Partial<Record<string, string>>;

/**
 * One write to a client request through `/api/v1`, as the signed-in page.
 *
 * The original request - its body and its idempotency key - is kept until its
 * outcome is known: a lost answer is retried with the same key, so it replays
 * rather than acting twice, and the version in the body refuses a second
 * click. Once SVC confirms the write, only the page refresh (or the visit to
 * the request a create made) is retried. While an outcome is unknown
 * (`unresolved`), the form stays locked and the next `run` retries that
 * original write, whatever was clicked: submit buttons wait only on `pending`.
 */
export function useRequestMutation() {
    const [pending, setPending] = useState(false);
    const [unresolved, setUnresolved] = useState(false);
    const [errors, setErrors] = useState<RequestFieldErrors>({});
    const [failure, setFailure] = useState<string | null>(null);
    const inFlight = useRef(false);
    const attempt = useRef<Attempt | null>(null);

    useUnknownWriteGuard(
        () => attempt.current !== null && !attempt.current.saved,
        () => setFailure('Check the original change before leaving this page.'),
    );

    async function run(
        method: Attempt['method'],
        url: string,
        body: object,
        {
            navigate = false,
            done,
        }: { navigate?: boolean; done?: Attempt['done'] } = {},
    ) {
        if (inFlight.current) {
            return;
        }

        attempt.current ??= {
            method,
            url,
            body: structuredClone(body),
            key: newIdempotencyKey(),
            uncertain: false,
            navigate,
            done,
        };
        const original = attempt.current;
        inFlight.current = true;
        setPending(true);
        setErrors({});
        setFailure(null);

        try {
            if (!original.saved) {
                const result = await apiRequest<SavedRequest>(
                    original.method,
                    original.url,
                    original.body,
                    original.key,
                );

                if (!result.ok) {
                    setFailure(result.message);
                    setErrors(
                        Object.fromEntries(
                            Object.entries(result.errors ?? {}).map(
                                ([field, messages]) => [field, messages[0]],
                            ),
                        ),
                    );
                    original.uncertain ||=
                        result.status === 0 ||
                        result.status === 408 ||
                        result.status >= 500;
                    setUnresolved(original.uncertain);

                    if (!original.uncertain) {
                        attempt.current = null;
                    }

                    return;
                }

                if (
                    !result.data ||
                    typeof result.data.version !== 'string' ||
                    result.data.version.trim() === '' ||
                    typeof result.data.web_url !== 'string' ||
                    result.data.web_url.trim() === ''
                ) {
                    original.uncertain = true;
                    setUnresolved(true);
                    setFailure(
                        'SVC’s response could not be read. Check the original change.',
                    );

                    return;
                }

                original.saved = result.data;
            }

            const saved = original.saved;

            if (original.navigate) {
                await visitPage(saved.web_url);
            } else {
                await refreshPageProps({ requireSuccess: true });
            }

            original.done?.(saved);
            attempt.current = null;
            setUnresolved(false);
        } catch {
            original.uncertain = true;
            setUnresolved(true);
            setFailure(
                'The change could not be confirmed on this page. Check the original change before trying again.',
            );
        } finally {
            inFlight.current = false;
            setPending(false);
        }
    }

    return {
        pending,
        unresolved,
        locked: pending || unresolved,
        /** Field messages, by the field the API named. */
        errors,
        /** Why the last attempt failed, whether or not it named a field. */
        failure,
        run,
    };
}
