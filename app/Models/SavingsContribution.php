<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\BankTransferStatus;
use App\Enums\SavingsContributionStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * An append-only record of a member savings payment.
 */
class SavingsContribution extends Model
{
    use HasUuids;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'member_id',
        'savings_month_id',
        'parent_id',
        'reference',
        'amount',
        'platform_charge',
        'net_amount',
        'channel',
        'status',
        'gateway_reference',
        'confirmed_at',
        'failure_reason',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'platform_charge' => 'decimal:2',
            'net_amount' => 'decimal:2',
            'status' => SavingsContributionStatus::class,
            'confirmed_at' => 'datetime',
        ];
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(User::class, 'member_id');
    }

    public function savingsMonth(): BelongsTo
    {
        return $this->belongsTo(SavingsMonth::class);
    }

    /**
     * The manual bank transfer behind this contribution, if it was paid that way.
     * This (not the free-text channel label) is what marks a manual transfer.
     */
    public function bankTransfer(): HasOne
    {
        return $this->hasOne(BankTransferPayment::class, 'savings_contribution_id');
    }

    /**
     * Leaves out bank transfers the member has not yet said they paid, and ones
     * they cancelled or replaced. Those only become part of the payment history
     * once the member confirms the transfer. Paystack payments are unaffected.
     */
    public function scopeExcludingUnsubmittedTransfers(Builder $query): Builder
    {
        return $query->whereDoesntHave('bankTransfer', fn (Builder $transfer) => $transfer->whereIn('status', [
            BankTransferStatus::PENDING->value,
            BankTransferStatus::CANCELLED->value,
        ]));
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }
}
