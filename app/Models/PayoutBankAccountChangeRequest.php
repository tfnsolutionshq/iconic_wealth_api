<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\PayoutAccountChangeStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PayoutBankAccountChangeRequest extends Model
{
    use HasFactory, HasUuids;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'payout_bank_account_id',
        'current_bank_name',
        'current_bank_code',
        'current_account_number',
        'current_account_name',
        'new_bank_name',
        'new_bank_code',
        'new_account_number',
        'new_account_name',
        'reason',
        'status',
        'reviewed_by_id',
        'reviewed_at',
        'decision_reason',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => PayoutAccountChangeStatus::class,
            'reviewed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function payoutBankAccount(): BelongsTo
    {
        return $this->belongsTo(PayoutBankAccount::class);
    }

    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_id');
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', PayoutAccountChangeStatus::PENDING->value);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeApproved(Builder $query): Builder
    {
        return $query->where('status', PayoutAccountChangeStatus::APPROVED->value);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeRejected(Builder $query): Builder
    {
        return $query->where('status', PayoutAccountChangeStatus::REJECTED->value);
    }

    public function isPending(): bool
    {
        return $this->status === PayoutAccountChangeStatus::PENDING;
    }
}
