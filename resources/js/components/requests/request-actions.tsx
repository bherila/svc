import { router } from '@inertiajs/react';
import { useState } from 'react';
import { ActionDialog } from '@/components/requests/action-dialog';
import { ApproveRequestDialog } from '@/components/requests/approve-request-dialog';
import { Button } from '@/components/ui/button';
import type {
    RequestAction,
    RequestDetail,
    RequestOption,
} from '@/types/requests';

/** What approving needs to save the project first; only the operator's page has it. */
export type ApproveContext = {
    request: RequestDetail;
    updateUrl: string | null;
    assignee: string | null;
    projectValue: string | null;
    projects: RequestOption[];
};

function variantFor(action: RequestAction) {
    switch (action.tone) {
        case 'destructive':
            return 'destructive' as const;
        case 'primary':
            // Not filled: the page's one filled button is the composer's Send.
            return 'secondary' as const;
        case 'default':
            return 'outline' as const;
    }
}

/**
 * The transitions this viewer may make, as a row of buttons.
 *
 * Which ones appear is the server's decision (`actions`); this only decides how
 * each is asked for. One that needs a message, or that ends the request, opens
 * a dialog; approving opens the approval dialog when the page can supply its
 * context; anything else posts straight away.
 */
export function RequestActions({
    actions,
    version,
    messageMax,
    approve,
    label = 'Actions',
}: {
    actions: RequestAction[];
    version: number;
    messageMax: number;
    approve?: ApproveContext;
    label?: string;
}) {
    const [open, setOpen] = useState<string | null>(null);
    const [pending, setPending] = useState<string | null>(null);
    const [error, setError] = useState<string | null>(null);

    if (actions.length === 0) {
        return null;
    }

    const post = (action: RequestAction) => {
        setPending(action.key);
        setError(null);
        router.post(
            action.url,
            { transition: action.key, version },
            {
                preserveScroll: true,
                onError: (errors) =>
                    setError(
                        Object.values(errors)[0] ??
                            'That could not be done. Reload and try again.',
                    ),
                onFinish: () => setPending(null),
            },
        );
    };

    const opens = (action: RequestAction) =>
        action.needs_message ||
        action.tone === 'destructive' ||
        (action.key === 'approve' && approve !== undefined);

    return (
        <div role="group" aria-label={label} className="grid grid-cols-1 gap-2">
            <div className="flex flex-wrap gap-2">
                {actions.map((action) => (
                    <Button
                        key={action.key}
                        type="button"
                        variant={variantFor(action)}
                        title={action.description}
                        disabled={pending !== null}
                        onClick={() =>
                            opens(action) ? setOpen(action.key) : post(action)
                        }
                    >
                        {action.label}
                    </Button>
                ))}
            </div>
            {error !== null && (
                <p
                    role="alert"
                    className="text-sm wrap-anywhere text-destructive"
                >
                    {error}
                </p>
            )}
            {actions
                .filter(opens)
                .map((action) =>
                    action.key === 'approve' && approve !== undefined ? (
                        <ApproveRequestDialog
                            key={action.key}
                            open={open === action.key}
                            onOpenChange={(next) =>
                                setOpen(next ? action.key : null)
                            }
                            action={action}
                            {...approve}
                        />
                    ) : (
                        <ActionDialog
                            key={action.key}
                            action={action}
                            version={version}
                            messageMax={messageMax}
                            open={open === action.key}
                            onOpenChange={(next) =>
                                setOpen(next ? action.key : null)
                            }
                        />
                    ),
                )}
        </div>
    );
}
