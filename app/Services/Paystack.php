<?php

namespace App\Services;

use App\Models\Bank;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Bank directory: the list of Nigerian banks (Paystack's, plus the banks FMDQ Admin maintains)
 * and the name on an account number, used wherever the platform collects bank details.
 *
 *   GET {url}/bank?country=nigeria                              -> banks (name, code)
 *   GET {url}/bank/resolve?account_number=..&bank_code=..       -> account_name
 *
 * The secret key stays on the server; the browser calls this platform's own endpoints.
 */
class Paystack
{
    private const BANKS_TTL = 86400;

    private const RESOLVE_TTL = 86400;

    /** Account names can only be looked up with a secret key. */
    public function canResolve(): bool
    {
        return (string) config('services.paystack.secret') !== '';
    }

    /**
     * The bank list every form uses: the banks from Paystack together with the banks FMDQ Admin
     * maintains, one per name, A to Z. An admin bank with a code of its own replaces Paystack's
     * code; without one it takes Paystack's code for the same name, or has none (the account
     * name is then typed, not looked up). An inactive admin bank is left out, and so is the
     * Paystack bank of the same name. When Paystack cannot be reached the admin banks remain.
     *
     * @return array<int, array{name: string, code: string}>
     */
    public function banks(): array
    {
        $banks = [];
        foreach ($this->paystackBanks() as $bank) {
            $banks[strtolower($bank['name'])] = $bank;
        }

        foreach (Bank::query()->orderBy('name')->get() as $own) {
            $key = strtolower(trim($own->name));
            if (! $own->is_active) {
                unset($banks[$key]);

                continue;
            }
            $code = trim((string) $own->code);
            $banks[$key] = ['name' => trim($own->name), 'code' => $code !== '' ? $code : ($banks[$key]['code'] ?? '')];
        }
        ksort($banks);

        return array_values($banks);
    }

    /**
     * Active banks at Paystack, one per name, A to Z. Empty when Paystack cannot be reached.
     *
     * @return array<int, array{name: string, code: string}>
     */
    public function paystackBanks(): array
    {
        $cached = Cache::get('paystack.banks');
        if (is_array($cached)) {
            return $cached;
        }

        try {
            $response = $this->request()->get($this->url('bank'), ['country' => 'nigeria']);
            if (! $response->successful()) {
                Log::warning('Paystack bank list failed', ['status' => $response->status()]);

                return [];
            }

            $banks = [];
            foreach ((array) $response->json('data', []) as $bank) {
                $name = trim((string) ($bank['name'] ?? ''));
                $code = trim((string) ($bank['code'] ?? ''));
                if ($name === '' || $code === '' || ! ($bank['active'] ?? true) || ($bank['is_deleted'] ?? false)) {
                    continue;
                }
                $banks[strtolower($name)] = ['name' => $name, 'code' => $code];
            }
            ksort($banks);
            $banks = array_values($banks);

            // A failed or empty fetch is not cached, so the next request tries again.
            if ($banks !== []) {
                Cache::put('paystack.banks', $banks, self::BANKS_TTL);
            }

            return $banks;
        } catch (Throwable $e) {
            Log::warning('Paystack bank list unavailable', ['error' => $e->getMessage()]);

            return [];
        }
    }

    public function hasBank(string $code): bool
    {
        foreach ($this->banks() as $bank) {
            if ($code !== '' && $bank['code'] === $code) {
                return true;
            }
        }

        return false;
    }

    /**
     * The name the bank holds for an account number.
     *
     * "unavailable" is set when the lookup could not be made at all (no key, Paystack down),
     * as opposed to the bank answering that the account does not exist.
     *
     * @return array{ok: bool, account_name: ?string, message: ?string, unavailable?: bool}
     */
    public function resolve(string $accountNumber, string $bankCode): array
    {
        if (! $this->canResolve()) {
            return ['ok' => false, 'account_name' => null, 'message' => 'Account name lookup is not available. Enter the account name.', 'unavailable' => true];
        }

        $key = 'paystack.resolve.'.$bankCode.'.'.$accountNumber;
        $cached = Cache::get($key);
        if (is_string($cached) && $cached !== '') {
            return ['ok' => true, 'account_name' => $cached, 'message' => null];
        }

        try {
            $response = $this->request()->get($this->url('bank/resolve'), ['account_number' => $accountNumber, 'bank_code' => $bankCode]);
        } catch (Throwable $e) {
            Log::warning('Paystack account lookup unavailable', ['error' => $e->getMessage()]);

            return ['ok' => false, 'account_name' => null, 'message' => 'The account name could not be checked right now. Enter the account name.', 'unavailable' => true];
        }

        $name = trim((string) $response->json('data.account_name', ''));
        if ($response->successful() && $name !== '') {
            Cache::put($key, $name, self::RESOLVE_TTL);

            return ['ok' => true, 'account_name' => $name, 'message' => null];
        }

        // 401/403 is our key, 429 is the rate limit, 5xx is Paystack: none of them mean the account is wrong.
        if (in_array($response->status(), [401, 403, 429], true) || $response->serverError()) {
            Log::warning('Paystack account lookup failed', ['status' => $response->status(), 'message' => $response->json('message')]);

            return ['ok' => false, 'account_name' => null, 'message' => 'The account name could not be checked right now. Enter the account name.', 'unavailable' => true];
        }

        return ['ok' => false, 'account_name' => null, 'message' => 'No account was found with this number at the selected bank. Check the bank and account number.'];
    }

    private function request()
    {
        $request = Http::acceptJson()->timeout(15);
        // A PHP install without its own CA bundle needs one named; verification is never switched off.
        if ($bundle = config('services.paystack.ca_bundle')) {
            $request = $request->withOptions(['verify' => $bundle]);
        }
        $secret = (string) config('services.paystack.secret');

        return $secret !== '' ? $request->withToken($secret) : $request;
    }

    private function url(string $path): string
    {
        return rtrim((string) config('services.paystack.url', 'https://api.paystack.co'), '/').'/'.$path;
    }
}
