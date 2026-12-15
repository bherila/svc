import { xsrfHeader } from '@/lib/api';

export type MetaResult =
    | { ok: true; data: unknown; meta: Record<string, unknown> }
    | {
          ok: false;
          status: number;
          message: string;
          errors: Record<string, string[]>;
      };

/**
 * A POST to `/api/v1` on the session that keeps the answer's `meta` (the
 * shared client keeps only `data`): a comment's id comes back there, for
 * attaching files to it. The caller keeps `key` until the outcome is known, so
 * a lost answer replays instead of posting twice.
 */
export async function postWithMeta(
    url: string,
    body: object,
    key: string,
): Promise<MetaResult> {
    let response: Response;

    try {
        response = await fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'Idempotency-Key': key,
                ...xsrfHeader(),
            },
            body: JSON.stringify(body),
        });
    } catch {
        return {
            ok: false,
            status: 0,
            message:
                'SVC could not be reached. Check the connection and try again.',
            errors: {},
        };
    }

    let payload: Record<string, unknown> = {};

    try {
        const parsed: unknown = await response.json();
        payload =
            typeof parsed === 'object' && parsed !== null
                ? (parsed as Record<string, unknown>)
                : {};
    } catch {
        payload = {};
    }

    if (response.ok && 'data' in payload) {
        const meta = payload.meta;

        return {
            ok: true,
            data: payload.data,
            meta:
                typeof meta === 'object' && meta !== null
                    ? (meta as Record<string, unknown>)
                    : {},
        };
    }

    const errors =
        typeof payload.errors === 'object' && payload.errors !== null
            ? (payload.errors as Record<string, string[]>)
            : {};
    const first = Object.values(errors)[0]?.[0];

    return {
        ok: false,
        // An answer that could not be read is as uncertain as no answer.
        status: response.ok ? 0 : response.status,
        message:
            typeof first === 'string'
                ? first
                : response.status === 401 || response.status === 419
                  ? 'Your session has expired. Reload the page and sign in again.'
                  : typeof payload.message === 'string' &&
                      payload.message !== ''
                    ? payload.message
                    : 'That could not be sent. Try again.',
        errors,
    };
}
