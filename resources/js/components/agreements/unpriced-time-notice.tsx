import { Link } from '@inertiajs/react';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';

/** The agreement that would price the time, and the finished link to where its rate is set. */
export type UnpricedTime = { agreement: string; href: string };

/**
 * Billable time here has no price until a rate is set (#819). Said to the
 * operator who can set it, before approving or invoicing the time is refused.
 */
export function UnpricedTimeNotice({ notice }: { notice: UnpricedTime }) {
    return (
        <Card role="note" aria-label="Billable time has no price">
            <CardHeader>
                <CardTitle className="text-amber-700 dark:text-amber-400">
                    Billable time here has no price
                </CardTitle>
            </CardHeader>
            <CardContent className="grid grid-cols-1 gap-3 text-sm">
                <p className="wrap-anywhere">
                    {notice.agreement} states no hourly rate, so billable time
                    it covers cannot be approved or invoiced until one is set.
                    Enter zero if the time is free of charge.
                </p>
                <p>
                    <Link
                        href={notice.href}
                        className="font-medium underline underline-offset-4"
                    >
                        Set the hourly rate
                    </Link>
                </p>
            </CardContent>
        </Card>
    );
}
