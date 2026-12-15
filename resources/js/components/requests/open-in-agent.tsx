import { Link } from '@inertiajs/react';
import { CheckIcon, CopyIcon } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import type { RequestAgentHandoff } from '@/types/requests';

type CopyState = 'idle' | 'copied' | 'failed';

/** What the status line under the reference says after a copy. */
export function copyMessage(state: CopyState): string {
    if (state === 'copied') {
        return 'Copied';
    }

    return state === 'failed'
        ? 'Could not copy; select the reference instead'
        : '';
}

/**
 * "Open in an agent": the reference a person pastes into an MCP client such
 * as Claude Code, the sentence to ask it, and where this viewer connects one.
 * Everything arrives from the server; null (SVC serves no MCP) draws nothing.
 */
export function OpenInAgent({ agent }: { agent: RequestAgentHandoff | null }) {
    const [state, setState] = useState<CopyState>('idle');

    if (agent === null) {
        return null;
    }

    const copy = async () => {
        try {
            if (!navigator.clipboard?.writeText) {
                setState('failed');

                return;
            }

            await navigator.clipboard.writeText(agent.reference);
            setState('copied');
            window.setTimeout(() => setState('idle'), 2500);
        } catch {
            setState('failed');
        }
    };

    return (
        <Card>
            <CardHeader>
                <CardTitle>Open in an agent</CardTitle>
            </CardHeader>
            <CardContent className="grid grid-cols-1 gap-3 text-sm">
                <p className="leading-snug text-muted-foreground">
                    Agents connected to SVC over MCP, such as Claude Code, can
                    read this request, reply to it and fetch its files.
                </p>
                <div className="flex min-w-0 flex-wrap items-center gap-2">
                    <code className="min-w-0 rounded-md bg-muted px-2 py-1 font-mono wrap-anywhere">
                        {agent.reference}
                    </code>
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        className="min-h-11 md:min-h-0"
                        aria-label={`Copy ${agent.reference}`}
                        onClick={() => void copy()}
                    >
                        {state === 'copied' ? (
                            <CheckIcon aria-hidden="true" />
                        ) : (
                            <CopyIcon aria-hidden="true" />
                        )}
                        Copy
                    </Button>
                    <span
                        role="status"
                        className="text-xs wrap-anywhere text-muted-foreground"
                    >
                        {copyMessage(state)}
                    </span>
                </div>
                <p className="leading-snug wrap-anywhere">
                    Ask your agent: “{agent.suggestion}.”
                </p>
                <Link
                    href={agent.setup_url}
                    className="w-fit underline underline-offset-4"
                >
                    Connect an agent to SVC
                </Link>
            </CardContent>
        </Card>
    );
}
