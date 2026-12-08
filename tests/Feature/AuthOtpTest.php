<?php

namespace Tests\Feature;

use App\Models\OtpCode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AuthOtpTest extends TestCase
{
    use RefreshDatabase;

    private function user(array $attrs = []): User
    {
        return User::create($attrs + [
            'type' => 'investor', 'name' => 'Ada', 'email' => 'ada@example.com',
            'password' => Hash::make('Password@1'), 'status' => 'active',
        ]);
    }

    private function challenge(): string
    {
        return $this->postJson('/api/auth/login', ['email' => 'ada@example.com', 'password' => 'Password@1'])
            ->assertOk()->json('data.challenge');
    }

    private function knownCode(User $user): void
    {
        OtpCode::where('user_id', $user->id)->latest('id')->first()->forceFill(['code_hash' => Hash::make('123456')])->save();
    }

    public function test_password_alone_gives_no_token(): void
    {
        $this->user();
        $response = $this->postJson('/api/auth/login', ['email' => 'ada@example.com', 'password' => 'Password@1'])->assertOk();
        $this->assertNull($response->json('data.accessToken'));
    }

    public function test_wrong_password_is_rejected(): void
    {
        $this->user();
        $this->postJson('/api/auth/login', ['email' => 'ada@example.com', 'password' => 'nope'])->assertStatus(401);
    }

    public function test_correct_code_issues_a_working_token(): void
    {
        $user = $this->user();
        $challenge = $this->challenge();
        $this->knownCode($user);

        $token = $this->postJson('/api/auth/otp', ['challenge' => $challenge, 'code' => '123456'])->assertOk()->json('data.accessToken');

        $this->withHeader('Authorization', "Bearer $token")->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.email', 'ada@example.com');
    }

    public function test_wrong_code_gives_no_token(): void
    {
        $user = $this->user();
        $challenge = $this->challenge();
        $this->knownCode($user);

        $response = $this->postJson('/api/auth/otp', ['challenge' => $challenge, 'code' => '000000'])->assertStatus(422);
        $this->assertNull($response->json('data.accessToken'));
    }

    public function test_forged_challenge_is_rejected(): void
    {
        $this->postJson('/api/auth/otp', ['challenge' => 'forged', 'code' => '123456'])->assertStatus(401);
    }

    public function test_disabled_user_token_stops_working(): void
    {
        $user = $this->user();
        $token = auth('api')->login($user);
        $user->forceFill(['status' => 'disabled'])->save();

        $this->withHeader('Authorization', "Bearer $token")->getJson('/api/auth/me')->assertStatus(401);
    }

    public function test_protected_route_needs_a_token(): void
    {
        $this->getJson('/api/auth/me')->assertStatus(401);
    }

    public function test_first_time_user_must_accept_privacy_notice_before_continuing(): void
    {
        $user = $this->user();
        $challenge = $this->challenge();
        $this->knownCode($user);

        $otpResponse = $this->postJson('/api/auth/otp', ['challenge' => $challenge, 'code' => '123456'])
            ->assertOk()
            ->assertJsonPath('data.user.privacyConsentRequired', true)
            ->assertJsonPath('data.user.privacyNoticeVersion', '1.0');

        $token = $otpResponse->json('data.accessToken');

        $this->withHeader('Authorization', "Bearer $token")
            ->postJson('/api/auth/privacy-consent', ['consent' => false])
            ->assertStatus(422)
            ->assertJsonValidationErrors('consent');

        $this->withHeader('Authorization', "Bearer $token")
            ->postJson('/api/auth/privacy-consent', ['consent' => true])
            ->assertOk()
            ->assertJsonPath('data.user.privacyConsentRequired', false)
            ->assertJsonPath('data.user.privacyNoticeVersion', '1.0');

        $fresh = $user->fresh();
        $this->assertNotNull($fresh->privacy_consent_at);
        $this->assertSame('1.0', $fresh->privacy_consent_version);
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.privacy_consent', 'user_id' => $user->id]);

        $this->withHeader('Authorization', "Bearer $token")
            ->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('data.privacyConsentRequired', false);
    }

    /** TC-ACT-008: no module is reachable before consent, only what the consent screen needs. */
    public function test_no_module_opens_until_the_privacy_notice_is_accepted(): void
    {
        $user = $this->user();
        $token = auth('api')->login($user);
        $as = fn () => $this->withHeader('Authorization', "Bearer $token");

        foreach (['/api/investor', '/api/investor/offers', '/api/investor/history', '/api/notifications'] as $module) {
            $as()->getJson($module)->assertStatus(403)->assertJsonPath('data.redirect', '/auth/privacy-consent');
        }
        $as()->patchJson('/api/settings/profile', ['name' => 'Ada L'])->assertStatus(403);
        $as()->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.privacyConsentRequired', true);
        $as()->get('/api/session/ping')->assertNoContent();

        $as()->postJson('/api/auth/privacy-consent', ['consent' => true])->assertOk();

        $as()->getJson('/api/notifications')->assertOk();
        $as()->getJson('/api/investor')->assertOk();
    }

    public function test_a_new_notice_version_asks_for_consent_again(): void
    {
        $user = $this->user(['privacy_consent_at' => now()->subYear(), 'privacy_consent_version' => '1.0']);
        $token = auth('api')->login($user);
        config(['eoffering.privacy_notice_version' => '2.0']);

        $this->withHeader('Authorization', "Bearer $token")->getJson('/api/notifications')
            ->assertStatus(403)->assertJsonPath('data.redirect', '/auth/privacy-consent');
        $this->withHeader('Authorization', "Bearer $token")->getJson('/api/auth/me')
            ->assertJsonPath('data.privacyConsentRequired', true)->assertJsonPath('data.privacyNoticeVersion', '2.0');
    }

    public function test_signing_out_works_without_consent(): void
    {
        $token = auth('api')->login($this->user());

        $this->withHeader('Authorization', "Bearer $token")->postJson('/api/auth/logout')->assertOk();
    }
}
