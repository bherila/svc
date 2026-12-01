/** Staff can compare the work note with the wording the client will read. */
export function TimeEntryDescription({
    description,
    clientDescription,
    visible,
}: {
    description: string | null;
    clientDescription: string | null;
    visible: boolean;
}) {
    const override = clientDescription?.trim() || null;

    return (
        <div className="grid min-w-0 grid-cols-1 gap-1">
            <p className="font-medium wrap-anywhere whitespace-pre-wrap">
                {description}
            </p>
            {!visible ? (
                <p className="text-xs text-muted-foreground">Internal only</p>
            ) : override === null ? (
                <p className="text-xs text-muted-foreground">
                    Client uses work description
                </p>
            ) : override === description?.trim() ? (
                <p className="text-xs text-muted-foreground">
                    Client-facing override matches work description
                </p>
            ) : (
                <div className="min-w-0 border-l-2 pl-2 text-sm text-muted-foreground">
                    <p className="text-xs font-medium">
                        Client-facing description
                    </p>
                    <p className="wrap-anywhere whitespace-pre-wrap">
                        {override}
                    </p>
                </div>
            )}
        </div>
    );
}
