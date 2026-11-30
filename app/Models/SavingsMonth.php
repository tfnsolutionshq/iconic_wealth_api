<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\SavingsContributionStatus;
use App\Enums\SavingsLockType;
use App\Enums\SavingsMonthStatus;
use App\Services\SavingsSettings;
use App\Support\SavingsCycle;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A single member savings month: the target, the amount credited so far and
 * the lifecycle state of that month within the January–November cycle.
 */
class SavingsMonth extends Model
{
    use HasUuids;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'member_id',
        'year',
        'month',
        'period',
        'target_amount',
        'status',
        'lock_type',
        'locked_at',
        'target_set_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'month' => 'integer',
            'target_amount' => 'decimal:2',
            'status' => SavingsMonthStatus::class,
            'lock_type' => SavingsLockType::class,
            'locked_at' => 'datetime',
            'target_set_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $month): void {
            if ($month->period === null) {
                $month->period = SavingsCycle::periodKey((int) $month->year, (int) $month->month);
            }
        });
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(User::class, 'member_id');
    }

    public function contributions(): HasMany
    {
        return $this->hasMany(SavingsContribution::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereIn('status', [
            SavingsMonthStatus::AWAITING_TARGET->value,
            SavingsMonthStatus::OPEN->value,
        ]);
    }

    /**
     * The amount credited to this month from confirmed contributions.
     */
    public function savedAmount(): string
    {
        $sum = $this->confirmed_total ?? $this->contributions()
            ->where('status', SavingsContributionStatus::CONFIRMED->value)
            ->sum('net_amount');

        return bcadd((string) $sum, '0', 2);
    }

    /**
     * The personal goal if set, otherwise the platform global minimum target.
     */
    public function effectiveGoal(?string $globalMinimum = null): string
    {
        if ($this->target_amount !== null) {
            return bcadd((string) $this->target_amount, '0', 2);
        }

        $fallback = $globalMinimum ?? app(SavingsSettings::class)->minimumPerPayment((int) $this->year);

        return bcadd($fallback, '0', 2);
    }

    public function minimumMet(string $globalMinimum): bool
    {
        return bccomp($this->savedAmount(), bcadd($globalMinimum, '0', 2), 2) >= 0;
    }

    public function remainingAmount(?string $globalMinimum = null): string
    {
        $goal = $this->effectiveGoal($globalMinimum);
        $remaining = bcsub($goal, $this->savedAmount(), 2);

        return bccomp($remaining, '0', 2) > 0 ? $remaining : '0.00';
    }

    public function targetMet(?string $globalMinimum = null): bool
    {
        return bccomp($this->savedAmount(), $this->effectiveGoal($globalMinimum), 2) >= 0;
    }

    public function progressPercentage(?string $globalMinimum = null): ?float
    {
        $goal = $this->effectiveGoal($globalMinimum);

        if (bccomp($goal, '0', 2) <= 0) {
            return null;
        }

        return round((float) bcdiv($this->savedAmount(), $goal, 4) * 100, 2);
    }

    public function deadline(): Carbon
    {
        return SavingsCycle::deadline((int) $this->year, (int) $this->month)->toMutable();
    }

    public function monthName(): string
    {
        return SavingsCycle::monthName((int) $this->month);
    }
}
