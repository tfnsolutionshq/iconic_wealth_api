<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1\Savings;

use App\Actions\Savings\AutoLockSavingsMonthsAction;
use App\Actions\Savings\ConfirmSavingsContributionAction;
use App\Actions\Savings\RecordSavingsContributionAction;
use App\Actions\Savings\SetSavingsTargetAction;
use App\Enums\SavingsContributionStatus;
use App\Enums\SavingsMonthStatus;
use App\Models\SavingsContribution;
use App\Models\SavingsMonth;
use App\Models\User;
use App\Services\PaystackService;
use App\Support\Roles;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SavingsSettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class CatchUpSavingsTest extends TestCase
{
    use RefreshDatabase;

    private const SUMMARY = '/api/v1/savings';
    private const MONTHS = '/api/v1/savings/months';
    private const TARGET = '/api/v1/savings/target';
    private const CONTRIBUTIONS = '/api/v1/savings/contributions';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->seed(SavingsSettingSeeder::class);

        $this->fakePaystack();
    }

    private function fakePaystack(): void
    {
        Http::preventStrayRequests();

        Http::fake([
            'api.paystack.co/transaction/initialize' => function (HttpRequest $request) {
                $payload = $request->data();
                $reference = (string) ($payload['reference'] ?? 'reference');

                return Http::response([
                    'status' => true,
                    'message' => 'Authorization URL created',
                    'data' => [
                        'authorization_url' => 'https://checkout.paystack.com/'.$reference,
                        'access_code' => 'ac_'.$reference,
                        'reference' => $reference,
                    ],
                ], 200);
            },
            'api.paystack.co/transaction/verify/*' => function (HttpRequest $request) {
                $reference = rawurldecode(Str::afterLast($request->url(), '/'));
                $contribution = SavingsContribution::query()->where('reference', $reference)->first();

                return Http::response([
                    'status' => true,
                    'message' => 'Verification successful',
                    'data' => [
                        'reference' => $reference,
                        'status' => 'success',
                        'amount' => $contribution === null
                            ? 0
                            : PaystackService::toSubunit((string) $contribution->amount),
                    ],
                ], 200);
            },
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function setNow(string $dateTime): void
    {
        Carbon::setTestNow(Carbon::parse($dateTime));
    }

    private function member(string $approvedAt): User
    {
        $member = User::factory()->member()->create([
            'approved_at' => $approvedAt,
        ]);

        $member->assignRole(Roles::MEMBER);

        return $member;
    }

    private function tokenFor(User $user): string
    {
        return $user->createToken('test-token', ['*'])->plainTextToken;
    }

    private function authed(User $member): static
    {
        return $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($member));
    }

    public function test_mid_year_joiner_starts_saving_from_january(): void
    {
        $this->setNow('2026-06-15 10:00:00');

        $member = $this->member('2026-06-10 09:00:00');

        $response = $this->authed($member)
            ->postJson(self::TARGET, ['target_amount' => 10000])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.period', '2026-01')
            ->assertJsonPath('data.month_name', 'January')
            ->assertJsonPath('data.target_amount', '10000.00')
            ->assertJsonPath('data.status', 'open');

        $this->assertDatabaseHas('savings_months', [
            'member_id' => $member->id,
            'year' => 2026,
            'month' => 1,
            'period' => '2026-01',
            'status' => 'open',
        ]);
    }

    public function test_payment_of_20000_in_june_goes_to_january_and_february_with_single_platform_charge(): void
    {
        $this->setNow('2026-06-15 10:00:00');

        $member = $this->member('2026-06-10 09:00:00');

        // Set target of 10000 (opens January)
        $this->authed($member)
            ->postJson(self::TARGET, ['target_amount' => 10000])
            ->assertOk();

        // Member pays 20,100 gross (net 20,000 + 100 platform charge)
        $response = $this->authed($member)
            ->postJson(self::CONTRIBUTIONS, ['amount' => 20100])
            ->assertStatus(201);

        $ref = $response->json('data.contribution.reference');
        $parent = SavingsContribution::where('reference', $ref)->firstOrFail();

        // Confirm the payment
        app(ConfirmSavingsContributionAction::class)->confirm($parent, 'paystack-test-ref');

        // January should have 10,000 net, target met, and be locked because funds spilled over to February
        $january = SavingsMonth::where('member_id', $member->id)->where('period', '2026-01')->firstOrFail();
        $this->assertSame('10000.00', $january->savedAmount());
        $this->assertTrue($january->targetMet());
        $this->assertSame(SavingsMonthStatus::LOCKED, $january->status);

        // February should have been created with target 10,000 and funded with 10,000 net
        $february = SavingsMonth::where('member_id', $member->id)->where('period', '2026-02')->firstOrFail();
        $this->assertSame('10000.00', $february->savedAmount());
        $this->assertTrue($february->targetMet());
        $this->assertSame(SavingsMonthStatus::OPEN, $february->status);

        // Verify parent contribution on January
        $this->assertSame($january->id, $parent->fresh()->savings_month_id);
        $this->assertSame('10000.00', (string) $parent->fresh()->net_amount);
        $this->assertSame('100.00', (string) $parent->fresh()->platform_charge);
        $this->assertSame('10100.00', (string) $parent->fresh()->amount);

        // Verify child contribution on February
        $child = SavingsContribution::where('parent_id', $parent->id)->firstOrFail();
        $this->assertSame($february->id, $child->savings_month_id);
        $this->assertSame('10000.00', (string) $child->net_amount);
        $this->assertSame('0.00', (string) $child->platform_charge);
        $this->assertSame('10000.00', (string) $child->amount);
        $this->assertSame(SavingsContributionStatus::CONFIRMED, $child->status);

        // Total saved across the account
        $summary = $this->authed($member)->getJson(self::SUMMARY)->assertOk();
        $this->assertSame('20000.00', $summary->json('data.summary.total_saved'));
    }

    public function test_payment_spills_over_into_third_month_partially(): void
    {
        $this->setNow('2026-06-15 10:00:00');

        $member = $this->member('2026-06-10 09:00:00');

        $this->authed($member)
            ->postJson(self::TARGET, ['target_amount' => 10000])
            ->assertOk();

        // 25,100 gross = 25,000 net (10,000 Jan + 10,000 Feb + 5,000 Mar)
        $response = $this->authed($member)
            ->postJson(self::CONTRIBUTIONS, ['amount' => 25100])
            ->assertStatus(201);

        $ref = $response->json('data.contribution.reference');
        $parent = SavingsContribution::where('reference', $ref)->firstOrFail();

        app(ConfirmSavingsContributionAction::class)->confirm($parent, 'paystack-test-ref');

        $january = SavingsMonth::where('member_id', $member->id)->where('period', '2026-01')->firstOrFail();
        $february = SavingsMonth::where('member_id', $member->id)->where('period', '2026-02')->firstOrFail();
        $march = SavingsMonth::where('member_id', $member->id)->where('period', '2026-03')->firstOrFail();

        $this->assertSame('10000.00', $january->savedAmount());
        $this->assertSame(SavingsMonthStatus::LOCKED, $january->status);

        $this->assertSame('10000.00', $february->savedAmount());
        $this->assertSame(SavingsMonthStatus::LOCKED, $february->status);

        $this->assertSame('5000.00', $march->savedAmount());
        $this->assertSame('5000.00', $march->remainingAmount());
        $this->assertSame(SavingsMonthStatus::OPEN, $march->status);
        $this->assertFalse($march->targetMet());
    }

    public function test_user_can_pay_beyond_the_catch_up(): void
    {
        $this->setNow('2026-06-15 10:00:00');

        $member = $this->member('2026-06-10 09:00:00');

        $this->authed($member)
            ->postJson(self::TARGET, ['target_amount' => 10000])
            ->assertOk();

        // Paying 80,100 gross (80,000 net) covers Jan, Feb, Mar, Apr, May, Jun, Jul, Aug (8 months * 10,000)
        $response = $this->authed($member)
            ->postJson(self::CONTRIBUTIONS, ['amount' => 80100])
            ->assertStatus(201);

        $ref = $response->json('data.contribution.reference');
        $parent = SavingsContribution::where('reference', $ref)->firstOrFail();

        app(ConfirmSavingsContributionAction::class)->confirm($parent, 'paystack-test-ref');

        $months = SavingsMonth::where('member_id', $member->id)
            ->orderBy('month')
            ->get();

        $this->assertCount(8, $months);

        // Jan through Jul locked
        for ($m = 1; $m <= 7; $m++) {
            $month = $months->firstWhere('month', $m);
            $this->assertNotNull($month);
            $this->assertSame('10000.00', $month->savedAmount());
            $this->assertSame(SavingsMonthStatus::LOCKED, $month->status);
        }

        // August is the 8th month, fully met, open as active month
        $august = $months->firstWhere('month', 8);
        $this->assertNotNull($august);
        $this->assertSame('10000.00', $august->savedAmount());
        $this->assertSame(SavingsMonthStatus::OPEN, $august->status);
    }

    public function test_catch_up_member_is_protected_from_fifth_of_month_auto_lock(): void
    {
        // Member approved in June
        $member = $this->member('2026-06-10 09:00:00');

        $this->setNow('2026-06-10 09:00:00');
        $this->authed($member)
            ->postJson(self::TARGET, ['target_amount' => 10000])
            ->assertOk();

        $january = SavingsMonth::where('member_id', $member->id)->where('period', '2026-01')->firstOrFail();
        $this->assertSame(SavingsMonthStatus::OPEN, $january->status);

        // Move time to 5 July 2026 (past January's, February's, March's, April's, May's, and June's deadlines)
        $this->setNow('2026-07-05 00:30:00');

        $result = app(AutoLockSavingsMonthsAction::class)->execute();

        // January must NOT be defaulted because this member joined in June and is in catch-up mode
        $january->refresh();
        $this->assertSame(SavingsMonthStatus::OPEN, $january->status);
    }

    public function test_caught_up_member_is_subject_to_normal_fifth_lock_for_subsequent_months(): void
    {
        $member = $this->member('2026-06-10 09:00:00');

        $this->setNow('2026-06-10 09:00:00');
        $this->authed($member)
            ->postJson(self::TARGET, ['target_amount' => 10000])
            ->assertOk();

        // Member pays 60,100 net 60,000 (catches up Jan, Feb, Mar, Apr, May, June)
        $response = $this->authed($member)
            ->postJson(self::CONTRIBUTIONS, ['amount' => 60100])
            ->assertStatus(201);

        $ref = $response->json('data.contribution.reference');
        $parent = SavingsContribution::where('reference', $ref)->firstOrFail();
        app(ConfirmSavingsContributionAction::class)->confirm($parent, 'paystack-test-ref');

        // Lock June so member advances to July
        $june = SavingsMonth::where('member_id', $member->id)->where('period', '2026-06')->firstOrFail();
        $this->authed($member)
            ->postJson('/api/v1/savings/months/'.$june->id.'/lock')
            ->assertOk();

        // Member sets target for July (month 7)
        $this->authed($member)
            ->postJson(self::TARGET, ['target_amount' => 10000])
            ->assertOk();

        $july = SavingsMonth::where('member_id', $member->id)->where('period', '2026-07')->firstOrFail();
        $this->assertSame(SavingsMonthStatus::OPEN, $july->status);

        // Member fails to pay for July. We move to 5 August 2026 (July's deadline).
        $this->setNow('2026-08-05 00:30:00');
        app(AutoLockSavingsMonthsAction::class)->execute();

        // July must now be DEFAULTED because member had already caught up through June!
        $july->refresh();
        $this->assertSame(SavingsMonthStatus::DEFAULTED, $july->status);
    }

    public function test_normal_member_who_joined_in_january_does_not_use_catch_up(): void
    {
        // Member approved in January (the normal start month)
        $member = $this->member('2026-01-05 09:00:00');

        $this->setNow('2026-01-05 09:00:00');
        $this->authed($member)
            ->postJson(self::TARGET, ['target_amount' => 10000])
            ->assertOk();

        $january = SavingsMonth::where('member_id', $member->id)->where('period', '2026-01')->firstOrFail();
        $this->assertSame(SavingsMonthStatus::OPEN, $january->status);

        // 5 February 2026 — January deadline has passed with 0 saved
        $this->setNow('2026-02-05 00:30:00');
        app(AutoLockSavingsMonthsAction::class)->execute();

        // Normal member MUST be defaulted (does not use catch-up)
        $january->refresh();
        $this->assertSame(SavingsMonthStatus::DEFAULTED, $january->status);
    }
}
