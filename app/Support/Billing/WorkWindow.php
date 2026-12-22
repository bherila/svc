<?php

namespace App\Support\Billing;

/** A run of whole days, half-open: from the first day, up to but not including the last. Null is unbounded. */
final readonly class WorkWindow
{
    /**
     * @param  string|null  $from  `Y-m-d`, the first day inside
     * @param  string|null  $before  `Y-m-d`, the first day after
     */
    public function __construct(public ?string $from, public ?string $before) {}

    /** @param  string  $day  `Y-m-d` */
    public function covers(string $day): bool
    {
        return ($this->from === null || $day >= $this->from) && ($this->before === null || $day < $this->before);
    }
}
