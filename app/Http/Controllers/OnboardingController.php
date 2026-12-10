<?php

namespace App\Http\Controllers;

use App\Models\Institution;
use App\Models\Setting;
use App\Models\User;
use App\Services\BvnVerifier;
use App\Services\CacRegistry;
use App\Services\OnboardingService;
use App\Services\Paystack;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * CR s3: four account types and a Data Privacy and Consent notice before onboarding.
 *
 * The API is stateless, so a verified BVN travels between the two retail steps as a
 * short-lived encrypted token: the browser holds it but can neither read nor alter it.
 */
class OnboardingController extends Controller
{
    private const BVN_TOKEN_MINUTES = 30;
    private const CONSENT_MESSAGE = 'Please review and accept the Data Privacy and Consent notice.';
    private const INSTITUTION_NAME_REGEX = "/^(?=.*[\p{L}\p{N}])[\p{L}\p{N} .,&'’()\/-]+$/u";
    private const INSTITUTION_NAME_MESSAGE = 'Institution name contains invalid characters.';

    private OnboardingService $onboarding;

    public function __construct(OnboardingService $onboarding)
    {
        $this->onboarding = $onboarding;
    }

    public function accountTypes(BvnVerifier $verifier): JsonResponse
    {
        return successResponse('Account types fetched.', [
            'accountTypes' => config('eoffering.account_types'),
            // When off, the Regulator card stays but leads to sign-in: FMDQ creates those accounts.
            'regulatorSelfRegistration' => (bool) Setting::get('regulator_self_registration_enabled'),
            'usesIgree' => $verifier->usesConsentRedirect(),
        ]);
    }

    public function storeTsp(Request $request): JsonResponse
    {
        $data = $request->validate(array_merge([
            'consent' => ['accepted'],
            'name' => ['required', 'string', 'max:191', 'regex:' . self::INSTITUTION_NAME_REGEX],
            'email' => ['required', 'email', 'max:191'],
            'phone' => ['nullable', 'string', 'max:30', 'not_regex:/[A-Za-z]/'],
            // Optional for TSPs: not every sponsor has an FMDQ registration number yet.
            'registration_number' => ['nullable', 'string', 'max:60'],
            'proof' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
        ], $this->userRules()), $this->messages());

        $institution = $this->onboarding->registerTsp($data, $request->file('proof'), $data['users']);

        return successResponse('Your request was submitted for review.', ['kind' => 'tsp', 'reference' => $institution->reference]);
    }

    public function storeInstitutional(Request $request, CacRegistry $cac): JsonResponse
    {
        $data = $request->validate(array_merge([
            'consent' => ['accepted'],
            'category' => ['required', Rule::in(['qii', 'non_qii'])],
            'name' => ['required', 'string', 'max:191', 'regex:' . self::INSTITUTION_NAME_REGEX],
            'registration_number' => ['required', 'string', 'max:60', Rule::unique('institutions', 'registration_number')->whereIn('type', ['qii', 'non_qii'])->whereNot('status', Institution::STATUS_REJECTED)],
            'email' => ['required', 'email', 'max:191'],
            'phone' => ['nullable', 'string', 'max:30', 'not_regex:/[A-Za-z]/'],
            'address' => ['nullable', 'string', 'max:255'],
            'certificate' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
            'memorandum' => ['nullable', 'file', 'mimes:pdf', 'max:10240'],
            'cac_directors' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
            'cac_shareholders' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
        ], $this->userRules(false)), $this->messages() + [
            'registration_number.unique' => 'An institution with this CAC registration number is already onboarded.',
        ]);

        // Always searched and stored; it stops the request only when CAC_ENFORCE is on.
        $check = $cac->enabled() ? $cac->search($data['registration_number'], $data['name']) : null;
        if ($check) {
            $cac->assertValid($check);
        }

        $files = array_filter([
            'Certificate of Incorporation' => $request->file('certificate'),
            'Memorandum and Articles of Association' => $request->file('memorandum'),
            'CAC 7 (Directors)' => $request->file('cac_directors'),
            'CAC 7 (Shareholders)' => $request->file('cac_shareholders'),
        ]);

        $institution = $this->onboarding->registerInstitutionalInvestor($data, $files, $data['users']);
        if ($check) {
            $cac->record($institution, $check);
        }

        return successResponse('Your request was submitted for review.', ['kind' => 'institutional', 'reference' => $institution->reference]);
    }

    public function storeRegulator(Request $request): JsonResponse
    {
        abort_unless(Setting::get('regulator_self_registration_enabled'), 403, 'Regulator accounts are created by FMDQ. Contact FMDQ to request access.');

        $data = $request->validate([
            'consent' => ['accepted'],
            'regulator_body' => ['required', Rule::in(['SEC', 'CBN'])],
            'name' => ['required', 'string', 'max:191', 'regex:' . self::INSTITUTION_NAME_REGEX],
            'email' => ['required', 'email', 'max:191', Rule::unique('users', 'email')],
            'phone' => ['required', 'string', 'max:30', 'not_regex:/[A-Za-z]/'],
        ], $this->messages());

        $institution = $this->onboarding->registerRegulator($data);

        return successResponse('Your request was submitted for review.', ['kind' => 'regulator', 'reference' => $institution->reference]);
    }

    /** Retail step 1: returns the iGree consent URL, or verifies manually in test environments. */
    public function retailVerify(Request $request, BvnVerifier $verifier): JsonResponse
    {
        $request->validate(['consent' => ['accepted']], $this->messages());

        $email = ['email', 'max:191', Rule::unique('users', 'email')];
        $taken = ['email.unique' => 'This email address already has an account.'];

        if ($verifier->usesConsentRedirect()) {
            // Asked before leaving for iGree so an email already in use is caught early. The form
            // keeps what was typed; the names are replaced by the ones on the BVN record.
            $request->validate([
                'first_name' => ['required', 'string', 'max:100'],
                'last_name' => ['required', 'string', 'max:100'],
                'email' => array_merge(['required'], $email),
            ], $taken);

            try {
                return successResponse('Continue to BVN consent.', ['redirect' => $verifier->consentUrl(frontendUrl('/register/retail'))]);
            } catch (RuntimeException $e) {
                throw ValidationException::withMessages(['bvn' => $e->getMessage()]);
            }
        }

        $data = $request->validate([
            'bvn' => ['required', 'digits:11'],
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'date_of_birth' => ['nullable', 'date', 'before:today'],
            'email' => array_merge(['nullable'], $email),
        ], $taken);

        try {
            $record = $verifier->manual($data['bvn'], $data['first_name'], $data['last_name'], $data['date_of_birth'] ?? null);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['bvn' => $e->getMessage()]);
        }

        return $this->verified($record);
    }

    /** iGree redirects the browser back with a temporary code, exchanged here server-side. */
    public function retailFetch(Request $request, BvnVerifier $verifier): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required_without:bvn_data', 'nullable', 'string', 'max:255'],
            // Some iGree deployments return the BVN record itself (base64 JSON) instead of a code.
            'bvn_data' => ['required_without:code', 'nullable', 'string', 'max:20000'],
        ]);

        try {
            return $this->verified(
                ! empty($data['code']) ? $verifier->fetch($data['code']) : $verifier->fromRedirect($data['bvn_data'])
            );
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['bvn' => $e->getMessage()]);
        }
    }

    /**
     * Account-name lookup for the retail step 2 form. There is no signed-in user yet, so the
     * BVN verification token is what lets a visitor use it.
     */
    public function resolveBank(Request $request, BankController $banks, Paystack $paystack): JsonResponse
    {
        $data = $request->validate(['verification' => ['required', 'string']]);
        $this->readVerification($data['verification']);

        return $banks->resolve($request, $paystack);
    }

    /** Retail step 2: contact and settlement details. */
    public function storeRetail(Request $request): JsonResponse
    {
        $data = $request->validate([
            'verification' => ['required', 'string'],
            'email' => ['required', 'email', 'max:191', Rule::unique('users', 'email')],
            // Not asked on the form any more; the phone number on the BVN record is used instead.
            'phone' => ['nullable', 'string', 'max:30', 'not_regex:/[A-Za-z]/'],
            'address' => ['nullable', 'string', 'max:255'],
            'csd_name' => ['nullable', 'string', 'max:60'],
            'csd_account_number' => ['nullable', 'string', 'max:40'],
            'bank_name' => ['nullable', 'string', 'max:100'],
            'bank_account_name' => ['nullable', 'string', 'max:191'],
            'bank_account_number' => ['nullable', 'digits:10'],
            'terms' => ['accepted'],
        ], [
            'email.unique' => 'This email address already has an account.',
            'terms.accepted' => 'You must accept the terms and conditions.',
        ]);

        $bvn = $this->readVerification($data['verification']);
        $data['name'] = trim($bvn['first_name'] . ' ' . $bvn['last_name']);

        $user = $this->onboarding->registerRetail($bvn, $data);

        return successResponse('Your account was created.', ['kind' => 'retail', 'reference' => $user->email]);
    }

    private function verified(array $record): JsonResponse
    {
        return successResponse('Your BVN was verified.', [
            'verification' => Crypt::encrypt(['record' => $record, 'at' => now()->getTimestamp()]),
            'verified' => [
                'first_name' => $record['first_name'],
                'last_name' => $record['last_name'],
                'bvn' => substr($record['bvn'], 0, 3) . '*****' . substr($record['bvn'], -3),
                'phone' => $record['phone'] ?? null,
                'email' => $record['email'] ?? null,
                'address' => $record['address'] ?? null,
            ],
        ]);
    }

    private function readVerification(string $token): array
    {
        try {
            $payload = Crypt::decrypt($token);
        } catch (DecryptException $e) {
            throw ValidationException::withMessages(['verification' => 'Verify your BVN first.']);
        }

        if (!is_array($payload) || now()->getTimestamp() - (int) ($payload['at'] ?? 0) > self::BVN_TOKEN_MINUTES * 60) {
            throw ValidationException::withMessages(['verification' => 'Your BVN verification expired. Verify it again.']);
        }

        return $payload['record'];
    }

    /**
     * TSP users carry an Inputter / Authoriser access level (at least two users). QII / Non-QII
     * representatives have no access level, so one representative is enough.
     */
    private function userRules(bool $accessLevels = true): array
    {
        return [
            'users' => ['required', 'array', 'min:'.($accessLevels ? 2 : 1), 'max:20'],
            'users.*.name' => ['required', 'string', 'max:191'],
            'users.*.email' => ['required', 'email', 'max:191', 'distinct', Rule::unique('users', 'email')],
            'users.*.phone' => ['nullable', 'string', 'max:30', 'not_regex:/[A-Za-z]/'],
        ] + ($accessLevels ? ['users.*.access_level' => ['required', Rule::in([User::INPUTTER, User::AUTHORISER])]] : []);
    }

    private function messages(): array
    {
        return [
            'consent.accepted' => self::CONSENT_MESSAGE,
            'name.regex' => self::INSTITUTION_NAME_MESSAGE,
            'users.*.email.unique' => 'This email address already has an account.',
        ];
    }
}
