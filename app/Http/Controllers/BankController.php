<?php

namespace App\Http\Controllers;

use App\Services\Paystack;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Bank list and account-name lookup for every form that collects bank details.
 */
class BankController extends Controller
{
    public function index(Paystack $paystack): JsonResponse
    {
        return successResponse('Fetched.', [
            'banks' => $paystack->banks(),
            // False when no key is configured: the forms then ask for the account name.
            'lookup' => $paystack->canResolve(),
        ]);
    }

    public function resolve(Request $request, Paystack $paystack): JsonResponse
    {
        $data = $request->validate([
            'account_number' => ['required', 'digits:10'],
            'bank_code' => ['required', 'string', 'max:20'],
        ], ['account_number.digits' => 'Enter a 10-digit account number.']);

        if (! $paystack->hasBank($data['bank_code'])) {
            throw ValidationException::withMessages(['bank_code' => 'Select a bank from the list.']);
        }

        $result = $paystack->resolve($data['account_number'], $data['bank_code']);
        if (! $result['ok']) {
            throw ValidationException::withMessages(['account_number' => $result['message']]);
        }

        return successResponse('Account found.', [
            'account_number' => $data['account_number'],
            'account_name' => $result['account_name'],
        ]);
    }
}
