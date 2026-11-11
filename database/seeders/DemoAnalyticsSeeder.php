<?php

namespace Database\Seeders;

use App\Models\DonationOpportunity;
use App\Models\DonationParticipation;
use App\Models\DonorProfile;
use App\Models\PointTransaction;
use App\Models\Reward;
use App\Models\RewardVariant;
use App\Models\User;
use App\Services\EligibilityEvaluator;
use App\Services\PointsService;
use App\Services\RewardRedemptionService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

class DemoAnalyticsSeeder extends Seeder
{
    public const DOMAIN = 'analytics-demo.lifeflow.test';

    public const EVENT_PREFIX = '[DEMO] Analytics donation drive ';

    public const REWARD_NAMES = ['[DEMO] LifeFlow Tote Bag', '[DEMO] LifeFlow Voucher', '[DEMO] LifeFlow Shirt'];

    /** Add one synthetic cohort only; never rewrite accounts, inventory or history already present. */
    public function run(): void
    {
        $this->guardDatabase();

        // Synthetic completions use the real points service explicitly, without observers sending notifications.
        Model::withoutEvents(fn () => DB::transaction(function (): void {
            $emails = array_map(fn (int $number): string => sprintf('donor%03d@%s', $number, self::DOMAIN), range(1, 100));
            $existing = User::withTrashed()->whereIn('email', $emails)->count();
            if ($existing === 100) {
                $this->command?->info('The 100 demo donors already exist. No records were changed.');

                return;
            }
            if ($existing !== 0 || User::withTrashed()->where('email', 'like', '%@'.self::DOMAIN)->exists()) {
                throw new RuntimeException('A partial or conflicting demo cohort exists. Existing records were preserved.');
            }
            $phones = array_map(fn (int $number): string => sprintf('0900000%04d', $number), range(1, 100));
            if (DonorProfile::whereIn('mobile_number', $phones)->exists()
                || Reward::withTrashed()->whereIn('name', self::REWARD_NAMES)->exists()
                || DonationOpportunity::withTrashed()->where('title', 'like', self::EVENT_PREFIX.'%')->exists()) {
                throw new RuntimeException('Demo identifiers conflict with existing records. Nothing was imported.');
            }

            $today = now('Asia/Manila');
            $start = $today->copy()->startOfMonth()->subMonths(11);
            $opportunities = [];
            for ($offset = 0; $offset < 12; $offset++) {
                $month = $today->copy()->startOfMonth()->subMonths($offset);
                $opportunities[$offset] = DonationOpportunity::create([
                    'title' => self::EVENT_PREFIX.$month->format('Y-m'),
                    'description' => 'Synthetic capstone demonstration only. No real donation event or proof is represented.',
                    'location' => 'Demo venue — synthetic data', 'event_date' => $month->toDateString(),
                    'source_type' => 'admin_announcement', 'status' => 'published',
                    'published_at' => $month->copy()->subMonth()->utc(), 'expires_at' => $month->copy()->utc(),
                    'created_at' => $start->copy()->subMonth()->utc(), 'updated_at' => $start->copy()->subMonth()->utc(),
                ]);
            }
            $rewards = [];
            foreach (['merchandise', 'vouchers', 'apparel'] as $index => $category) {
                $rewards[$index] = Reward::create([
                    'name' => self::REWARD_NAMES[$index], 'category' => $category,
                    'description' => 'Synthetic demo reward only. Not valid for real goods or monetary value.',
                    'points_cost' => 100 + 50 * $index, 'voucher_value' => $category === 'vouchers' ? 50 : null,
                    'stock_quantity' => 100, 'active' => true, 'inventory_version' => 0,
                    'created_at' => $start->copy()->subMonth()->utc(), 'updated_at' => $start->copy()->subMonth()->utc(),
                ]);
            }
            $variants = [];
            foreach (RewardVariant::SIZES as $size) {
                $variants[] = $rewards[2]->variants()->create(['size' => $size, 'enabled' => true, 'stock_quantity' => 20]);
            }
            $bloodTypes = ['O+', 'A+', 'B+', 'AB+', 'O-', 'A-', 'B-', 'AB-', 'O+', 'A+'];
            $evaluator = app(EligibilityEvaluator::class);
            $points = app(PointsService::class);
            $redemptions = app(RewardRedemptionService::class);
            $purchase = 0;
            for ($number = 1; $number <= 100; $number++) {
                $registered = $start->copy()->subDays(101 - $number)->utc();
                $gender = $number % 2 === 0 ? 'Female' : 'Male';
                $name = [
                    'first_name' => fake()->firstName(strtolower($gender)),
                    'middle_name' => strtoupper(fake()->randomLetter()),
                    'last_name' => fake()->lastName(),
                ];
                $user = new User;
                $user->forceFill([
                    'name' => DonorProfile::accountName($name), 'email' => $emails[$number - 1],
                    'password' => Hash::make(Str::random(64)), 'email_verified_at' => $registered,
                    'created_at' => $registered, 'updated_at' => $registered,
                ])->save();
                $user->donorProfile()->create([
                    ...$name,
                    'mobile_number' => $phones[$number - 1], 'birth_date' => sprintf('%d-01-15', 1990 + $number % 10),
                    'gender' => $gender, 'blood_type' => $bloodTypes[($number - 1) % 10],
                ]);
                // Basic-result donors last donated outside the three-month rest period.
                $offset = $number <= 70 ? 4 + ($number - 1) % 8 : ($number - 71) % 4;
                $day = $offset === 0 ? min(1 + $number % 28, max(1, $today->day - 1)) : 1 + $number % 28;
                $completedAt = $today->copy()->startOfMonth()->subMonths($offset)->day($day)->hour(10)->utc();
                if ($completedAt->gt($today)) {
                    $completedAt = $today->copy()->utc();
                }
                $participation = new DonationParticipation;
                $participation->forceFill([
                    'user_id' => $user->id, 'donation_opportunity_id' => $opportunities[$offset]->id,
                    'source_type' => 'admin_announcement', 'status' => 'completed',
                    'joined_at' => $completedAt->copy()->subDay(), 'verified_at' => $completedAt,
                    'created_at' => $completedAt->copy()->subDay(), 'updated_at' => $completedAt,
                ])->save();
                $points->awardDonation($participation)->forceFill(['created_at' => $completedAt, 'updated_at' => $completedAt])->save();

                $answers = array_map(fn (string $flag): string => $flag === 'YES' ? 'NO' : 'YES', EligibilityEvaluator::FLAGS);
                $answers['donatedWithinThreeMonths'] = $completedAt->copy()->addMonthsNoOverflow(3)->gt($today) ? 'YES' : 'NO';
                $answers['sleptAtLeastFiveHours'] = $number <= 70 ? 'YES' : 'NO';
                $user->eligibilityAssessments()->create([
                    ...$evaluator->evaluate($answers), 'answers' => $answers,
                    'assessment_version' => EligibilityEvaluator::VERSION, 'assessed_at' => $today->copy()->utc(),
                ]);

                if ($number <= 40 || ($number >= 71 && $number <= 90)) {
                    $rewardIndex = $purchase % 6 < 3 ? 0 : ($purchase % 6 < 5 ? 1 : 2);
                    $variantId = $rewardIndex === 2 ? $variants[$purchase % 5]->id : null;
                    $voucher = $redemptions->redeem($user->id, $rewards[$rewardIndex]->id, (string) Str::uuid(), $variantId);
                    $purchasedAt = $completedAt->copy()->addHour();
                    if ($purchasedAt->gt($today)) {
                        $purchasedAt = $today->copy()->utc();
                    }
                    $voucher->forceFill(['created_at' => $purchasedAt, 'updated_at' => $purchasedAt])->save();
                    PointTransaction::where('user_id', $user->id)->where('event_key', 'reward_redemption:'.$voucher->id)
                        ->firstOrFail()->forceFill(['created_at' => $purchasedAt, 'updated_at' => $purchasedAt])->save();
                    $purchase++;
                }
            }
            $this->command?->info('Added 100 synthetic donors: 70 Basic Requirements Met, 30 Needs Further Review, 100 completed donations and 60 reward purchases. No emails, push notifications or claim confirmations were sent.');
        }));
    }

    /** Never allow a production environment or a remote database, even with Artisan --force. */
    private function guardDatabase(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Analytics demo data is restricted to local and testing environments.');
        }
        $connection = DB::connection();
        $testing = app()->environment('testing') && $connection->getDriverName() === 'sqlite'
            && $connection->getConfig('database') === ':memory:';
        $localMysql = app()->environment('local') && $connection->getDriverName() === 'mysql'
            && in_array($connection->getConfig('host'), ['127.0.0.1', 'localhost', '::1'], true);
        if (! $testing && ! $localMysql) {
            throw new RuntimeException('Analytics demo data requires local MySQL or an isolated in-memory test database.');
        }
    }
}
