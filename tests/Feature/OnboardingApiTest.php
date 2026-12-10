<?php

namespace Tests\Feature;

use App\Models\Institution;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\PlatformNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class OnboardingApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('documents');
        Notification::fake();
    }

    private function staff(string $type = 'admin', array $attrs = []): User
    {
        return User::create($attrs + ['type' => $type, 'name' => 'Staff', 'email' => $type . uniqid() . '@fmdq.test', 'password' => Hash::make('x'), 'status' => 'active', 'privacy_consent_at' => now(), 'privacy_consent_version' => config('eoffering.privacy_notice_version')]);
    }

    private function bearer(User $user): self
    {
        return $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($user));
    }

    private function tspPayload(array $users): array
    {
        return [
            'name' => 'New Securities', 'email' => 'ops@new.test', 'consent' => true, 'registration_number' => 'FMDQ/TSP/001',
            'proof' => UploadedFile::fake()->create('cert.pdf', 50, 'application/pdf'),
            'users' => $users,
        ];
    }

    private function bothLevels(): array
    {
        return [
            ['name' => 'A', 'email' => 'a@new.test', 'access_level' => 'inputter'],
            ['name' => 'B', 'email' => 'b@new.test', 'access_level' => 'authoriser'],
        ];
    }

    public function test_four_account_types_are_offered(): void
    {
        $this->getJson('/api/onboarding/account-types')->assertOk()->assertJsonCount(4, 'data.accountTypes');
    }

    public function test_regulator_self_registration_follows_the_admin_switch(): void
    {
        $body = ['consent' => true, 'regulator_body' => 'SEC', 'name' => 'Rev', 'email' => 'self@sec.test', 'phone' => '0803'];

        $this->bearer($this->staff())->putJson('/api/admin/settings', [
            'fmdq_admin_review_enabled' => false, 'platform_fee_enabled' => false, 'platform_fee_amount' => 0,
            'regulator_self_registration_enabled' => false,
        ])->assertOk();
        $this->assertFalse(Setting::get('regulator_self_registration_enabled'));

        $this->getJson('/api/onboarding/account-types')->assertOk()->assertJsonCount(4, 'data.accountTypes')->assertJsonPath('data.regulatorSelfRegistration', false);
        $this->postJson('/api/onboarding/regulator', $body)->assertStatus(403);
        $this->assertDatabaseMissing('users', ['email' => 'self@sec.test']);

        Setting::put('regulator_self_registration_enabled', true);
        $this->postJson('/api/onboarding/regulator', $body)->assertOk();
        $this->assertDatabaseHas('users', ['email' => 'self@sec.test', 'status' => User::STATUS_PENDING]);
    }

    public function test_admin_profiles_a_regulator_who_is_emailed_a_login_link(): void
    {
        // Works with self-registration off: it is the only way in then.
        Setting::put('regulator_self_registration_enabled', false);
        $admin = $this->staff();

        $this->bearer($admin)->postJson('/api/admin/regulators', [
            'regulator_body' => 'CBN', 'name' => 'Ngozi Bello', 'email' => 'Ngozi@cbn.test', 'phone' => '08030000000',
        ])->assertOk();

        $user = User::where('email', 'ngozi@cbn.test')->firstOrFail();
        $this->assertSame(User::TYPE_REGULATOR, $user->type);
        $this->assertSame(User::STATUS_ACTIVE, $user->status);
        $this->assertSame('CBN', $user->institution->regulator_body);
        $this->assertSame(Institution::STATUS_APPROVED, $user->institution->status);
        Notification::assertSentTo($user, PlatformNotification::class, function ($n) {
            return str_contains((string) $n->url, '/auth/reset-password?token=');
        });
    }

    public function test_regulator_profile_needs_every_field_and_an_unused_email(): void
    {
        $admin = $this->staff();
        $taken = $this->staff('investor', ['email' => 'taken@x.test']);

        $this->bearer($admin)->postJson('/api/admin/regulators', [])
            ->assertStatus(422)->assertJsonValidationErrors(['regulator_body', 'name', 'email', 'phone']);
        $this->postJson('/api/admin/regulators', ['regulator_body' => 'FRC', 'name' => 'A', 'email' => 'a@frc.test', 'phone' => '0803'])
            ->assertStatus(422)->assertJsonValidationErrors('regulator_body');

        $this->postJson('/api/admin/regulators', ['regulator_body' => 'SEC', 'name' => 'A', 'email' => $taken->email, 'phone' => '0803'])
            ->assertStatus(422)->assertJsonValidationErrors(['email' => 'This email address is already registered.']);
        $this->assertSame(0, Institution::where('type', 'regulator')->count());

        $this->bearer($this->staff('investor'))->postJson('/api/admin/regulators', [])->assertStatus(403);
    }

    public function test_tsp_needs_consent(): void
    {
        $payload = $this->tspPayload($this->bothLevels());
        unset($payload['consent']);

        $this->postJson('/api/onboarding/tsp', $payload)->assertStatus(422)->assertJsonValidationErrors('consent');
    }

    public function test_tsp_needs_an_inputter_and_an_authoriser(): void
    {
        $this->postJson('/api/onboarding/tsp', $this->tspPayload([
            ['name' => 'A', 'email' => 'a@new.test', 'access_level' => 'inputter'],
            ['name' => 'B', 'email' => 'b@new.test', 'access_level' => 'inputter'],
        ]))->assertStatus(422)->assertJsonValidationErrors('users');
    }

    public function test_valid_tsp_request_is_pending_until_reviewed(): void
    {
        $this->postJson('/api/onboarding/tsp', $this->tspPayload($this->bothLevels()))->assertOk()->assertJsonPath('data.kind', 'tsp');

        $institution = Institution::where('type', 'tsp')->firstOrFail();
        $this->assertSame(Institution::STATUS_PENDING, $institution->status);
        $this->assertNotNull($institution->privacy_consent_at);
        $this->assertSame(2, $institution->users()->where('status', User::STATUS_PENDING)->count());
    }

    public function test_institution_name_rejects_html_and_script_characters_and_accepts_normal_punctuation(): void
    {
        $badPayload = $this->tspPayload($this->bothLevels());
        $badPayload['name'] = '<script>alert(1)</script>';

        $this->postJson('/api/onboarding/tsp', $badPayload)
            ->assertStatus(422)
            ->assertJsonValidationErrors('name')
            ->assertJsonPath('errors.name.0', 'Institution name contains invalid characters.');

        $goodPayload = $this->tspPayload($this->bothLevels());
        $goodPayload['name'] = "Acme & Co. (Nigeria) Ltd., O'Brien - 2/RM";

        $this->postJson('/api/onboarding/tsp', $goodPayload)->assertOk();
    }

    public function test_admin_approval_activates_users_and_links_to_the_vue_app(): void
    {
        $institution = Institution::create(['type' => 'regulator', 'regulator_body' => 'SEC', 'name' => 'SEC', 'email' => 's@sec.test']);
        $reviewer = $institution->users()->create(['type' => 'regulator', 'name' => 'Rev', 'email' => 'rev@sec.test', 'status' => 'pending']);

        $this->bearer($this->staff())->postJson("/api/admin/onboarding/{$institution->id}/approve")->assertOk();

        $this->assertSame(User::STATUS_ACTIVE, $reviewer->fresh()->status);
        Notification::assertSentTo($reviewer, PlatformNotification::class, function ($n) {
            return str_contains((string) $n->url, '/auth/reset-password?token=');
        });
        // The institution's own address (not a user's) is told the outcome too, without a login link.
        Notification::assertSentOnDemand(PlatformNotification::class, function ($n, $channels, $to) {
            return $to->routes['mail'] === 's@sec.test'
                && str_contains($n->title, 'approved')
                && $n->url === null
                && ! array_key_exists('button', $n->options);
        });
    }

    public function test_frontend_url_uses_https_for_non_local_hosts(): void
    {
        config(['app.frontend_url' => 'http://101-php-01.fmdqgroup.com/eoffering']);

        $this->assertSame('https://101-php-01.fmdqgroup.com/eoffering/auth/login', frontendUrl('/auth/login'));

        config(['app.frontend_url' => 'http://localhost:5173']);

        $this->assertSame('http://localhost:5173/auth/login', frontendUrl('/auth/login'));
    }

    public function test_rejected_users_are_archived_and_can_register_again(): void
    {
        $this->postJson('/api/onboarding/tsp', $this->tspPayload($this->bothLevels()))->assertOk();
        $institution = Institution::where('type', 'tsp')->firstOrFail();
        $applicant = $institution->users()->firstOrFail();

        $this->bearer($this->staff())
            ->postJson("/api/admin/onboarding/{$institution->id}/reject", ['reason' => 'Proof of registration is unreadable.'])
            ->assertOk();

        // Moved out of users, kept in the archive, and still told why.
        $this->assertSame(Institution::STATUS_REJECTED, $institution->fresh()->status);
        $this->assertDatabaseMissing('users', ['email' => 'a@new.test']);
        $this->assertDatabaseHas('rejected_onboarding_users', ['institution_id' => $institution->id, 'email' => 'a@new.test', 'access_level' => 'inputter']);
        // Addressed on demand: the User rows are gone by the time the queued mail runs.
        Notification::assertSentOnDemand(PlatformNotification::class, function ($n, $channels, $to) use ($applicant) {
            return $to->routes['mail'] === $applicant->email && str_contains($n->message, 'unreadable');
        });
        // The institution's own address is told the outcome too.
        Notification::assertSentOnDemand(PlatformNotification::class, function ($n, $channels, $to) {
            return $to->routes['mail'] === 'ops@new.test' && str_contains($n->title, 'not approved');
        });

        // The admin record still lists the archived users.
        $this->bearer($this->staff())->getJson("/api/admin/onboarding/{$institution->id}")
            ->assertOk()->assertJsonCount(2, 'data.institution.users')->assertJsonPath('data.institution.users.0.status', 'rejected');

        // Same emails register again as a new pending request.
        $this->postJson('/api/onboarding/tsp', $this->tspPayload($this->bothLevels()))->assertOk();
        $this->assertSame(2, User::whereIn('email', ['a@new.test', 'b@new.test'])->where('status', User::STATUS_PENDING)->count());
    }

    public function test_rejected_institution_registration_number_can_be_reused(): void
    {
        Institution::create(['type' => 'qii', 'name' => 'Old QII', 'email' => 'q@old.test', 'registration_number' => 'RC123', 'status' => Institution::STATUS_REJECTED]);

        $this->postJson('/api/onboarding/institutional', [
            'consent' => true, 'category' => 'qii', 'name' => 'New QII', 'registration_number' => 'RC123', 'email' => 'q@new.test',
            'certificate' => UploadedFile::fake()->create('cac.pdf', 50, 'application/pdf'),
            'users' => $this->bothLevels(),
        ])->assertOk();
    }

    public function test_institutional_representatives_have_no_access_level(): void
    {
        // One representative, no Inputter / Authoriser: that split applies to TSPs only.
        $this->postJson('/api/onboarding/institutional', [
            'consent' => true, 'category' => 'non_qii', 'name' => 'Rep Ltd', 'registration_number' => 'RC777', 'email' => 'info@rep.test',
            'certificate' => UploadedFile::fake()->create('cac.pdf', 50, 'application/pdf'),
            'users' => [['name' => 'Ada Rep', 'email' => 'ada@rep.test', 'access_level' => 'authoriser']],
        ])->assertOk();

        $this->assertNull(User::where('email', 'ada@rep.test')->value('access_level'));

        $this->postJson('/api/onboarding/institutional', [
            'consent' => true, 'category' => 'qii', 'name' => 'No Rep Ltd', 'registration_number' => 'RC778', 'email' => 'info@norep.test',
            'certificate' => UploadedFile::fake()->create('cac.pdf', 50, 'application/pdf'),
            'users' => [],
        ])->assertStatus(422)->assertJsonValidationErrors('users');
    }

    public function test_with_the_cac_check_enforced_only_a_verified_institution_can_submit(): void
    {
        config(['services.cac.driver' => 'cac', 'services.cac.enforce' => true]);
        $company = ['approvedName' => 'CAVIDEL LIMITED', 'rcNumber' => '1235440', 'classificationName' => 'COMPANY', 'status' => 'ACTIVE'];
        $none = ['status' => 200, 'data' => [], 'success' => true];
        $found = ['status' => 200, 'data' => [$company], 'success' => true];
        \Illuminate\Support\Facades\Http::fake([
            '*' => \Illuminate\Support\Facades\Http::sequence()
                ->push($none)->push($none)     // 1: neither found
                ->push($none)->push($found)    // 2: name found under another RC number
                ->push($found)                 // 3: RC number found under another name
                ->push([], 500)                // 4: CAC down
                ->push($found),                // 5: both match
        ]);
        $n = 0;
        $submit = function (string $name, string $rc) use (&$n) {
            $n++;

            return $this->postJson('/api/onboarding/institutional', [
                'consent' => true, 'category' => 'qii', 'email' => "office{$n}@cavidel.test", 'name' => $name, 'registration_number' => $rc,
                'certificate' => UploadedFile::fake()->create('cac.pdf', 50, 'application/pdf'),
                'users' => [['name' => 'Ada Rep', 'email' => "rep{$n}@cavidel.test"]],
            ]);
        };

        $submit('Nothing Like It Ltd', '9999999')->assertStatus(422)->assertJsonValidationErrors(['registration_number' => 'Neither this RC number']);
        $submit('Cavidel Limited', '9999999')->assertStatus(422)->assertJsonValidationErrors(['registration_number' => 'different RC number']);
        $submit('Cavidel Partners', 'RC 1235440')->assertStatus(422)->assertJsonValidationErrors(['name' => 'CAVIDEL LIMITED']);
        $submit('Cavidel Limited', '1235440')->assertStatus(422)->assertJsonValidationErrors(['registration_number' => 'could not be reached']);
        $this->assertSame(0, Institution::where('email', 'like', 'office%@cavidel.test')->count());

        $submit('Cavidel Ltd', 'RC-1235440')->assertOk();
        $this->assertSame('verified', Institution::where('name', 'Cavidel Ltd')->firstOrFail()->cacLookups()->first()->result);
    }

    public function test_cac_register_checks_rc_number_and_name_and_admin_can_refresh(): void
    {
        // Not enforced: every request goes through, with what CAC said kept for the reviewer.
        config(['services.cac.driver' => 'cac', 'services.cac.enforce' => false]);
        $company = ['approvedName' => 'CAVIDEL LIMITED', 'rcNumber' => '1235440', 'companyRegistrationDate' => '2015-01-12T01:00:00Z', 'classificationName' => 'COMPANY', 'status' => 'INACTIVE'];
        $none = ['status' => 200, 'data' => [], 'success' => true];
        $found = ['status' => 200, 'data' => [$company], 'success' => true];
        \Illuminate\Support\Facades\Http::fake([
            '*' => \Illuminate\Support\Facades\Http::sequence()
                ->push($none)->push($none)     // 1: RC search, then name search: nothing
                ->push($none)->push($found)    // 2: RC unknown, name found
                ->push($found)                 // 3: RC found (no name search)
                ->push($found)                 // 4: RC and name found
                ->push(['status' => 200, 'data' => [['status' => 'ACTIVE'] + $company], 'success' => true]),
        ]);
        $n = 0;
        $payload = function (array $over) use (&$n) {
            $n++;

            return $over + [
                'consent' => true, 'category' => 'qii', 'email' => "info{$n}@cavidel.test",
                'certificate' => UploadedFile::fake()->create('cac.pdf', 50, 'application/pdf'),
                'users' => [['name' => 'Ada Rep', 'email' => "ada{$n}@cavidel.test"]],
            ];
        };
        $resultFor = function (string $name) {
            return Institution::where('name', $name)->firstOrFail()->cacLookups()->first()->result;
        };

        // 1. CAC knows neither the RC number nor the name: accepted, flagged for the reviewer.
        $this->postJson('/api/onboarding/institutional', $payload(['name' => 'Nothing Like It Ltd', 'registration_number' => '8888888']))->assertOk();
        $this->assertSame('not_found', $resultFor('Nothing Like It Ltd'));

        // 2. Name known, RC number not: accepted, flagged for the reviewer.
        $this->postJson('/api/onboarding/institutional', $payload(['name' => 'Cavidel Limited', 'registration_number' => '9999999']))->assertOk();
        $this->assertSame('rc_mismatch', $resultFor('Cavidel Limited'));

        // 3. RC number known, name not: accepted, flagged.
        $this->postJson('/api/onboarding/institutional', $payload(['name' => 'Cavidel Partners', 'registration_number' => 'RC 1235440']))->assertOk();
        $this->assertSame('name_mismatch', $resultFor('Cavidel Partners'));

        // 4. Both match ("Ltd" for "Limited", an "RC" prefix); the search is stored for the admin.
        $this->postJson('/api/onboarding/institutional', $payload(['name' => 'Cavidel Ltd.', 'registration_number' => 'RC1235440']))->assertOk();
        $institution = Institution::where('name', 'Cavidel Ltd.')->firstOrFail();
        $this->assertSame('verified', $resultFor('Cavidel Ltd.'));

        // The admin fetches the latest record: a new search, newest first, now Active.
        $admin = $this->staff();
        $this->bearer($admin)->postJson("/api/admin/onboarding/{$institution->id}/cac")->assertOk()
            ->assertJsonPath('data.cac.0.company.status', 'ACTIVE')
            ->assertJsonPath('data.cac.0.searched_by_name', $admin->name)
            ->assertJsonPath('data.cac.1.searched_by_name', null);
        $this->bearer($admin)->getJson("/api/admin/onboarding/{$institution->id}")->assertOk()->assertJsonCount(2, 'data.cac');
    }

    public function test_onboarding_review_is_admin_only(): void
    {
        $this->bearer($this->staff('investor'))->getJson('/api/admin/onboarding')->assertStatus(403);
    }

    public function test_activation_link_sets_a_password(): void
    {
        $user = $this->staff('investor', ['password' => null, 'email' => 'new@x.test']);
        $token = \Illuminate\Support\Facades\Password::broker()->createToken($user);

        $this->postJson('/api/auth/reset-password', [
            'token' => $token, 'email' => 'new@x.test', 'password' => 'Str0ng!Pass#21', 'password_confirmation' => 'Str0ng!Pass#21',
        ])->assertOk();

        $this->assertTrue(Hash::check('Str0ng!Pass#21', $user->fresh()->password));
    }

    public function test_activation_link_stays_valid_for_24_hours_and_expires_after(): void
    {
        $institution = Institution::create(['type' => 'tsp', 'name' => 'Demo TSP', 'email' => 'ops@tsp.test']);
        $user = $institution->users()->create(['type' => 'tsp', 'access_level' => 'inputter', 'name' => 'Inputter', 'email' => 'in@tsp.test', 'status' => 'pending']);

        $this->bearer($this->staff())->postJson("/api/admin/onboarding/{$institution->id}/approve")->assertOk();

        $url = null;
        Notification::assertSentTo($user, PlatformNotification::class, function ($n) use (&$url) {
            $url = $n->url;

            return str_contains($n->message, '24 hours');
        });
        parse_str((string) parse_url((string) $url, PHP_URL_QUERY), $query);
        $token = $query['token'] ?? '';

        // Still valid after 23 hours (well past the old 1-hour expiry).
        $this->travel(23)->hours();
        $this->postJson('/api/auth/reset-password', [
            'token' => $token, 'email' => 'in@tsp.test', 'password' => 'Str0ng!Pass#21', 'password_confirmation' => 'Str0ng!Pass#21',
        ])->assertOk();

        // A fresh token expires once 24 hours have passed.
        $expiredToken = \Illuminate\Support\Facades\Password::broker()->createToken($user->fresh());
        $this->travel(1441)->minutes();
        $this->postJson('/api/auth/reset-password', [
            'token' => $expiredToken, 'email' => 'in@tsp.test', 'password' => 'Str0ng!Pass#22', 'password_confirmation' => 'Str0ng!Pass#22',
        ])->assertStatus(422)->assertJsonPath('message', 'This link is invalid or has expired. Request a new one.');
    }

    public function test_forgot_password_does_not_reveal_whether_an_account_exists(): void
    {
        $this->staff('investor', ['email' => 'known@x.test']);

        $known = $this->postJson('/api/auth/forgot-password', ['email' => 'known@x.test'])->assertOk()->json('message');
        $unknown = $this->postJson('/api/auth/forgot-password', ['email' => 'nobody@x.test'])->assertOk()->json('message');

        $this->assertSame($known, $unknown);
    }

    public function test_retail_needs_a_verified_bvn_token(): void
    {
        $body = ['email' => 'ife@x.test', 'phone' => '0803', 'terms' => true];

        $this->postJson('/api/onboarding/retail', $body + ['verification' => 'forged'])->assertStatus(422)->assertJsonValidationErrors('verification');

        $stale = Crypt::encrypt(['record' => ['first_name' => 'I', 'last_name' => 'O', 'bvn' => '22212345678'], 'at' => now()->subHour()->getTimestamp()]);
        $this->postJson('/api/onboarding/retail', $body + ['verification' => $stale])->assertStatus(422)->assertJsonValidationErrors('verification');
    }

    public function test_igree_step_one_takes_names_and_an_unused_email_before_the_consent_page(): void
    {
        config(['services.igree.driver' => 'igree', 'services.igree.api' => 'https://igree.test/api', 'services.igree.url' => 'https://igree.test/consent']);
        \Illuminate\Support\Facades\Http::fake(['igree.test/api/merchant/token' => \Illuminate\Support\Facades\Http::response(['token' => 'abc'])]);
        $this->staff('admin', ['email' => 'used@x.test']);

        $this->postJson('/api/onboarding/retail/verify', ['consent' => true])
            ->assertJsonValidationErrors(['first_name', 'last_name', 'email']);
        $this->postJson('/api/onboarding/retail/verify', ['consent' => true, 'first_name' => 'Ife', 'last_name' => 'Ola', 'email' => 'used@x.test'])
            ->assertJsonValidationErrors('email');

        $redirect = $this->postJson('/api/onboarding/retail/verify', ['consent' => true, 'first_name' => 'Ife', 'last_name' => 'Ola', 'email' => 'ife@x.test'])
            ->assertOk()->json('data.redirect');
        $this->assertStringStartsWith('https://igree.test/consent?token=abc', $redirect);
    }

    public function test_bvn_record_returned_on_the_igree_redirect_opens_step_two(): void
    {
        $record = ['bvn' => '22212345678', 'first_name' => 'Ife', 'surname' => 'Ola', 'email' => 'ife@x.test', 'phone_number2' => '07010000000'];

        $this->postJson('/api/onboarding/retail/fetch', ['bvn_data' => base64_encode(json_encode($record))])
            ->assertOk()
            ->assertJsonPath('data.verified.first_name', 'Ife')
            ->assertJsonPath('data.verified.last_name', 'Ola')
            ->assertJsonPath('data.verified.email', 'ife@x.test')
            ->assertJsonPath('data.verified.bvn', '222*****678');

        $this->postJson('/api/onboarding/retail/fetch', ['bvn_data' => 'not-base64-json'])->assertJsonValidationErrors('bvn');
        $this->postJson('/api/onboarding/retail/fetch', [])->assertJsonValidationErrors(['code', 'bvn_data']);
    }

    public function test_retail_onboarding_completes_and_never_returns_the_full_bvn(): void
    {
        $verified = $this->postJson('/api/onboarding/retail/verify', ['consent' => true, 'bvn' => '22212345678', 'first_name' => 'Ife', 'last_name' => 'Ola'])->assertOk();
        $this->assertStringNotContainsString('22212345678', json_encode($verified->json('data.verified')));

        $this->postJson('/api/onboarding/retail', [
            'verification' => $verified->json('data.verification'), 'email' => 'ife@x.test', 'phone' => '0803', 'terms' => true,
        ])->assertOk();

        $this->assertDatabaseHas('users', ['email' => 'ife@x.test', 'type' => 'investor']);
    }

    private function approvedTsp(): User
    {
        $institution = Institution::create(['type' => 'tsp', 'name' => 'Sponsor', 'email' => 't@s.test', 'status' => 'approved']);

        return $institution->users()->create(['type' => 'tsp', 'access_level' => 'inputter', 'name' => 'In', 'email' => 'in@s.test', 'status' => 'active', 'privacy_consent_at' => now(), 'privacy_consent_version' => config('eoffering.privacy_notice_version')]);
    }

    public function test_fee_disabled_registration_gives_full_access(): void
    {
        Setting::put('platform_fee_enabled', false);
        $user = $this->approvedTsp();

        $this->bearer($user)->getJson('/api/tsp/access-check')->assertStatus(403);

        $this->putJson('/api/tsp/registration', [
            'registered_name' => 'Sponsor Ltd', 'registered_address' => '1 Road', 'contact_name' => 'C', 'contact_role' => 'Ops', 'contact_phone' => '0803',
            'bank_name' => 'Zenith Bank', 'bank_account_name' => 'Sponsor Ltd', 'bank_account_number' => '1029384756',
        ])->assertOk();

        $this->getJson('/api/tsp/access-check')->assertOk();
    }

    public function test_tsp_cannot_touch_another_institutions_invoice(): void
    {
        $other = Institution::create(['type' => 'tsp', 'name' => 'Other', 'email' => 'o@s.test', 'status' => 'approved']);
        $invoice = $other->feeInvoices()->create([
            'reference' => 'FEE-1', 'period_start' => now(), 'period_end' => now()->addYear(), 'due_date' => now()->addMonth(), 'amount' => 100,
        ]);

        $this->bearer($this->approvedTsp())->getJson("/api/tsp/registration/fee/{$invoice->id}/receipt")->assertStatus(403);
    }

    public function test_tsp_registration_rejects_script_and_sql_characters_and_accepts_valid_details(): void
    {
        $user = $this->approvedTsp();

        $this->bearer($user)->putJson('/api/tsp/registration', [
            'registered_name' => 'Sponsor Ltd',
            'registered_address' => '<script>alert(1)</script>',
            'contact_name' => '<script>alert(1)</script>',
            'contact_role' => "'1' = 1",
            'contact_phone' => '08012345678',
            'bank_name' => 'Guaranty Trust Bank',
            'bank_account_name' => 'Sponsor Ltd',
            'bank_account_number' => '0123456789',
        ])->assertStatus(422)->assertJsonValidationErrors(['registered_address', 'contact_name', 'contact_role']);

        $this->bearer($user)->putJson('/api/tsp/registration', [
            'registered_name' => 'Sponsor Ltd.',
            'registered_address' => '35 Idowu Taylor Street, #4, Victoria Island (Lagos)',
            'contact_name' => "Ada O'Brien-Obi",
            'contact_role' => 'Head, Capital Markets & Advisory',
            'contact_phone' => '08012345678',
            'bank_name' => 'Guaranty Trust Bank',
            'bank_account_name' => 'Sponsor Ltd',
            'bank_account_number' => '0123456789',
        ])->assertOk();
    }
}
