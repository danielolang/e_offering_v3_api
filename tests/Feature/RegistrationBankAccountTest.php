<?php

namespace Tests\Feature;

use App\Models\Bank;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\BuildsPlatform;
use Tests\TestCase;

/**
 * TSP/RM Registration, default account for investor payments: only the account name the bank
 * confirms for the bank and account number being saved is stored.
 */
class RegistrationBankAccountTest extends TestCase
{
    use BuildsPlatform;
    use RefreshDatabase;

    private User $inputter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withHeaders(['Accept' => 'application/json']);
        Cache::flush();
        config(['services.paystack.secret' => 'sk_test_example', 'services.paystack.url' => 'https://paystack.test']);
        $this->inputter = $this->tspUser($this->tspInstitution(['registration_completed_at' => null]), User::INPUTTER);
    }

    /** @param  mixed  $resolve  the faked answer to an account-name lookup */
    private function fakePaystack($resolve): void
    {
        Http::fake([
            'paystack.test/bank/resolve*' => $resolve,
            'paystack.test/bank?*' => Http::response(['status' => true, 'data' => [
                ['name' => 'Guaranty Trust Bank', 'code' => '058', 'active' => true, 'is_deleted' => false],
            ]]),
        ]);
    }

    private function save(array $bank)
    {
        return $this->actingAs($this->inputter)->putJson(route('tsp.registration.update'), $bank + [
            'registered_name' => 'Sponsor Ltd', 'registered_address' => '1 Marina Road, Lagos', 'contact_name' => 'Ada Obi',
            'contact_role' => 'Operations', 'contact_phone' => '08012345678',
        ]);
    }

    public function test_the_name_the_bank_confirms_is_saved_not_the_one_sent(): void
    {
        $this->fakePaystack(Http::response(['status' => true, 'data' => ['account_number' => '0123456789', 'account_name' => 'SPONSOR LTD']]));

        // e.g. the name left over from the account number the user typed before.
        $this->save(['bank_name' => 'Guaranty Trust Bank', 'bank_account_number' => '0123456789', 'bank_account_name' => 'OLD ACCOUNT NAME'])
            ->assertSuccessful();

        $this->assertSame('SPONSOR LTD', $this->inputter->institution->fresh()->bank_account_name);
    }

    public function test_an_account_the_bank_does_not_know_cannot_be_saved(): void
    {
        $this->fakePaystack(Http::response(['status' => false, 'message' => 'Could not resolve account name.'], 422));

        $this->save(['bank_name' => 'Guaranty Trust Bank', 'bank_account_number' => '0123456780', 'bank_account_name' => 'SPONSOR LTD'])
            ->assertStatus(422)
            ->assertJsonPath('errors.bank_account_number.0', 'No account was found with this number at the selected bank. Check the bank and account number.');

        $this->assertNull($this->inputter->institution->fresh()->bank_account_number);
    }

    public function test_nothing_is_saved_while_the_bank_cannot_be_reached(): void
    {
        $this->fakePaystack(Http::response(['status' => false], 503));

        $this->save(['bank_name' => 'Guaranty Trust Bank', 'bank_account_number' => '0123456789', 'bank_account_name' => 'SPONSOR LTD'])
            ->assertStatus(422)
            ->assertJsonPath('errors.bank_account_number.0', 'The account name could not be confirmed with the bank right now. Try again shortly.');
    }

    public function test_an_incomplete_account_number_cannot_be_saved(): void
    {
        $this->fakePaystack(Http::response([], 500));

        $this->save(['bank_name' => 'Guaranty Trust Bank', 'bank_account_number' => '012345', 'bank_account_name' => 'SPONSOR LTD'])
            ->assertStatus(422)->assertJsonValidationErrors('bank_account_number');
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'bank/resolve'));
    }

    public function test_a_bank_outside_the_list_is_refused(): void
    {
        $this->fakePaystack(Http::response([], 500));

        $this->save(['bank_name' => 'GTBank', 'bank_account_number' => '0123456789', 'bank_account_name' => 'SPONSOR LTD'])
            ->assertStatus(422)->assertJsonPath('errors.bank_name.0', 'Select the bank from the list.');
    }

    public function test_a_typed_name_is_kept_for_a_bank_without_a_code(): void
    {
        $this->fakePaystack(Http::response([], 500));
        // A bank FMDQ Admin added without a bank code cannot be looked up.
        Bank::create(['name' => 'Community Microfinance Bank', 'code' => null, 'is_active' => true]);

        $this->save(['bank_name' => 'Community Microfinance Bank', 'bank_account_number' => '0123456789', 'bank_account_name' => 'Sponsor Ltd'])
            ->assertSuccessful();
        $this->assertSame('Sponsor Ltd', $this->inputter->institution->fresh()->bank_account_name);
    }

    public function test_a_typed_name_is_kept_when_lookup_is_not_set_up(): void
    {
        config(['services.paystack.secret' => '']);
        $this->save(['bank_name' => 'Guaranty Trust Bank', 'bank_account_number' => '0123456781', 'bank_account_name' => 'Sponsor Limited'])
            ->assertSuccessful();
        $this->assertSame('Sponsor Limited', $this->inputter->institution->fresh()->bank_account_name);
    }
}
