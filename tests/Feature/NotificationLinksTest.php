<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Notification links are handed to the web app as in-app paths. Its router adds the deployment
 * base path ("/eoffering") itself, so a full URL ended up as "/eoffering/eoffering/...".
 */
class NotificationLinksTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withHeaders(['Accept' => 'application/json']);
        config(['app.frontend_url' => 'http://101-php-01.fmdqgroup.com/eoffering']);
    }

    private function notify(User $user, ?string $url): string
    {
        $id = (string) Str::uuid();
        $user->notifications()->create([
            'id' => $id,
            'type' => 'App\\Notifications\\PlatformNotification',
            'data' => ['title' => 'New onboarding request', 'message' => 'Review it.', 'url' => $url],
        ]);

        return $id;
    }

    public function test_frontend_path_strips_the_host_and_the_base_path(): void
    {
        $this->assertSame('/admin/onboarding/9', frontendPath(frontendUrl('/admin/onboarding/9')));
        $this->assertSame('/admin/onboarding/9', frontendPath('https://101-php-01.fmdqgroup.com/eoffering/admin/onboarding/9'));
        $this->assertSame('/tsp/registration?invoice=4#fee', frontendPath('https://101-php-01.fmdqgroup.com/eoffering/tsp/registration?invoice=4#fee'));
        $this->assertSame('/admin/onboarding/9', frontendPath('https://101-php-01.fmdqgroup.com/eoffering/eoffering/admin/onboarding/9'));
        $this->assertSame('/', frontendPath('https://101-php-01.fmdqgroup.com/eoffering'));
        $this->assertSame('/admin/onboarding/9', frontendPath('/admin/onboarding/9'));
        $this->assertNull(frontendPath(null));
        $this->assertNull(frontendPath(''));
    }

    public function test_frontend_path_keeps_paths_when_the_app_is_served_from_the_root(): void
    {
        config(['app.frontend_url' => 'http://localhost:5173']);

        $this->assertSame('/admin/onboarding/9', frontendPath('http://localhost:5173/admin/onboarding/9'));
        $this->assertSame('/', frontendPath('http://localhost:5173/'));
    }

    public function test_frontend_path_strips_a_base_path_the_link_was_stored_with_after_frontend_url_changed(): void
    {
        // A database copied from UAT, read by an API whose FRONTEND_URL has no base path.
        config(['app.frontend_url' => 'http://localhost:5173']);

        $this->assertSame('/admin/fees', frontendPath('http://101-php-01.fmdqgroup.com/eoffering/admin/fees'));
        $this->assertSame('/tsp/registration/fee/5/receipt', frontendPath('http://101-php-01.fmdqgroup.com/eoffering/tsp/registration/fee/5/receipt'));
        $this->assertSame('/tsp/registration?payment=success&ref=PF-1', frontendPath('https://fmdq.example/apps/eoffering/tsp/registration?payment=success&ref=PF-1'));
    }

    public function test_the_notification_list_gives_in_app_paths(): void
    {
        $admin = User::factory()->create();
        $this->notify($admin, frontendUrl('/admin/onboarding/9'));
        $this->notify($admin, null);

        $urls = collect($this->actingAs($admin)->get(route('notifications.index'))->assertOk()->json('data.notifications.data'))->pluck('url')->all();

        $this->assertEqualsCanonicalizing(['/admin/onboarding/9', null], $urls);
    }

    public function test_marking_a_notification_read_gives_its_in_app_path(): void
    {
        $admin = User::factory()->create();
        $id = $this->notify($admin, frontendUrl('/admin/onboarding/9'));

        $this->actingAs($admin)->post('/api/notifications/'.$id.'/read')->assertOk()->assertJsonPath('data.url', '/admin/onboarding/9');
        $this->assertNotNull($admin->notifications()->find($id)->read_at);
    }
}
