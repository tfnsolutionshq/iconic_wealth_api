<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\WalletTransactionStatus;
use App\Enums\WalletTransactionType;
use App\Models\WalletTransaction;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property-read WalletTransaction $resource
 */
class WalletTransactionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $tx = $this->resource;

        return [
            'id' => $tx->id,
            'reference' => $tx->reference,
            'type' => $tx->type->value,
            'type_label' => $tx->type->label(),
            'amount' => $tx->amount,
            'status' => $tx->status->value,
            'status_label' => $this->statusLabel($tx),
            'channel' => $tx->channel,
            'note' => $tx->note,
            'completed_at' => $tx->completed_at?->toIso8601String(),
            'created_at' => $tx->created_at?->toIso8601String(),
        ];
    }

    private function statusLabel(WalletTransaction $tx): string
    {
        if ($tx->status === WalletTransactionStatus::PENDING && $tx->type === WalletTransactionType::WITHDRAWAL) {
            return 'Processing';
        }

        return $tx->status->label();
    }
}
