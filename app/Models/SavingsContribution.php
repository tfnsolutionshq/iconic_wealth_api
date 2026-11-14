<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\SavingsContributionStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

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

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }
}
