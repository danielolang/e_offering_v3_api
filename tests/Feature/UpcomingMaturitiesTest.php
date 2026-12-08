<?php

namespace Tests\Feature;

use App\Models\Allotment;
use App\Models\Bid;
use App\Models\Offer;
use App\Models\User;
use App\Services\Allotment\AllotmentService;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoOfferSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * The 30-day upcoming maturities table on the investor and sponsor (TSP) dashboards.
 */
class UpcomingMaturitiesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->seed(DatabaseSeeder::class);
        $this->seed(DemoOfferSeeder::class);
        // The demo accounts are signed in directly here; the consent gate has its own tests (AuthOtpTest).
        User::query()->update(['privacy_consent_at' => now(), 'privacy_consent_version' => config('eoffering.privacy_notice_version')]);
    }

    private function user(string $name): User
    {
        return User::where('email', $name.'@fmdqgroup.com')->firstOrFail();
    }

    private function maturities(User $user, string $route): array
    {
        return $this->actingAs($user)->getJson(route($route))->assertOk()->json('data.upcomingMaturities');
    }

    public function test_sponsor_sees_only_offers_maturing_within_30_days(): void
    {
        $inputter = $this->user('inputter');
        $this->assertSame([], $this->maturities($inputter, 'tsp.dashboard'));

        $offer = Offer::where('close_at', '<', now())->firstOrFail();
        $offer->forceFill(['maturity_date' => now()->addDays(10)->toDateString()])->save();

        $rows = $this->maturities($inputter, 'tsp.dashboard');
        $this->assertCount(1, $rows);
        $this->assertSame($offer->id, $rows[0]['id']);
        $this->assertSame(10, $rows[0]['days_to_maturity']);
        $this->assertSame(now()->addDays(10)->toDateString(), $rows[0]['maturity_date']);
        $this->assertNull($rows[0]['amount'], 'No amount until the allotment is approved.');

        // The window includes day 30 and today, and excludes day 31 and the past.
        foreach ([30 => 1, 0 => 1, 31 => 0, -1 => 0] as $days => $expected) {
            $offer->forceFill(['maturity_date' => now()->addDays($days)->toDateString()])->save();
            $this->assertCount($expected, $this->maturities($inputter, 'tsp.dashboard'), "Maturity in {$days} days");
        }
    }

    public function test_sponsor_row_carries_total_allotted_once_approved(): void
    {
        $inputter = $this->user('inputter');
        $offer = Offer::where('close_at', '<', now())->firstOrFail();
        $offer->forceFill(['maturity_date' => now()->addDays(5)->toDateString()])->save();

        $allotment = app(AllotmentService::class)->initiate($offer, $inputter);
        $allotment->forceFill(['status' => Allotment::APPROVED])->save();

        $rows = $this->maturities($inputter, 'tsp.dashboard');
        $this->assertEquals((float) $allotment->fresh()->total_allotted, $rows[0]['amount']);
    }

    /** A closed offer maturing in 9 days with an approved allotment, and one of its holders' bids. */
    private function settledOffer(): array
    {
        $offer = Offer::where('close_at', '<', now())->firstOrFail();
        $offer->forceFill(['maturity_date' => now()->addDays(9)->toDateString()])->save();
        $allotment = app(AllotmentService::class)->initiate($offer, $this->user('inputter'));
        $allotment->forceFill(['status' => Allotment::APPROVED])->save();
        $item = $allotment->items()->where('allotted', '>', 0)->firstOrFail();

        return [$offer, $allotment->fresh(), Bid::findOrFail($item->bid_id)];
    }

    private function allottedTo(Allotment $allotment, array $where): float
    {
        return (float) $allotment->items()->whereIn('bid_id', Bid::where('offer_id', $allotment->offer_id)->where($where)->pluck('id'))->sum('allotted');
    }

    public function test_sponsor_can_filter_by_investor_and_investor_class(): void
    {
        $inputter = $this->user('inputter');
        [$offer, $allotment, $bid] = $this->settledOffer();

        $data = $this->actingAs($inputter)->getJson(route('tsp.dashboard'))->assertOk()->json('data');
        $this->assertContains($bid->investor_name, $data['maturityOptions']['investors']);
        $this->assertContains($bid->investor_type, array_column($data['maturityOptions']['classes'], 'value'));
        $this->assertSame(['investor' => null, 'class' => null], $data['maturityFilters']);

        // By investor: the amount is what that investor was allotted, not the offer total.
        $data = $this->actingAs($inputter)->getJson(route('tsp.dashboard', ['maturity_investor' => $bid->investor_name]))->assertOk()->json('data');
        $this->assertCount(1, $data['upcomingMaturities']);
        $this->assertEquals($this->allottedTo($allotment, ['investor_name' => $bid->investor_name]), $data['upcomingMaturities'][0]['amount']);
        $this->assertSame($bid->investor_name, $data['maturityFilters']['investor']);
        // The option lists stay complete while a filter is on.
        $this->assertGreaterThanOrEqual(1, count($data['maturityOptions']['investors']));

        // By class.
        $rows = $this->actingAs($inputter)->getJson(route('tsp.dashboard', ['maturity_class' => $bid->investor_type]))->assertOk()->json('data.upcomingMaturities');
        $this->assertEquals($this->allottedTo($allotment, ['investor_type' => $bid->investor_type]), $rows[0]['amount']);

        // Nobody matching: the offer drops out.
        $this->assertSame([], $this->actingAs($inputter)->getJson(route('tsp.dashboard', ['maturity_investor' => 'Nobody Ltd']))->assertOk()->json('data.upcomingMaturities'));
        $this->assertSame([], $this->actingAs($inputter)->getJson(route('tsp.dashboard', ['maturity_investor' => $bid->investor_name, 'maturity_class' => 'no_such_class']))->assertOk()->json('data.upcomingMaturities'));
    }

    public function test_investor_can_filter_by_investor_class(): void
    {
        [$offer, , $bid] = $this->settledOffer();
        $holder = User::findOrFail($bid->user_id);

        $data = $this->actingAs($holder)->getJson(route('investor.dashboard', ['maturity_class' => $bid->investor_type]))->assertOk()->json('data');
        $this->assertCount(1, $data['upcomingMaturities']);
        $this->assertSame([], $data['maturityOptions']['investors']);
        $this->assertContains($bid->investor_type, array_column($data['maturityOptions']['classes'], 'value'));

        $this->assertSame([], $this->actingAs($holder)->getJson(route('investor.dashboard', ['maturity_class' => 'no_such_class']))->assertOk()->json('data.upcomingMaturities'));
    }

    public function test_exports_follow_the_filters(): void
    {
        $inputter = $this->user('inputter');
        [$offer, $allotment, $bid] = $this->settledOffer();
        $holder = User::findOrFail($bid->user_id);

        $csv = $this->actingAs($inputter)->get(route('tsp.maturities.export', ['format' => 'csv']))->assertOk()->streamedContent();
        $this->assertStringContainsString('"Offer ID",Issuer,"Security type","Maturity date","Days to maturity","Total allotted"', $csv);
        $this->assertStringContainsString($offer->reference, $csv);
        $this->assertStringContainsString(now()->addDays(9)->toDateString(), $csv);

        $csv = $this->actingAs($inputter)->get(route('tsp.maturities.export', ['format' => 'csv', 'maturity_investor' => 'Nobody Ltd']))->assertOk()->streamedContent();
        $this->assertStringNotContainsString($offer->reference, $csv);

        $this->actingAs($inputter)->get(route('tsp.maturities.export'))->assertOk()
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

        $csv = $this->actingAs($holder)->get(route('investor.maturities.export', ['format' => 'csv']))->assertOk()->streamedContent();
        $this->assertStringContainsString($offer->reference, $csv);
        $this->assertStringContainsString('"Amount allotted"', $csv);

        // Each role only reaches its own export.
        $this->actingAs($holder)->get(route('tsp.maturities.export'))->assertForbidden();
        $this->actingAs($inputter)->get(route('investor.maturities.export'))->assertForbidden();
    }

    public function test_investor_sees_only_their_approved_holdings_maturing_soon(): void
    {
        $inputter = $this->user('inputter');
        $offer = Offer::where('close_at', '<', now())->firstOrFail();
        $offer->forceFill(['maturity_date' => now()->addDays(12)->toDateString()])->save();
        $allotment = app(AllotmentService::class)->initiate($offer, $inputter);

        $item = $allotment->items()->where('allotted', '>', 0)->firstOrFail();
        $holder = User::findOrFail(Bid::findOrFail($item->bid_id)->user_id);
        $expected = (float) $allotment->items()->where('allotted', '>', 0)
            ->whereIn('bid_id', Bid::where('user_id', $holder->id)->where('offer_id', $offer->id)->pluck('id'))
            ->sum('allotted');

        // A draft allotment is not yet a holding.
        $this->assertSame([], $this->maturities($holder, 'investor.dashboard'));

        $allotment->forceFill(['status' => Allotment::APPROVED])->save();
        $rows = $this->maturities($holder, 'investor.dashboard');
        $this->assertCount(1, $rows);
        $this->assertSame($offer->id, $rows[0]['id']);
        $this->assertSame(12, $rows[0]['days_to_maturity']);
        $this->assertEquals($expected, $rows[0]['amount']);

        // Someone with no allotment on the offer sees nothing.
        $other = User::where('type', 'investor')
            ->whereNotIn('id', Bid::where('offer_id', $offer->id)->pluck('user_id'))->first();
        if ($other) {
            $this->assertSame([], $this->maturities($other, 'investor.dashboard'));
        }

        // Outside the window it drops off.
        $offer->forceFill(['maturity_date' => now()->addDays(40)->toDateString()])->save();
        $this->assertSame([], $this->maturities($holder, 'investor.dashboard'));
    }
}
