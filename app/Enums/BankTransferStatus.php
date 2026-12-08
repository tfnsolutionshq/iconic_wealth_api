<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Where a manual bank transfer is in its journey.
 *
 * pending            code issued, the member has not said they paid yet
 * awaiting_approval  the member says they paid; an admin must check the bank
 * paid               an admin confirmed the money arrived and it was counted
 * rejected           an admin could not match the money
 * cancelled          the member cancelled, or started a newer transfer
 */
enum BankTransferStatus: string
{
    case PENDING = 'pending';
    case AWAITING_APPROVAL = 'awaiting_approval';
    case PAID = 'paid';
    case REJECTED = 'rejected';
    case CANCELLED = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::PENDING => 'Pending payment',
            self::AWAITING_APPROVAL => 'Awaiting approval',
            self::PAID => 'Paid',
            self::REJECTED => 'Rejected',
            self::CANCELLED => 'Cancelled',
        };
    }

    /**
     * Whether an admin can approve or reject it: only once the member has said
     * they paid.
     */
    public function isReviewable(): bool
    {
        return $this === self::AWAITING_APPROVAL;
    }

    /**
     * The statuses admins see. A transfer reaches them when the member confirms
     * they paid; a code that was only issued, or cancelled, stays with the member.
     *
     * @return list<self>
     */
    public static function reviewStages(): array
    {
        return [self::AWAITING_APPROVAL, self::PAID, self::REJECTED];
    }
}
