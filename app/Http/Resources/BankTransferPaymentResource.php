<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\BankTransferPayment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A bank transfer as the member who made it sees it.
 *
 * @property-read BankTransferPayment $resource
 */
class BankTransferPaymentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $payment = $this->resource;
        $contribution = $payment->contribution;
        $month = $contribution?->savingsMonth;

        return [
            'id' => $payment->id,
            'narration_code' => $payment->narration_code,
            'status' => $payment->status->value,
            'status_label' => $payment->status->label(),
            // The total to transfer: the amount saved plus the platform charge
            'amount' => $payment->amount,
            'net_amount' => $contribution?->net_amount,
            'platform_charge' => $contribution?->platform_charge,
            'reference' => $contribution?->reference,
            'bank_account' => [
                'bank_name' => $payment->bank_name,
                'account_number' => $payment->account_number,
                'account_name' => $payment->account_name,
            ],
            'savings_month' => $month === null ? null : [
                'id' => $month->id,
                'period' => $month->period,
                'month_name' => $month->monthName(),
            ],
            'marked_paid_at' => $payment->marked_paid_at?->toIso8601String(),
            'reviewed_at' => $payment->reviewed_at?->toIso8601String(),
            'rejection_reason' => $payment->rejection_reason,
            'created_at' => $payment->created_at?->toIso8601String(),
        ];
    }
}
