<?php

declare(strict_types=1);

namespace App\Http\Resources\Admin;

use App\Http\Resources\WalletTransactionResource;
use Illuminate\Http\Request;

/**
 * A withdrawal as staff see it: who asked, and where to send the money.
 * Holds full bank details, so use it only behind wallet:manage-withdrawals.
 */
class WalletWithdrawalResource extends WalletTransactionResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $member = $this->resource->member;
        $account = $member?->payoutBankAccount;

        return [
            ...parent::toArray($request),
            'member' => $member === null ? null : [
                'id' => $member->id,
                'member_id' => $member->member_id,
                'name' => $member->full_name,
                'email' => $member->email,
                'phone' => $member->phone,
            ],
            'bank_account' => $account === null ? null : [
                'bank_name' => $account->bank_name,
                'bank_code' => $account->bank_code,
                'account_number' => $account->account_number,
                'account_name' => $account->account_name,
            ],
        ];
    }
}
