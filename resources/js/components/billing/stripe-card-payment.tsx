import { CreditCardIcon } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { Button } from '@/components/ui/button';
import { apiRequest, newIdempotencyKey } from '@/lib/api';
import { refreshPageProps } from '@/lib/refresh-page-props';
import { loadStripe } from '@/lib/stripe-js';
import type { StripeElements, StripeInstance } from '@/lib/stripe-js';

/**
 * Stripe's own words mislead for these two: they ask for another card when the
 * bank's check was only closed or failed once, and call a form that was
 * replaced or canceled "a processing error". Everything else is shown as sent.
 */
const PAYMENT_ERRORS: Partial<Record<string, string>> = {
    payment_intent_authentication_failure:
        'Your bank did not confirm this payment, so nothing was charged. Try again, or use another payment method.',
    payment_intent_unexpected_state:
        'This payment form is out of date. Reload the page to see what is owed and pay it.',
};

type Phase = 'idle' | 'starting' | 'ready' | 'paying' | 'submitted';

/**
 * Pay an invoice by card through the workspace's own Stripe account.
 *
 * The server creates the payment intent through the existing
 * `StripePaymentIntentService` route (named by `intentHref`, a finished URL),
 * which also reserves the balance; Stripe's own payment form confirms it, so
 * no card detail ever touches SVC. The payment is recorded when Stripe's
 * webhook reports it, not by this page, so a submitted payment says it is
 * being confirmed and the page then reloads its figures.
 */
export function StripeCardPayment({
    intentHref,
    publishableKey,
    primary,
}: {
    intentHref: string;
    publishableKey: string;
    /** Whether this is the page's one filled button. */
    primary: boolean;
}) {
    const [phase, setPhase] = useState<Phase>('idle');
    const [error, setError] = useState<string | null>(null);
    const stripe = useRef<StripeInstance | null>(null);
    const elements = useRef<StripeElements | null>(null);
    const mount = useRef<HTMLDivElement | null>(null);
    const key = useRef<string>(newIdempotencyKey());

    // Stripe still needs the mounted Payment Element while confirming.
    const showForm = phase === 'ready' || phase === 'paying';
    useEffect(() => {
        if (!showForm || mount.current === null || elements.current === null) {
            return undefined;
        }

        const element = elements.current.create('payment');
        element.mount(mount.current);

        return () => element.destroy();
    }, [showForm]);

    const start = async () => {
        setError(null);
        setPhase('starting');

        try {
            const factory = await loadStripe();
            const result = await apiRequest<{ client_secret: string | null }>(
                'POST',
                intentHref,
                { idempotency_key: key.current },
                key.current,
            );

            if (!result.ok) {
                setError(result.message);
                setPhase('idle');

                return;
            }

            if (result.data.client_secret === null) {
                // An earlier attempt with this key already made the intent.
                key.current = newIdempotencyKey();
                setError(
                    'A payment is already in progress for this invoice. Reload the page in a moment.',
                );
                setPhase('idle');

                return;
            }

            stripe.current = factory(publishableKey);
            elements.current = stripe.current.elements({
                clientSecret: result.data.client_secret,
            });
            setPhase('ready');
        } catch {
            setError('The card form could not be loaded. Try again.');
            setPhase('idle');
        }
    };

    const pay = async () => {
        if (stripe.current === null || elements.current === null) {
            return;
        }

        setError(null);
        setPhase('paying');
        const result = await stripe.current.confirmPayment({
            elements: elements.current,
            confirmParams: { return_url: window.location.href },
            redirect: 'if_required',
        });

        if (result.error !== undefined) {
            setError(
                PAYMENT_ERRORS[result.error.code ?? ''] ??
                    result.error.message ??
                    'The payment was not accepted.',
            );
            setPhase('ready');

            return;
        }

        setPhase('submitted');
        void refreshPageProps({ requireSuccess: false });
    };

    if (phase === 'submitted') {
        return (
            <p role="status" className="text-sm">
                Payment submitted. It shows here once Stripe confirms it.
            </p>
        );
    }

    return (
        <div className="grid grid-cols-1 gap-3">
            {showForm && (
                <>
                    <div ref={mount} aria-label="Card details" />
                    <Button
                        type="button"
                        disabled={phase === 'paying'}
                        onClick={() => void pay()}
                    >
                        <CreditCardIcon aria-hidden="true" />
                        Pay now
                    </Button>
                </>
            )}
            {(phase === 'idle' || phase === 'starting') && (
                <Button
                    type="button"
                    variant={primary ? 'default' : 'outline'}
                    disabled={phase === 'starting'}
                    onClick={() => void start()}
                >
                    <CreditCardIcon aria-hidden="true" />
                    Pay by card
                </Button>
            )}
            {error !== null && (
                <p
                    role="alert"
                    className="text-sm wrap-anywhere text-destructive"
                >
                    {error}
                </p>
            )}
        </div>
    );
}
