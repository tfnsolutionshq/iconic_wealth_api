<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\SavingsRule;
use App\Services\SavingsLockDays;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SavingsCycle extends Model
{
    use HasUuids;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'year',
        'minimum_per_payment',
        'platform_charge_per_payment',
        'mid_year_cutoff_month',
        'lock_day',
        'interest_default_limit',
        'interest_days_per_month',
        'interest_days_per_year',
        'interest_last_month',
        'payout_date',
        'created_by_id',
        'updated_by_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'year'                        => 'integer',
            'minimum_per_payment'         => 'decimal:2',
            'platform_charge_per_payment' => 'decimal:2',
            'lock_day'                    => 'integer',
            'interest_default_limit'      => 'integer',
            'interest_days_per_month'     => 'integer',
            'interest_days_per_year'      => 'integer',
            'interest_last_month'         => 'integer',
            'payout_date'                 => 'date:Y-m-d',
        ];
    }

    protected static function booted(): void
    {
        $flush = fn () => app(SavingsLockDays::class)->flush();

        static::saved($flush);
        static::deleted($flush);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by_id');
    }

    public function members(): HasMany
    {
        return $this->hasMany(User::class, 'savings_cycle_id');
    }

    /**
     * The month number (1–12) of the mid-year joining cut-off.
     */
    public function cutoffMonthNumber(): int
    {
        $index = array_search($this->mid_year_cutoff_month, SavingsRule::MONTHS, true);

        return $index === false ? 9 : $index + 1;
    }

    /**
     * Find the active cycle for a given year, or null if none exists.
     */
    public static function forYear(int $year): ?self
    {
        return self::query()->where('year', $year)->first();
    }

    /**
     * Find the next cycle after the given year, or null if none exists.
     */
    public static function nextAfter(int $year): ?self
    {
        return self::query()->where('year', '>', $year)->orderBy('year')->first();
    }
}
