<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\InterestEntryStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class InterestEntry extends Model
{
    use HasUuids;

    protected $fillable = [
        'interest_config_id',
        'member_id',
        'total_contributions',
        'interest_contributions',
        'amount_months',
        'share_percent',
        'applied_rate',
        'interest_amount',
        'status',
        'forfeiture_type',
        'forfeiture_reason',
        'exception_granted',
        'exception_granted_by_id',
    ];

    protected function casts(): array
    {
        return [
            'total_contributions' => 'decimal:2',
            'interest_contributions' => 'decimal:2',
            'amount_months'       => 'decimal:2',
            'share_percent'       => 'decimal:4',
            'applied_rate'        => 'decimal:2',
            'interest_amount'     => 'decimal:2',
            'status'              => InterestEntryStatus::class,
            'exception_granted'   => 'boolean',
        ];
    }

    public function config(): BelongsTo
    {
        return $this->belongsTo(InterestConfig::class, 'interest_config_id');
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(User::class, 'member_id');
    }

    public function exceptionGrantedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'exception_granted_by_id');
    }

    public function payout(): HasOne
    {
        return $this->hasOne(InterestPayout::class);
    }

    /**
     * The savings that earn interest. Entries calculated before the last interest
     * month existed earned on everything saved.
     */
    public function interestBase(): string
    {
        return (string) ($this->interest_contributions ?? $this->total_contributions);
    }
}
