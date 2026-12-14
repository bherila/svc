import type { ReactNode } from 'react';
import { useRef, useState } from 'react';
import { sharedPageProps } from '@/test/shared-page-props';
import { workspaceNavigation } from '@/test/workspace-navigation';
import type { WorkspaceNavigation } from '@/types/navigation';

/**
 * A stand-in for `@inertiajs/react` for the request page tests.
 *
 * `useForm` keeps real state, so typing and choosing reach the controls, and
 * every submit - through a form or through `router` - is recorded in `visits`
 * with the payload the server would receive (after `transform`). Tests set
 * `inertia.errors` before rendering to show a failed submit, and
 * `inertia.navigation` for the shell.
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
    options: {
        onSuccess?: (page: { props: Record<string, unknown> }) => void;
        onError?: (errors: Record<string, string>) => void;
        onFinish?: () => void;
        [key: string]: unknown;
    };
};

export const inertia: {
    visits: Visit[];
    errors: Record<string, string>;
    navigation: WorkspaceNavigation | null;
    reset: () => void;
} = {
    visits: [],
    errors: {},
    navigation: workspaceNavigation(),
    reset() {
        this.visits = [];
        this.errors = {};
        this.navigation = workspaceNavigation();
    },
};

function useFormStub<T extends Record<string, unknown>>(initial: T) {
    const [data, setDataState] = useState<T>(initial);
    const [errors] = useState<Record<string, string>>(() => ({
        ...inertia.errors,
    }));
    const transform = useRef<(data: T) => Record<string, unknown>>(
        (value) => value,
    );
    const submit =
        (method: Visit['method']) =>
        (url: string, options: Visit['options'] = {}) => {
            inertia.visits.push({
                method,
                url,
                data: transform.current(data),
                options,
            });
        };

    return {
        data,
        errors,
        processing: false,
        setData: (key: keyof T | T, value?: unknown) =>
            typeof key === 'object'
                ? setDataState(key)
                : setDataState((current) => ({ ...current, [key]: value })),
        transform: (callback: (data: T) => Record<string, unknown>) => {
            transform.current = callback;
        },
        reset: () => setDataState(initial),
        clearErrors: () => undefined,
        post: submit('post'),
        patch: submit('patch'),
    };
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
            visit: () => undefined,
            post: (
                url: string,
                data: Record<string, unknown>,
                options: Visit['options'] = {},
            ) => inertia.visits.push({ method: 'post', url, data, options }),
            patch: (
                url: string,
                data: Record<string, unknown>,
                options: Visit['options'] = {},
            ) => inertia.visits.push({ method: 'patch', url, data, options }),
        },
        useForm: useFormStub,
        usePage: () => ({
            props: sharedPageProps({ workspaceNavigation: inertia.navigation }),
        }),
    };
}
