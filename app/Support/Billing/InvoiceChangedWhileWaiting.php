<?php

declare(strict_types=1);

namespace App\Support\Billing;

use DomainException;

/**
 * The invoice was changed, and the change committed, after this request's
 * transaction first read it and before it held the invoice locked. What the
 * request would read next about the invoice's payments and autopay claim
 * comes from that older view, so it stops instead: nothing was written, and
 * the same request made again is checked against the invoice as it now is.
 */
final class InvoiceChangedWhileWaiting extends DomainException implements RetryableConflict
{
    public function __construct(string $invoiceNumber)
    {
        parent::__construct('Invoice '.$invoiceNumber.' changed while this request waited for it. Read it again and retry; nothing has been changed.');
    }
}
