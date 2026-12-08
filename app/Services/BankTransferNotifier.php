<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\BankTransferPayment;
use App\Models\User;
use App\Support\Permissions;

/**
 * Tells the staff who approve bank transfers that a member says they have paid.
 * Call it only after the change is committed: a failed email is reported and
 * swallowed so it can never undo or block the member's action.
 */
final class BankTransferNotifier
{
    public const EVENT_AWAITING_APPROVAL = 'bank_transfer_awaiting_approval';

    public function __construct(
        private readonly InAppNotifier $notifier,
    ) {
    }

    public function awaitingApproval(BankTransferPayment $payment): void
    {
        rescue(function () use ($payment): void {
            $payment->loadMissing('member');

            $member = $payment->member;
            $amount = InAppNotifier::formatNaira((string) $payment->amount);
            $name = $member?->full_name ?? 'A member';

            $approvers = User::query()->staff()->active()->get()
                ->filter(fn (User $user): bool => $user->can(Permissions::BANK_TRANSFERS_APPROVE));

            foreach ($approvers as $approver) {
                rescue(fn () => $this->notifier->notify(
                    recipient: $approver,
                    event: self::EVENT_AWAITING_APPROVAL,
                    category: 'savings',
                    title: 'Bank transfer awaiting approval',
                    message: "{$name} says they transferred {$amount} using narration code {$payment->narration_code}.",
                    data: [
                        'bank_transfer_payment_id' => $payment->getKey(),
                        'narration_code' => $payment->narration_code,
                        'amount' => (string) $payment->amount,
                        'member_id' => $payment->member_id,
                    ],
                    emailDetails: [
                        'Member' => $name,
                        'Amount' => $amount,
                        'Narration code' => $payment->narration_code,
                    ],
                ));
            }
        });
    }
}
