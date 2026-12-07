<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\WithdrawalFeeCalculator;
use InvalidArgumentException;
use Tests\TestCase;

class WithdrawalFeeCalculatorTest extends TestCase
{
    public function test_it_picks_the_tier_and_adds_the_fee_to_the_total(): void
    {
        $calculator = new WithdrawalFeeCalculator();

        $this->assertSame('10.00', $calculator->feeFor('5000'));
        $this->assertSame('25.00', $calculator->feeFor('5000.01'));
        $this->assertSame('50.00', $calculator->feeFor('999999.99'));
        $this->assertSame(['amount' => '10000.00', 'fee' => '25.00', 'total' => '10025.00'], $calculator->quote('10000'));
    }

    public function test_it_follows_the_configured_tiers(): void
    {
        config(['iconic.withdrawals.fee_tiers' => []]);

        $this->assertSame('0.00', (new WithdrawalFeeCalculator())->feeFor('5000'));
    }

    public function test_it_refuses_a_non_positive_amount(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new WithdrawalFeeCalculator())->feeFor('0');
    }
}
