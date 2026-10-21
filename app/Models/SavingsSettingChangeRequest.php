<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\SavingsRule;
use App\Enums\SavingsSettingChangeStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SavingsSettingChangeRequest extends Model
{
    use HasUuids;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'rule',
        'current_value',
        'proposed_value',
        'reason',
        'status',
        'requested_by_id',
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
            'rule' => SavingsRule::class,
            'status' => SavingsSettingChangeStatus::class,
            'reviewed_at' => 'datetime',
        ];
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by_id');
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
        return $query->where('status', SavingsSettingChangeStatus::PENDING->value);
    }

    public function isPending(): bool
    {
        return $this->status === SavingsSettingChangeStatus::PENDING;
    }
}
