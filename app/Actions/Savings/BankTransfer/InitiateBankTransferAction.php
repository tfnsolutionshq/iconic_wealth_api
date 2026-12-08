<?php

declare(strict_types=1);

namespace App\Actions\Savings\BankTransfer;

use App\Enums\BankTransferStatus;
use App\Enums\SavingsContributionStatus;
use App\Enums\SavingsMonthStatus;
use App\Exceptions\BankTransferException;
use App\Exceptions\InvalidContributionAmountException;
use App\Exceptions\SavingsCycleNotStartedException;
use App\Models\BankTransferPayment;
use App\Models\SavingsContribution;
use App\Models\SavingsMonth;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\CompanyBankAccount;
use App\Services\NarrationCodeGenerator;
use App\Services\SavingsPeriodResolver;
use App\Services\SavingsReferenceGenerator;
use App\Services\SavingsSettings;
use App\Support\SavingsCycle;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Starts a savings contribution paid by manual bank transfer.
 *
 * It follows the same rules as a Paystack contribution: the same savings
 * month, the same catch-up minimum and the same platform charge on top of the
 * amount saved. The member then transfers the total to the company account
 * using the narration code issued here, and tells us once they have paid.
 */
final class InitiateBankTransferAction
{
    public const CHANNEL = 'bank_transfer';

    public function __construct(
        private readonly SavingsPeriodResolver $periods,
        private readonly SavingsSettings $settings,
        private readonly SavingsReferenceGenerator $references,
        private readonly NarrationCodeGenerator $codes,
        private readonly CompanyBankAccount $bankAccount,
        private readonly CancelBankTransferAction $cancel,
        private readonly AuditLogger $auditLogger,
    ) {
    }

    public function execute(User $member, string $amount): BankTransferPayment
    {
        $account = $this->bankAccount->get();

        if ($account === null) {
            throw BankTransferException::accountNotConfigured();
        }

        [$targetYear, $targetMonthNum] = $this->periods->startPeriod($member);

        if ($targetYear > (int) now()->format('Y')) {
            throw new SavingsCycleNotStartedException($targetYear);
        }

        $charge = bcadd($this->settings->platformChargePerPayment($targetYear), '0', 2);
        $net = bcadd($amount, '0', 2);
        $gross = bcadd($net, $charge, 2);

        if (bccomp($net, '0', 2) <= 0) {
            throw new InvalidContributionAmountException('The payment amount must be greater than zero.');
        }

        if ($this->periods->isCatchUpMonth($member, $targetYear, $targetMonthNum)) {
            $minimum = $this->settings->minimumPerPayment($targetYear);

            if (bccomp($net, $minimum, 2) < 0) {
                throw new InvalidContributionAmountException("Catch-up payments must be at least {$minimum}.");
            }
        }

        // A code or reference collision is a one-in-hundreds-of-millions event; try again if it happens
        for ($attempt = 1; ; $attempt++) {
            try {
                return $this->create($member, $account, $targetYear, $targetMonthNum, $gross, $charge, $net);
            } catch (UniqueConstraintViolationException $exception) {
                if ($attempt >= 3) {
                    throw $exception;
                }
            }
        }
    }

    /**
     * @param  array{bank_name: string, account_number: string, account_name: string}  $account
     */
    private function create(
        User $member,
        array $account,
        int $year,
        int $monthNumber,
        string $gross,
        string $charge,
        string $net,
    ): BankTransferPayment {
        $code = $this->codes->generate();
        $reference = $this->references->generate();

        return DB::transaction(function () use ($member, $account, $year, $monthNumber, $gross, $charge, $net, $code, $reference): BankTransferPayment {
            // Serialises a member's own requests so they only ever hold one open code
            User::query()->lockForUpdate()->find($member->getKey());

            BankTransferPayment::query()
                ->where('member_id', $member->getKey())
                ->where('status', BankTransferStatus::PENDING->value)
                ->lockForUpdate()
                ->get()
                ->each(fn (BankTransferPayment $older) => $this->cancel->close($older, $member, 'superseded'));

            $month = SavingsMonth::query()->firstOrCreate(
                [
                    'member_id' => $member->getKey(),
                    'year' => $year,
                    'month' => $monthNumber,
                ],
                [
                    'period' => SavingsCycle::periodKey($year, $monthNumber),
                    'target_amount' => null,
                    'status' => SavingsMonthStatus::OPEN,
                    'target_set_at' => null,
                ]
            );

            if ($month->status !== SavingsMonthStatus::OPEN) {
                $month->forceFill(['status' => SavingsMonthStatus::OPEN])->save();
            }

            $contribution = SavingsContribution::query()->create([
                'member_id' => $member->getKey(),
                'savings_month_id' => $month->getKey(),
                'reference' => $reference,
                'amount' => $gross,
                'platform_charge' => $charge,
                'net_amount' => $net,
                'channel' => self::CHANNEL,
                'status' => SavingsContributionStatus::PENDING,
                'gateway_reference' => null,
                'confirmed_at' => null,
            ]);

            $payment = BankTransferPayment::query()->create([
                'savings_contribution_id' => $contribution->getKey(),
                'member_id' => $member->getKey(),
                'narration_code' => $code,
                'amount' => $gross,
                'bank_name' => $account['bank_name'],
                'account_number' => $account['account_number'],
                'account_name' => $account['account_name'],
                'status' => BankTransferStatus::PENDING,
            ]);

            $this->auditLogger->log($member, 'savings.bank_transfer.initiated', $payment, [
                'period' => $month->period,
                'reference' => $reference,
                'narration_code' => $code,
                'amount' => $gross,
                'platform_charge' => $charge,
                'net_amount' => $net,
                'member_id' => $member->getKey(),
            ]);

            return $payment->load('contribution.savingsMonth');
        });
    }
}
