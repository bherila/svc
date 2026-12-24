import type { ReactNode } from 'react';
import { vi } from 'vitest';
import { sharedPageProps } from '@/test/shared-page-props';
import { workspaceNavigation } from '@/test/workspace-navigation';
import type { WorkspaceNavigation } from '@/types/navigation';

/**
 * A stand-in for `@inertiajs/react` and the `/api/v1` session client for the
 * request page tests.
 *
 * Every request write goes through `apiRequest` (`fetch`), so `reset()` stubs
 * `fetch`: each call is recorded in `visits` with the JSON body the server
 * would receive and its Idempotency-Key, and answered from `responses` in
 * order - by default a 200 carrying the request at a new version. After a
 * confirmed write the page reloads its props (`reloads`) or, after a create,
 * visits the new request's page (`navigations`); both succeed at once.
 * Tests set `inertia.navigation` for the shell.
 *
 * Use from a test file:
 *
 *     vi.mock('@inertiajs/react', async () =>
 *         (await import('@/test/request-inertia')).inertiaModule(),
 *     );
 */

export type Visit = {
    method: 'post' | 'patch';
    url: string;
    data: Record<string, unknown>;
    key: string | null;
};

export type ApiAnswer = { status: number; body: unknown };

/** The version every default answer carries: what a write produced. */
export const SAVED_VERSION = 'b'.repeat(64);
export const SAVED_URL = '/requests/0193f0a0-0000-7000-8000-000000000147';

type Callbacks = {
    onSuccess?: (page: { props: Record<string, unknown> }) => void;
    onFinish?: () => void;
    [key: string]: unknown;
};

export const inertia: {
    visits: Visit[];
    responses: ApiAnswer[];
    reloads: number;
    navigations: string[];
    navigation: WorkspaceNavigation | null;
    /** Reloads are refused by another `before` listener: Inertia then calls nothing back. */
    refusesReloads: boolean;
    /** Answer the next API call with this instead of the default success. */
    respond: (status: number, body: unknown) => void;
    reset: () => void;
} = {
    visits: [],
    responses: [],
    reloads: 0,
    navigations: [],
    navigation: workspaceNavigation(),
    refusesReloads: false,
    respond(status, body) {
        this.responses.push({ status, body });
    },
    reset() {
        this.visits = [];
        this.responses = [];
        this.reloads = 0;
        this.navigations = [];
        this.navigation = workspaceNavigation();
        this.refusesReloads = false;
        beforeListeners.clear();
        vi.stubGlobal(
            'fetch',
            vi.fn(async (url: string, init: RequestInit = {}) => {
                const headers = (init.headers ?? {}) as Record<string, string>;
                inertia.visits.push({
                    method: String(
                        init.method,
                    ).toLowerCase() as Visit['method'],
                    url,
                    data: JSON.parse(
                        typeof init.body === 'string' ? init.body : '{}',
                    ) as Record<string, unknown>,
                    key: headers['Idempotency-Key'] ?? null,
                });
                const answer = inertia.responses.shift() ?? {
                    status: 200,
                    body: {
                        data: { version: SAVED_VERSION, web_url: SAVED_URL },
                    },
                };

                return new Response(JSON.stringify(answer.body), {
                    status: answer.status,
                    headers: { 'Content-Type': 'application/json' },
                });
            }),
        );
    },
};

type BeforeEvent = {
    defaultPrevented: boolean;
    detail: { visit: { method: string; url: string } };
};
const beforeListeners = new Set<(event: BeforeEvent) => void>();

function succeed(options: Callbacks) {
    queueMicrotask(() => {
        options.onSuccess?.({ props: {} });
        options.onFinish?.();
    });
}

export function inertiaModule() {
    return {
        Head: () => null,
        Link: ({
            href,
            children,
            ...rest
        }: {
            href: string;
            children: ReactNode;
        }) => (
            <a href={href} {...rest}>
                {children}
            </a>
        ),
        router: {
            on: (_type: 'before', listener: (event: BeforeEvent) => void) => {
                beforeListeners.add(listener);

                return () => beforeListeners.delete(listener);
            },
            reload: (options: Callbacks = {}) => {
                inertia.reloads += 1;

                if (inertia.refusesReloads) {
                    beforeListeners.forEach((listener) =>
                        listener({
                            defaultPrevented: true,
                            detail: {
                                visit: {
                                    method: 'get',
                                    url: window.location.href,
                                },
                            },
                        }),
                    );

                    return;
                }

                succeed(options);
            },
            visit: (url: string, options: Callbacks = {}) => {
                inertia.navigations.push(url);
                succeed(options);
            },
        },
        usePage: () => ({
            props: sharedPageProps({ workspaceNavigation: inertia.navigation }),
        }),
    };
}
