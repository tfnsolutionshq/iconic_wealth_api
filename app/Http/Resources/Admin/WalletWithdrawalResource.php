<?php

declare(strict_types=1);

namespace App\Http\Resources\Admin;

use App\Http\Resources\WithdrawalRequestResource;
use App\Services\WithdrawalGuard;
use Illuminate\Http\Request;

/**
 * A withdrawal as staff see it: who asked and where the money goes. Holds full
 * bank details, so use it only behind wallet:manage-withdrawals.
 */
class WalletWithdrawalResource extends WithdrawalRequestResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $withdrawal = $this->resource;
        $member = $withdrawal->member;

        return [
            ...parent::toArray($request),
            'member' => $member === null ? null : [
                'id' => $member->id,
                'member_id' => $member->member_id,
                'name' => $member->full_name,
                'email' => $member->email,
                'phone' => $member->phone,
            ],
            // The details captured when the member asked, which is where the transfer goes
            'bank_account' => [
                'bank_name' => $withdrawal->bank_name,
                'bank_code' => $withdrawal->bank_code,
                'account_number' => $withdrawal->account_number,
                'account_name' => $withdrawal->account_name,
            ],
            'name_matches' => $member !== null && app(WithdrawalGuard::class)->nameMatches($member, $withdrawal->account_name),
            'security_hold_until' => $member?->securityHoldEndsAt()?->toIso8601String(),
            'reviewed_by' => $withdrawal->reviewedBy?->full_name,
            'reviewed_at' => $withdrawal->reviewed_at?->toIso8601String(),
            'released_by' => $withdrawal->releasedBy?->full_name,
            'released_at' => $withdrawal->released_at?->toIso8601String(),
            'failure_reason' => $withdrawal->failure_reason,
            'needs_attention' => (bool) $withdrawal->needs_attention,
            'transfer_reference' => $withdrawal->transfer_reference,
            'gateway_status' => $withdrawal->gateway_status,
            'last_verified_at' => $withdrawal->last_verified_at?->toIso8601String(),
        ];
    }
}
