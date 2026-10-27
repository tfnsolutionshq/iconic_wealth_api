<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\InterestPayoutStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InterestPayout extends Model
{
    use HasUuids;

    protected $fillable = [
        'interest_config_id',
        'interest_entry_id',
        'member_id',
        'savings_amount',
        'interest_amount',
        'total_payout',
        'status',
        'failure_reason',
        'proof_reference',
        'marked_paid_by_id',
        'paid_at',
        'gateway_reference',
        'payout_account_snapshot',
    ];

    protected function casts(): array
    {
        return [
            'savings_amount'  => 'decimal:2',
            'interest_amount' => 'decimal:2',
            'total_payout'    => 'decimal:2',
            'status'          => InterestPayoutStatus::class,
            'paid_at'         => 'datetime',
        ];
    }

    public function config(): BelongsTo
    {
        return $this->belongsTo(InterestConfig::class, 'interest_config_id');
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(InterestEntry::class, 'interest_entry_id');
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(User::class, 'member_id');
    }

    public function markedPaidBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'marked_paid_by_id');
    }
}
