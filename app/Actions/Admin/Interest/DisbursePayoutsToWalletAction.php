<?php

declare(strict_types=1);

namespace App\Actions\Admin\Interest;

use App\Enums\InterestConfigStatus;
use App\Enums\InterestPayoutStatus;
use App\Enums\NotificationEvent;
use App\Enums\WalletTransactionStatus;
use App\Enums\WalletTransactionType;
use App\Models\InterestConfig;
use App\Models\InterestPayout;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Services\AuditLogger;
use App\Services\InAppNotifier;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Credits every unpaid payout in an approved batch to the member's wallet.
 *
 * The whole batch is one transaction: either every member is credited or none.
 * Each payout has a fixed wallet reference, which is unique in the database, so
 * a payout can never be credited twice.
 */
final class DisbursePayoutsToWalletAction
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly InAppNotifier $notifier,
    ) {
    }

    /**
     * @return array{credited_count: int, total_amount: string}
     */
    public function execute(User $actor, InterestConfig $interestConfig): array
    {
        [$config, $payouts, $total] = DB::transaction(function () use ($actor, $interestConfig): array {
            $config = InterestConfig::query()->lockForUpdate()->findOrFail($interestConfig->getKey());

            abort_unless(
                in_array($config->status, [InterestConfigStatus::APPROVED, InterestConfigStatus::DISBURSING], true),
                Response::HTTP_UNPROCESSABLE_ENTITY,
                'Only approved configurations can be disbursed.'
            );
            abort_unless(
                $config->payouts()->exists(),
                Response::HTTP_UNPROCESSABLE_ENTITY,
                'Create the payout batch before starting disbursement.'
            );

            $payouts = $config->payouts()
                ->where('status', '!=', InterestPayoutStatus::PAID->value)
                ->with('member')
                ->lockForUpdate()
                ->get();

            $total = '0.00';

            foreach ($payouts as $payout) {
                $this->credit($actor, $config, $payout);

                $total = bcadd($total, (string) $payout->total_payout, 2);
            }

            $config->update(['status' => InterestConfigStatus::COMPLETED]);

            $this->auditLogger->log($actor, 'interest.payout.disbursed', $config, [
                'year' => $config->year,
                'credited_count' => $payouts->count(),
                'total_amount' => $total,
            ]);

            return [$config, $payouts, $total];
        });

        // Only after the money is committed, so a failure here cannot undo it
        $this->notifyMembers($config, $payouts);

        return ['credited_count' => $payouts->count(), 'total_amount' => $total];
    }

    private function credit(User $actor, InterestConfig $config, InterestPayout $payout): void
    {
        $amount = bcadd((string) $payout->total_payout, '0', 2);
        $reference = null;

        if (bccomp($amount, '0', 2) > 0) {
            $reference = 'IWH-PAY-'.strtoupper(str_replace('-', '', (string) $payout->getKey()));

            $wallet = Wallet::query()
                ->lockForUpdate()
                ->firstOrCreate(['member_id' => $payout->member_id], ['balance' => '0.00']);

            WalletTransaction::query()->create([
                'wallet_id' => $wallet->getKey(),
                'member_id' => $payout->member_id,
                'reference' => $reference,
                'type' => WalletTransactionType::PAYOUT,
                'amount' => $amount,
                'status' => WalletTransactionStatus::COMPLETED,
                'channel' => 'payout',
                'note' => "{$config->year} {$this->describe($payout)} payout",
                'completed_at' => now(),
            ]);

            $wallet->credit($amount);
        }

        $payout->update([
            'status' => InterestPayoutStatus::PAID,
            'proof_reference' => $reference,
            'marked_paid_by_id' => $actor->getKey(),
            'paid_at' => now(),
            'failure_reason' => null,
        ]);

        $this->auditLogger->log($actor, 'interest.payout.credited', $payout, [
            'reference' => $reference,
            'amount' => $amount,
            'member_id' => $payout->member_id,
        ]);
    }

    private function describe(InterestPayout $payout): string
    {
        return bccomp((string) $payout->interest_amount, '0', 2) > 0 ? 'savings and interest' : 'savings';
    }

    /**
     * @param  Collection<int, InterestPayout>  $payouts
     */
    private function notifyMembers(InterestConfig $config, Collection $payouts): void
    {
        foreach ($payouts as $payout) {
            if ($payout->member === null || bccomp((string) $payout->total_payout, '0', 2) <= 0) {
                continue;
            }

            $formatted = InAppNotifier::formatNaira((string) $payout->total_payout);

            // One member's failed email must not stop the others being told
            rescue(fn () => $this->notifier->notify(
                recipient: $payout->member,
                event: NotificationEvent::PAYOUT_READY->value,
                category: 'payout',
                title: 'Payout added to your wallet',
                message: "Your {$config->year} {$this->describe($payout)} payout of {$formatted} has been added to your wallet. You can now request a withdrawal.",
                data: [
                    'interest_payout_id' => $payout->id,
                    'total_payout' => (string) $payout->total_payout,
                    'reference' => $payout->proof_reference,
                ],
                settingEvent: NotificationEvent::PAYOUT_READY,
            ));
        }
    }
}
