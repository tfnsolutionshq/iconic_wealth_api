<?php

declare(strict_types=1);

namespace App\Services;

use InvalidArgumentException;

/**
 * The transfer fee a member pays on top of a withdrawal. It mirrors what
 * Paystack deducts from the platform balance for the transfer, taken from the
 * configured tiers so the preview and the real charge can never disagree.
 */
final class WithdrawalFeeCalculator
{
    /**
     * @param  string  $amount  naira the bank will receive
     * @return string  the fee in naira, two decimals
     */
    public function feeFor(string $amount): string
    {
        $amount = bcadd($amount, '0', 2);

        if (bccomp($amount, '0', 2) <= 0) {
            throw new InvalidArgumentException('A withdrawal amount must be positive.');
        }

        /** @var list<array{up_to: string|int|null, fee: string|int}> $tiers */
        $tiers = config('iconic.withdrawals.fee_tiers', []);

        foreach ($tiers as $tier) {
            if ($tier['up_to'] === null || bccomp($amount, (string) $tier['up_to'], 2) <= 0) {
                return bcadd((string) $tier['fee'], '0', 2);
            }
        }

        return '0.00';
    }

    /**
     * @return array{amount: string, fee: string, total: string}
     */
    public function quote(string $amount): array
    {
        $amount = bcadd($amount, '0', 2);
        $fee = $this->feeFor($amount);

        return ['amount' => $amount, 'fee' => $fee, 'total' => bcadd($amount, $fee, 2)];
    }
}
