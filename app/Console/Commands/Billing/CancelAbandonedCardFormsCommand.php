<?php

namespace App\Console\Commands\Billing;

use App\Console\Commands\MutationCommand;
use App\Services\Billing\StripePaymentIntentService;

/**
 * Cancel card forms a client opened and left unpaid for a day, so the invoice
 * can be charged by autopay or voided again. Runs in process from the
 * scheduler. Without --apply it reads Stripe, lists them and changes nothing.
 */
final class CancelAbandonedCardFormsCommand extends MutationCommand
{
    protected $signature = 'svc:billing:cancel-abandoned-card-forms {--limit=50 : Maximum card forms to cancel in this run}';

    protected $description = 'Cancel card payment forms that were opened and left unpaid for a day';

    public function handle(StripePaymentIntentService $payments): int
    {
        $apply = (bool) $this->applying();
        $forms = $payments->cancelAbandoned(max(1, min(500, (int) $this->option('limit'))), $apply);

        if ($this->option('format') === 'json') {
            $this->json(['dry_run' => ! $apply, 'executed' => $apply, 'card_forms' => $forms]);

            return self::SUCCESS;
        }
        $this->components->info(($apply ? 'Abandoned card forms: ' : 'Abandoned card forms (re-run with --apply to cancel): ').count($forms).'.');
        foreach ($forms as $form) {
            $this->line(sprintf('  %s  %s  %s', (string) $form['invoice_number'], $form['payment_id'], $form['canceled'] ? 'canceled' : ($apply ? 'kept: Stripe would not cancel it' : 'would cancel')));
        }

        return self::SUCCESS;
    }
}
