<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\BankTransferPayment;
use App\Models\SavingsContribution;
use App\Models\SavingsMonth;
use App\Models\User;
use App\Services\NarrationCodeGenerator;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class NarrationCodeGeneratorTest extends TestCase
{
    use RefreshDatabase;

    public function test_codes_are_five_letters_and_digits(): void
    {
        $generator = new NarrationCodeGenerator();

        for ($i = 0; $i < 200; $i++) {
            $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{5}$/', $generator->generate());
        }
    }

    public function test_codes_use_both_letter_cases_and_digits(): void
    {
        $generator = new NarrationCodeGenerator();
        $all = '';

        for ($i = 0; $i < 300; $i++) {
            $all .= $generator->generate();
        }

        $this->assertMatchesRegularExpression('/[a-z]/', $all);
        $this->assertMatchesRegularExpression('/[A-Z]/', $all);
        $this->assertMatchesRegularExpression('/[0-9]/', $all);
    }

    public function test_an_issued_code_is_found_and_the_other_case_is_a_different_code(): void
    {
        $this->transfer('aB3dE');
        $generator = new NarrationCodeGenerator();

        $this->assertTrue($generator->exists('aB3dE'));
        $this->assertFalse($generator->exists('AB3DE'));
        $this->assertFalse($generator->exists('ab3de'));
    }

    public function test_codes_differing_only_by_case_can_both_be_stored_but_never_a_repeat(): void
    {
        $this->transfer('abc12');
        $this->transfer('ABC12');

        $this->assertSame(2, BankTransferPayment::query()->count());

        $this->expectException(UniqueConstraintViolationException::class);

        $this->transfer('abc12');
    }

    public function test_a_code_stays_taken_after_the_transfer_is_cancelled(): void
    {
        $payment = $this->transfer('Zz9Qq');
        $payment->forceFill(['status' => 'cancelled'])->save();

        $this->assertTrue((new NarrationCodeGenerator())->exists('Zz9Qq'));
    }

    private function transfer(string $code): BankTransferPayment
    {
        $member = User::factory()->member()->create();

        $month = SavingsMonth::query()->create([
            'member_id' => $member->getKey(),
            'year' => 2026,
            'month' => 1,
            'status' => 'open',
        ]);

        $contribution = SavingsContribution::query()->create([
            'member_id' => $member->getKey(),
            'savings_month_id' => $month->getKey(),
            'reference' => 'IWH-SAV-TEST-'.Str::upper(Str::random(6)),
            'amount' => '5000.00',
            'platform_charge' => '0.00',
            'net_amount' => '5000.00',
            'channel' => 'bank_transfer',
            'status' => 'pending',
        ]);

        return BankTransferPayment::query()->create([
            'savings_contribution_id' => $contribution->getKey(),
            'member_id' => $member->getKey(),
            'narration_code' => $code,
            'amount' => '5000.00',
            'bank_name' => 'Access Bank',
            'account_number' => '0123456789',
            'account_name' => 'Iconic Wealth Hub',
            'status' => 'pending',
        ]);
    }
}
