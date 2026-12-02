<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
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
}
