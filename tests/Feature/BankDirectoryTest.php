<?php

namespace Tests\Feature;

use App\Models\Bank;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\BuildsPlatform;
use Tests\TestCase;

/**
 * Bank list and account-name lookup (Paystack) behind the platform's own endpoints.
 */
class BankDirectoryTest extends TestCase
{
    use BuildsPlatform;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withHeaders(['Accept' => 'application/json']);
        Cache::flush();
        config(['services.paystack.secret' => 'sk_test_example', 'services.paystack.url' => 'https://paystack.test']);
    }

    private function fakeBanks(): array
    {
        return ['paystack.test/bank?*' => Http::response(['status' => true, 'data' => [
            ['name' => 'Zenith Bank', 'code' => '057', 'active' => true, 'is_deleted' => false],
            ['name' => 'Guaranty Trust Bank', 'code' => '058', 'active' => true, 'is_deleted' => false],
            ['name' => 'Zenith Bank', 'code' => '057', 'active' => true, 'is_deleted' => false],
            ['name' => 'Closed Bank', 'code' => '999', 'active' => false, 'is_deleted' => false],
            ['name' => 'Removed Bank', 'code' => '998', 'active' => true, 'is_deleted' => true],
        ]])];
    }

    public function test_banks_are_listed_once_each_in_name_order_and_cached(): void
    {
        Http::fake($this->fakeBanks());
        $user = $this->retailInvestor();

        $data = $this->actingAs($user)->get(route('banks.index'))->assertOk()->json('data');
        $this->assertSame([['name' => 'Guaranty Trust Bank', 'code' => '058'], ['name' => 'Zenith Bank', 'code' => '057']], $data['banks']);
        $this->assertTrue($data['lookup']);

        $this->actingAs($user)->get(route('banks.index'))->assertOk();
        Http::assertSentCount(1);
    }

    public function test_an_account_number_is_resolved_to_its_name_with_the_secret_key(): void
    {
        Http::fake($this->fakeBanks() + [
            'paystack.test/bank/resolve*' => Http::response(['status' => true, 'data' => ['account_number' => '0123456789', 'account_name' => 'JANE DOE', 'bank_id' => 9]]),
        ]);

        $this->actingAs($this->retailInvestor())
            ->get(route('banks.resolve', ['account_number' => '0123456789', 'bank_code' => '058']))
            ->assertOk()->assertJsonPath('data.account_name', 'JANE DOE');

        Http::assertSent(function (Request $request) {
            return str_contains($request->url(), '/bank/resolve')
                && $request['account_number'] === '0123456789' && $request['bank_code'] === '058'
                && $request->hasHeader('Authorization', 'Bearer sk_test_example');
        });
    }

    public function test_an_unknown_account_and_a_paystack_outage_give_different_messages(): void
    {
        Http::fake($this->fakeBanks() + [
            'paystack.test/bank/resolve*' => Http::sequence()
                ->push(['status' => false, 'message' => 'Could not resolve account name.'], 422)
                ->push(['status' => false, 'message' => 'Invalid key'], 401),
        ]);
        $user = $this->retailInvestor();

        $this->actingAs($user)->get(route('banks.resolve', ['account_number' => '0123456789', 'bank_code' => '058']))
            ->assertJsonValidationErrors(['account_number' => 'No account was found']);
        $this->actingAs($user)->get(route('banks.resolve', ['account_number' => '0123456780', 'bank_code' => '058']))
            ->assertJsonValidationErrors(['account_number' => 'could not be checked right now']);
    }

    public function test_bad_input_never_reaches_paystack(): void
    {
        Http::fake($this->fakeBanks());
        $user = $this->retailInvestor();

        $this->actingAs($user)->get(route('banks.resolve', ['account_number' => '12345', 'bank_code' => '058']))->assertJsonValidationErrors('account_number');
        $this->actingAs($user)->get(route('banks.resolve', ['account_number' => '0123456789', 'bank_code' => '000']))->assertJsonValidationErrors('bank_code');
        Http::assertNotSent(function (Request $request) {
            return str_contains($request->url(), '/bank/resolve');
        });
    }

    public function test_without_a_key_the_list_still_loads_and_lookup_is_reported_off(): void
    {
        config(['services.paystack.secret' => null]);
        Http::fake($this->fakeBanks());
        $user = $this->retailInvestor();

        $this->actingAs($user)->get(route('banks.index'))->assertOk()->assertJsonPath('data.lookup', false)->assertJsonCount(2, 'data.banks');
        $this->actingAs($user)->get(route('banks.resolve', ['account_number' => '0123456789', 'bank_code' => '058']))
            ->assertJsonValidationErrors(['account_number' => 'not available']);
    }

    public function test_a_paystack_outage_gives_an_empty_list_and_signed_out_users_are_refused(): void
    {
        Http::fake(['paystack.test/*' => Http::response([], 500)]);

        $this->get(route('banks.index'))->assertUnauthorized();
        $this->actingAs($this->retailInvestor())->get(route('banks.index'))->assertOk()->assertJsonPath('data.banks', []);
    }

    private function admin(): User
    {
        return User::factory()->create(['type' => User::TYPE_ADMIN, 'access_level' => User::INPUTTER]);
    }

    public function test_banks_the_admin_maintains_join_the_paystack_list(): void
    {
        Http::fake($this->fakeBanks());
        $admin = $this->admin();

        // A bank Paystack does not have, with no code: listed, account name typed by hand.
        $this->actingAs($admin)->post(route('admin.banks.store'), ['name' => '  Alpha   Microfinance Bank ', 'code' => '', 'is_active' => true])->assertOk();
        // A bank Paystack does not have, with a code: listed and looked up with that code.
        $this->actingAs($admin)->post(route('admin.banks.store'), ['name' => 'New Digital Bank', 'code' => '50999', 'is_active' => true])->assertOk();
        // Same name as a Paystack bank, no code: one entry, Paystack's code kept.
        $this->actingAs($admin)->post(route('admin.banks.store'), ['name' => 'zenith bank', 'code' => null, 'is_active' => true])->assertOk();

        $banks = $this->actingAs($this->retailInvestor())->get(route('banks.index'))->assertOk()->json('data.banks');
        $this->assertSame([
            ['name' => 'Alpha Microfinance Bank', 'code' => ''],
            ['name' => 'Guaranty Trust Bank', 'code' => '058'],
            ['name' => 'New Digital Bank', 'code' => '50999'],
            ['name' => 'zenith bank', 'code' => '057'],
        ], $banks);
        $this->assertDatabaseHas('audit_logs', ['action' => 'bank.created', 'user_id' => $admin->id]);
    }

    public function test_an_admin_bank_code_is_accepted_for_the_account_lookup(): void
    {
        Http::fake($this->fakeBanks() + [
            'paystack.test/bank/resolve*' => Http::response(['status' => true, 'data' => ['account_name' => 'JOHN DOE']]),
        ]);
        Bank::create(['name' => 'New Digital Bank', 'code' => '50999']);

        $this->actingAs($this->retailInvestor())
            ->get(route('banks.resolve', ['account_number' => '0123456789', 'bank_code' => '50999']))
            ->assertOk()->assertJsonPath('data.account_name', 'JOHN DOE');
    }

    public function test_an_inactive_admin_bank_is_left_out_along_with_the_paystack_bank_of_that_name(): void
    {
        Http::fake($this->fakeBanks());
        $admin = $this->admin();
        $bank = Bank::create(['name' => 'Zenith Bank', 'is_active' => true]);

        $this->actingAs($admin)->put(route('admin.banks.update', $bank), ['name' => 'Zenith Bank', 'code' => '', 'is_active' => false])->assertOk();
        $user = $this->retailInvestor();
        $this->assertSame([['name' => 'Guaranty Trust Bank', 'code' => '058']], $this->actingAs($user)->get(route('banks.index'))->json('data.banks'));
        $this->actingAs($user)->get(route('banks.resolve', ['account_number' => '0123456789', 'bank_code' => '057']))->assertJsonValidationErrors('bank_code');

        // Removing the admin entry gives the Paystack bank back.
        $this->actingAs($admin)->delete(route('admin.banks.destroy', $bank))->assertOk();
        $this->assertCount(2, $this->actingAs($user)->get(route('banks.index'))->json('data.banks'));
    }

    public function test_admin_banks_remain_when_paystack_is_down(): void
    {
        Http::fake(['paystack.test/*' => Http::response([], 500)]);
        Bank::create(['name' => 'Alpha Microfinance Bank']);

        $this->actingAs($this->retailInvestor())->get(route('banks.index'))->assertOk()
            ->assertJsonPath('data.banks', [['name' => 'Alpha Microfinance Bank', 'code' => '']]);
    }

    public function test_the_admin_screen_lists_both_sources_and_is_closed_to_other_roles(): void
    {
        Http::fake($this->fakeBanks());
        $admin = $this->admin();
        Bank::create(['name' => 'Zenith Bank']);
        Bank::create(['name' => 'Alpha Microfinance Bank']);

        $data = $this->actingAs($admin)->get(route('admin.banks.index'))->assertOk()->json('data');
        $this->assertCount(2, $data['paystackBanks']);
        $this->assertSame(['Alpha Microfinance Bank', 'Zenith Bank'], array_column($data['banks'], 'name'));
        $this->assertSame([false, true], array_column($data['banks'], 'in_paystack'));
        $this->assertSame([null, '057'], array_column($data['banks'], 'lookup_code'));

        // The same name twice, in any letter case, and a malformed code are refused.
        $this->actingAs($admin)->post(route('admin.banks.store'), ['name' => 'ZENITH BANK', 'is_active' => true])->assertJsonValidationErrors('name');
        $this->actingAs($admin)->post(route('admin.banks.store'), ['name' => 'Beta Bank', 'code' => '05 8!', 'is_active' => true])->assertJsonValidationErrors('code');

        $investor = $this->retailInvestor();
        $this->actingAs($investor)->get(route('admin.banks.index'))->assertForbidden();
        $this->actingAs($investor)->post(route('admin.banks.store'), ['name' => 'Beta Bank', 'is_active' => true])->assertForbidden();
    }

    public function test_retail_onboarding_lists_banks_and_looks_an_account_up_only_with_a_verified_bvn(): void
    {
        Http::fake($this->fakeBanks() + [
            'paystack.test/bank/resolve*' => Http::response(['status' => true, 'data' => ['account_number' => '0123456789', 'account_name' => 'JANE DOE']]),
        ]);
        $account = ['account_number' => '0123456789', 'bank_code' => '058'];

        // No signed-in user on the onboarding form.
        $this->getJson('/api/onboarding/banks')->assertOk()->assertJsonCount(2, 'data.banks');

        $this->postJson('/api/onboarding/banks/resolve', $account)->assertJsonValidationErrors('verification');
        $this->postJson('/api/onboarding/banks/resolve', $account + ['verification' => 'made-up'])->assertJsonValidationErrors('verification');
        $expired = Crypt::encrypt(['record' => ['bvn' => '22222222222'], 'at' => now()->subHour()->getTimestamp()]);
        $this->postJson('/api/onboarding/banks/resolve', $account + ['verification' => $expired])->assertJsonValidationErrors('verification');

        $token = Crypt::encrypt(['record' => ['bvn' => '22222222222'], 'at' => now()->getTimestamp()]);
        $this->postJson('/api/onboarding/banks/resolve', $account + ['verification' => $token])
            ->assertOk()->assertJsonPath('data.account_name', 'JANE DOE');
    }
}
