<?php

namespace App\Support\Accounting;

/** Immutable accounting snapshot; signed minor units, with tax outside net. */
final readonly class InvoiceLineFacts
{
    /** @param array<string, mixed> $data */
    public function __construct(public array $data) {}

    public function reverse(string $kind, string $entryId): self
    {
        return new self([...$this->data,
            'kind' => $kind, 'reverses_id' => $entryId,
            ...(isset($this->data['purchased_settlement']) ? ['purchased_settlement' => -MinorUnits::from($this->data['purchased_settlement'])] : []),
            'net_amount' => -MinorUnits::from($this->data['net_amount']),
            'tax_amount' => -MinorUnits::from($this->data['tax_amount']),
            'total_amount' => -MinorUnits::from($this->data['total_amount']),
        ]);
    }
}
