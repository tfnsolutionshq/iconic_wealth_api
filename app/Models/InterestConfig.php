<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\InterestConfigStatus;
use App\Enums\InterestEntryStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class InterestConfig extends Model
{
    use HasUuids;

    protected $fillable = [
        'year',
        'savings_start',
        'savings_end',
        'contribution_close',
        'rate_type',
        'rate',
        'rounding',
        'applies_to',
        'proportional_basis',
        'status',
        'note',
        'created_by_id',
        'submitted_by_id',
        'reviewed_by_id',
        'submitted_at',
        'reviewed_at',
        'calculation_run_at',
        'members_notified_at',
    ];

    protected function casts(): array
    {
        return [
            'year'                 => 'integer',
            'savings_start'        => 'date',
            'savings_end'          => 'date',
            'contribution_close'   => 'date',
            'rate'                 => 'decimal:2',
            'proportional_basis'   => 'boolean',
            'status'               => InterestConfigStatus::class,
            'submitted_at'         => 'datetime',
            'reviewed_at'          => 'datetime',
            'calculation_run_at'   => 'datetime',
            'members_notified_at'  => 'datetime',
        ];
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    public function submittedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by_id');
    }

    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_id');
    }

    public function entries(): HasMany
    {
        return $this->hasMany(InterestEntry::class);
    }

    public function payouts(): HasMany
    {
        return $this->hasMany(InterestPayout::class);
    }

    public function ranges(): HasMany
    {
        return $this->hasMany(InterestConfigRange::class, 'interest_config_id')->orderBy('order');
    }

    public function selectedMembers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'interest_config_members', 'interest_config_id', 'member_id')
            ->using(InterestConfigMember::class)
            ->withTimestamps();
    }

    public function isEditable(): bool
    {
        return in_array($this->status, [
            InterestConfigStatus::DRAFT,
            InterestConfigStatus::REJECTED,
        ], true);
    }

    /**
     * Eagerly attaches eligible/forfeited counts and contribution/interest sums in SQL.
     */
    public function scopeWithEntryMetrics(Builder $query): Builder
    {
        return $query
            ->withCount(self::entryCountDefinitions())
            ->withSum(self::entrySumDefinition('total_contributions'), 'total_contributions')
            ->withSum(self::entrySumDefinition('interest_amount'), 'interest_amount');
    }

    /**
     * Loads entry aggregate metrics onto a single model instance.
     */
    public function loadEntryMetrics(): self
    {
        return $this
            ->loadCount(self::entryCountDefinitions())
            ->loadSum(self::entrySumDefinition('total_contributions'), 'total_contributions')
            ->loadSum(self::entrySumDefinition('interest_amount'), 'interest_amount');
    }

    /**
     * @return array<string, \Closure(Builder): Builder>
     */
    private static function entryCountDefinitions(): array
    {
        $eligibleStatuses = [
            InterestEntryStatus::ELIGIBLE->value,
            InterestEntryStatus::EXCEPTION->value,
        ];

        return [
            'entries as eligible_entries_count'  => fn (Builder $q): Builder => $q->whereIn('status', $eligibleStatuses),
            'entries as forfeited_entries_count' => fn (Builder $q): Builder => $q->where('status', InterestEntryStatus::FORFEITED->value),
        ];
    }

    /**
     * @return array<string, \Closure(Builder): Builder>
     */
    private static function entrySumDefinition(string $column): array
    {
        $alias = $column === 'total_contributions' ? 'eligible_contributions_sum' : 'eligible_interest_sum';

        return [
            "entries as {$alias}" => fn (Builder $q): Builder => $q->whereIn('status', [
                InterestEntryStatus::ELIGIBLE->value,
                InterestEntryStatus::EXCEPTION->value,
            ]),
        ];
    }
}
