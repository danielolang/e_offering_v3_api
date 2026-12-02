<?php

namespace App\Http\Controllers;

use App\Models\Bank;
use App\Services\AuditLogger;
use App\Services\Paystack;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Bank list and account-name lookup for every form that collects bank details, and the
 * FMDQ Admin screen that maintains the platform's own banks.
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

    /** Admin screen: the banks FMDQ maintains, and the banks Paystack supplies. */
    public function manage(Paystack $paystack): JsonResponse
    {
        $fromPaystack = $paystack->paystackBanks();
        $codes = [];
        foreach ($fromPaystack as $bank) {
            $codes[strtolower($bank['name'])] = $bank['code'];
        }

        return successResponse('Banks fetched.', [
            'banks' => Bank::query()->orderBy('name')->get()->map(function (Bank $bank) use ($codes) {
                $paystackCode = $codes[strtolower(trim($bank->name))] ?? null;

                return [
                    'id' => $bank->id,
                    'name' => $bank->name,
                    'code' => $bank->code,
                    'is_active' => $bank->is_active,
                    // The code account names are looked up with: its own, else Paystack's for the same name.
                    'lookup_code' => trim((string) $bank->code) !== '' ? $bank->code : $paystackCode,
                    'in_paystack' => $paystackCode !== null,
                    'updated_at' => $bank->updated_at,
                ];
            })->values(),
            'paystackBanks' => $fromPaystack,
            'lookup' => $paystack->canResolve(),
        ]);
    }

    public function store(Request $request, AuditLogger $audit): JsonResponse
    {
        $data = $this->validated($request);
        $bank = Bank::create($data + ['created_by' => $request->user()->id]);
        $audit->log('bank.created', 'Added bank '.$bank->name, $bank, $data, $request->user());

        return successResponse($bank->name.' was added to the bank list.');
    }

    public function update(Request $request, Bank $bank, AuditLogger $audit): JsonResponse
    {
        $before = $bank->only(['name', 'code', 'is_active']);
        $data = $this->validated($request, $bank);
        $bank->update($data);
        $audit->log('bank.updated', 'Updated bank '.$bank->name, $bank, ['before' => $before, 'after' => $data], $request->user());

        return successResponse($bank->name.' was updated.');
    }

    public function destroy(Request $request, Bank $bank, AuditLogger $audit): JsonResponse
    {
        $name = $bank->name;
        $audit->log('bank.deleted', 'Removed bank '.$name, $bank, $bank->only(['name', 'code', 'is_active']), $request->user());
        $bank->delete();

        return successResponse($name.' was removed from the banks FMDQ maintains.');
    }

    private function validated(Request $request, ?Bank $bank = null): array
    {
        $request->merge([
            'name' => preg_replace('/\s+/', ' ', trim((string) $request->input('name'))),
            'code' => trim((string) $request->input('code')) ?: null,
        ]);

        return $request->validate([
            'name' => ['required', 'string', 'max:100', function (string $attribute, $value, \Closure $fail) use ($bank) {
                // Compared without letter case on every database, so "ZENITH BANK" cannot sit beside "Zenith Bank".
                $taken = Bank::query()->whereRaw('LOWER(name) = ?', [mb_strtolower((string) $value)])
                    ->when($bank, fn ($q) => $q->whereKeyNot($bank->id))->exists();
                if ($taken) {
                    $fail('This bank is already on the list FMDQ maintains.');
                }
            }],
            'code' => ['nullable', 'string', 'max:20', 'regex:/^[A-Za-z0-9-]+$/'],
            'is_active' => ['required', 'boolean'],
        ], [
            'code.regex' => 'The bank code may contain letters, numbers and hyphens alone.',
        ]);
    }
}
