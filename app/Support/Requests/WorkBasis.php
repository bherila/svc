<?php

namespace App\Support\Requests;

/**
 * How the agreement on a project charges for more work, as the approval
 * dialog explains it. Every `match` over it is exhaustive with no `default`.
 */
enum WorkBasis: string
{
    case Retainer = 'retainer';
    case Hourly = 'hourly';
    case FixedFee = 'fixed_fee';
}
