<?php

namespace App\Http\Controllers\Billing;

use App\Models\ClientCompany;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Billing\CreditOperations;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class CreditDecisionController
{
    public function __invoke(Request $request, Workspace $workspace, ClientCompany $clientCompany, CreditOperations $operations): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);
        $input = $request->validate([
            'key' => ['required', 'uuid'], 'invoice' => ['required', 'uuid'],
            'payment' => ['nullable', 'uuid'], 'amount' => ['required', 'integer', 'min:1'],
            'action' => ['required', 'in:cancel,reserve,release,writeoff,recovery'],
            'receipt' => ['nullable', 'uuid'],
            'reason' => ['required', 'string', 'max:500'],
        ]);
        try {
            $operations->record($workspace, $clientCompany, $actor, $input);
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['credit' => $exception->getMessage()]);
        }

        return back();
    }
}
