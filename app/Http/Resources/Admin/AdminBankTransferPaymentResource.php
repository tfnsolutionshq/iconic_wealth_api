<?php

declare(strict_types=1);

namespace App\Http\Resources\Admin;

use App\Http\Resources\BankTransferPaymentResource;
use Illuminate\Http\Request;

/**
 * A bank transfer as staff see it: who paid and who reviewed it. Use it only
 * behind the bank-transfers permissions.
 */
class AdminBankTransferPaymentResource extends BankTransferPaymentResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $payment = $this->resource;
        $member = $payment->member;

        return [
            ...parent::toArray($request),
            'member' => $member === null ? null : [
                'id' => $member->id,
                'member_id' => $member->member_id,
                'name' => $member->full_name,
                'email' => $member->email,
                'phone' => $member->phone,
            ],
            'contribution_id' => $payment->savings_contribution_id,
            'contribution_status' => $payment->contribution?->status->value,
            'reviewed_by' => $payment->reviewedBy?->full_name,
        ];
    }
}
