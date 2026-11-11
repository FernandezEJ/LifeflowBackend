<?php

namespace Tests\Feature;

use App\Models\DonorProfile;
use App\Models\PointTransaction;
use App\Models\Reward;
use App\Models\RewardVariant;
use App\Models\User;
use App\Models\UserVoucher;
use App\Services\Admin\DashboardService;
use App\Services\Admin\RewardAnalyticsService;
use App\Services\Admin\SystemReportService;
use App\Services\EligibilityEvaluator;
use App\Services\PointsService;
use App\Services\RewardRedemptionService;
use Database\Seeders\DemoAnalyticsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class DemoAnalyticsSeederTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->artisan('migrate', ['--no-interaction' => true])->assertExitCode(0);
        $this->travelTo('2026-11-11 04:00:00');
        Http::preventStrayRequests();
        Http::fake();
        Mail::fake();
        Queue::fake();
    }

    public function test_demo_cohort_populates_real_reports_without_changing_existing_records_or_sending_messages(): void
    {
        $original = User::factory()->create(['name' => 'Existing donor']);
        $reward = Reward::factory()->create(['name' => 'Existing reward', 'stock_quantity' => 17]);
        $beforeUser = DB::table('users')->where('id', $original->id)->first();
        $beforeReward = DB::table('rewards')->where('id', $reward->id)->first();
        $this->seed(DemoAnalyticsSeeder::class);
        $this->assertEquals($beforeUser, DB::table('users')->where('id', $original->id)->first());
        $this->assertEquals($beforeReward, DB::table('rewards')->where('id', $reward->id)->first());
        $donors = User::where('email', 'like', '%@'.DemoAnalyticsSeeder::DOMAIN)->get();
        $this->assertCount(100, $donors);
        $this->assertTrue($donors->every(fn (User $user): bool => $user->isActiveVerifiedDonor()));
        $this->assertDatabaseCount('donor_profiles', 100);
        $this->assertDatabaseCount('donation_participations', 100);
        $this->assertDatabaseCount('user_vouchers', 60);
        $this->assertDatabaseCount('point_transactions', 160);
        $this->assertDatabaseCount('donation_opportunities', 12);
        $this->assertDatabaseCount('user_consents', 0);
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->assertDatabaseCount('audit_logs', 0);
        $this->assertSame(30000, (int) PointTransaction::where('amount', '>', 0)->sum('amount'));
        $this->assertSame(8000, (int) -PointTransaction::where('amount', '<', 0)->sum('amount'));
        foreach ($donors as $donor) {
            $profile = $donor->donorProfile;
            $this->assertSame(DonorProfile::accountName($profile->getAttributes()), $donor->name);
            $this->assertFalse(str_starts_with($donor->name, 'Demo Donor '));
            $this->assertNotEmpty($profile->first_name);
            $this->assertNotEmpty($profile->last_name);
            $this->assertMatchesRegularExpression('/^[A-Z]$/', $profile->middle_name);
            $assessment = $donor->eligibilityAssessments()->sole();
            $this->assertSame('v5', $assessment->assessment_version);
            $this->assertSame(app(EligibilityEvaluator::class)->evaluate($assessment->answers)['result'], $assessment->result);
            $this->assertGreaterThanOrEqual(0, app(PointsService::class)->summary($donor->id)['current_balance']);
            $completion = $donor->donationParticipations()->sole();
            $this->assertLessThanOrEqual(now(), $completion->verified_at);
            $this->assertTrue($donor->created_at->lt($completion->joined_at));
        }
        foreach (UserVoucher::all() as $voucher) {
            $debit = PointTransaction::where('user_id', $voucher->user_id)->where('event_key', 'reward_redemption:'.$voucher->id)->sole();
            $this->assertSame(-$voucher->points_spent, $debit->amount);
            $this->assertSame($voucher->created_at->toISOString(), $debit->created_at->toISOString());
            $this->assertSame('available', $voucher->claimStatus(), 'A purchase never fabricates a staff-confirmed claim');
            $this->assertNull($voucher->claimed_by_user_id);
            $this->assertNull($voucher->expires_at);
        }
        $demoRewards = Reward::whereIn('name', DemoAnalyticsSeeder::REWARD_NAMES)->orderBy('id')->get();
        $this->assertSame([70, 80, 90], $demoRewards->pluck('stock_quantity')->all());
        $this->assertSame([18, 18, 18, 18, 18], RewardVariant::orderBy('id')->pluck('stock_quantity')->all());
        $apparel = UserVoucher::all()->filter(fn (UserVoucher $voucher): bool => $voucher->reward_snapshot['category'] === 'apparel');
        $this->assertCount(10, $apparel);
        $this->assertEqualsCanonicalizing(RewardVariant::SIZES, $apparel->pluck('reward_snapshot.size')->unique()->all());

        $actor = (new User)->forceFill(['role' => 'super_admin']);
        foreach ([6, 12] as $months) {
            $dashboard = app(DashboardService::class)->summary($actor, $months);
            $this->assertSame(101, $dashboard['stats']['donors']);
            $this->assertSame(70, $dashboard['assessment_counts']['basic_requirements_met']);
            $this->assertSame(30, $dashboard['assessment_counts']['needs_further_review']);
            $this->assertCount($months, $dashboard['donation_activity']);
            $this->assertTrue(collect($dashboard['donation_activity'])->every(fn (array $row): bool => $row['donations'] > 0));
            $this->assertSame(100, array_sum(array_column($dashboard['blood_types'], 'count')));
            $this->assertTrue(collect($dashboard['blood_types'])->every(fn (array $row): bool => $row['count'] > 0));
        }
        $this->assertSame(100, array_sum(array_column($dashboard['donation_activity'], 'donations')));
        $analytics = app(RewardAnalyticsService::class)->summary(['year' => 2026]);
        $previousYear = app(RewardAnalyticsService::class)->summary(['year' => 2025]);
        $this->assertSame(55, $analytics['summary']['total_redemptions']);
        $this->assertSame(5, $previousYear['summary']['total_redemptions']);
        $this->assertSame(8000, $analytics['summary']['total_points_spent'] + $previousYear['summary']['total_points_spent']);
        $this->assertSame([28, 18, 9], array_column($analytics['top_rewards'], 'redemptions'));
        $totalDonations = 0;
        $totalPurchases = 0;
        foreach (range(0, 11) as $offset) {
            $month = now('Asia/Manila')->startOfMonth()->subMonths($offset);
            $report = app(SystemReportService::class)->monthly(['year' => $month->year, 'month' => $month->month])['data'];
            $this->assertSame(70, $report['assessment_counts']['basic_requirements_met']);
            $this->assertSame(30, $report['assessment_counts']['needs_further_review']);
            $this->assertGreaterThan(0, $report['donation_summary']['completed']);
            $this->assertSame($report['donation_summary']['completed'], array_sum(array_column($report['blood_types'], 'value')));
            $totalDonations += $report['donation_summary']['completed'];
            $totalPurchases += $report['rewards_summary']['total_redemptions'];
        }
        $this->assertSame(100, $totalDonations);
        $this->assertSame(60, $totalPurchases);
        $snapshot = DB::table('users')->orderBy('id')->get()->toJson();
        $ledger = DB::table('point_transactions')->orderBy('id')->get()->toJson();
        $stock = DB::table('rewards')->orderBy('id')->get()->toJson();
        $this->seed(DemoAnalyticsSeeder::class);
        $this->assertSame($snapshot, DB::table('users')->orderBy('id')->get()->toJson());
        $this->assertSame($ledger, DB::table('point_transactions')->orderBy('id')->get()->toJson());
        $this->assertSame($stock, DB::table('rewards')->orderBy('id')->get()->toJson());
        $this->assertDatabaseCount('notifications', 0);
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_partial_cohort_collision_aborts_without_importing_or_rewriting_anything(): void
    {
        $user = User::factory()->create(['email' => 'donor001@'.DemoAnalyticsSeeder::DOMAIN]);
        $this->expectException(RuntimeException::class);
        try {
            $this->seed(DemoAnalyticsSeeder::class);
        } finally {
            $this->assertDatabaseCount('users', 1);
            $this->assertDatabaseCount('rewards', 0);
            $this->assertSame($user->name, $user->fresh()->name);
        }
    }

    public function test_mid_import_failure_rolls_back_every_synthetic_record_and_preserves_existing_stock(): void
    {
        $original = Reward::factory()->create(['stock_quantity' => 17]);
        $redemptions = $this->createMock(RewardRedemptionService::class);
        $redemptions->expects($this->once())->method('redeem')->willThrowException(new RuntimeException('Synthetic failure'));
        $this->app->instance(RewardRedemptionService::class, $redemptions);
        $this->expectException(RuntimeException::class);
        try {
            $this->seed(DemoAnalyticsSeeder::class);
        } finally {
            foreach (['users', 'donor_profiles', 'eligibility_assessments', 'donation_participations', 'donation_opportunities', 'point_transactions', 'user_vouchers', 'reward_variants'] as $table) {
                $this->assertDatabaseCount($table, 0);
            }
            $this->assertDatabaseCount('rewards', 1);
            $this->assertSame(17, $original->fresh()->stock_quantity);
        }
    }

    public static function forbiddenTargets(): array
    {
        return [['production', '127.0.0.1'], ['local', 'remote.example.test']];
    }

    #[DataProvider('forbiddenTargets')]
    public function test_production_and_remote_targets_are_rejected_before_any_insert(string $environment, string $host): void
    {
        $this->app['env'] = $environment;
        if ($host !== '127.0.0.1') {
            config(['database.default' => 'mysql', 'database.connections.mysql.host' => $host]);
        }
        $this->expectException(RuntimeException::class);
        try {
            app(DemoAnalyticsSeeder::class)->run();
        } finally {
            $this->app['env'] = 'testing';
            config(['database.default' => 'sqlite']);
            $this->assertDatabaseCount('users', 0);
        }
    }
}
