<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\Gender;
use App\Enums\UserStatus;
use App\Enums\UserType;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasRoles, HasUuids, Notifiable;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'member_id',
        'user_type',
        'status',
        'first_name',
        'last_name',
        'dob',
        'gender',
        'email',
        'phone',
        'email_verified_at',
        'state_of_residence',
        'residential_address',
        'how_heard_about_us',
        'referred_by_id',
        'next_of_kin_name',
        'next_of_kin_relationship',
        'next_of_kin_phone',
        'password',
        'approved_by_id',
        'approved_at',
        'savings_cycle_id',
        'rejected_by_id',
        'rejected_at',
        'rejection_reason',
        'suspended_by_id',
        'suspended_at',
        'suspension_reason',
        'last_login_at',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'user_type' => UserType::class,
            'status' => UserStatus::class,
            'gender' => Gender::class,
            'dob' => 'date:Y-m-d',
            'email_verified_at' => 'datetime',
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
            'suspended_at' => 'datetime',
            'last_login_at' => 'datetime',
            'security_changed_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    protected function fullName(): Attribute
    {
        return Attribute::get(
            fn (): string => trim($this->first_name.' '.$this->last_name)
        );
    }

    public function referredBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'referred_by_id');
    }

    public function referrals(): HasMany
    {
        return $this->hasMany(self::class, 'referred_by_id');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'approved_by_id');
    }

    public function savingsCycle(): BelongsTo
    {
        return $this->belongsTo(SavingsCycle::class, 'savings_cycle_id');
    }

    public function rejectedBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'rejected_by_id');
    }

    public function suspendedBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'suspended_by_id');
    }

    public function verificationCodes(): HasMany
    {
        return $this->hasMany(EmailVerificationCode::class);
    }

    public function auditLogs(): HasMany
    {
        return $this->hasMany(AuditLog::class, 'actor_id');
    }

    public function inAppNotifications(): HasMany
    {
        return $this->hasMany(InAppNotification::class);
    }

    public function savingsMonths(): HasMany
    {
        return $this->hasMany(SavingsMonth::class, 'member_id');
    }

    public function selectedInterestConfigs(): BelongsToMany
    {
        return $this->belongsToMany(InterestConfig::class, 'interest_config_members', 'member_id', 'interest_config_id')
            ->using(InterestConfigMember::class)
            ->withTimestamps();
    }

    public function savingsContributions(): HasMany
    {
        return $this->hasMany(SavingsContribution::class, 'member_id');
    }

    public function wallet(): HasOne
    {
        return $this->hasOne(Wallet::class, 'member_id');
    }

    public function walletTransactions(): HasMany
    {
        return $this->hasMany(WalletTransaction::class, 'member_id');
    }

    public function payoutBankAccount(): HasOne
    {
        return $this->hasOne(PayoutBankAccount::class);
    }

    public function payoutBankAccountChangeRequests(): HasMany
    {
        return $this->hasMany(PayoutBankAccountChangeRequest::class);
    }

    /**
     * Records a change to how the account is accessed or where its money goes,
     * which pauses withdrawals for a while.
     */
    public function markSecurityChange(): void
    {
        $this->forceFill(['security_changed_at' => now()])->save();
    }

    public function securityHoldEndsAt(): ?Carbon
    {
        $hours = (int) config('iconic.withdrawals.security_hold_hours', 48);
        $endsAt = $this->security_changed_at?->copy()->addHours($hours);

        return $endsAt !== null && $endsAt->isFuture() ? $endsAt : null;
    }

    public function isMember(): bool
    {
        return $this->user_type === UserType::MEMBER;
    }

    public function isStaff(): bool
    {
        return $this->user_type === UserType::STAFF;
    }

    public function isActive(): bool
    {
        return $this->status === UserStatus::ACTIVE;
    }

    public function scopeMembers(Builder $query): Builder
    {
        return $query->where('user_type', UserType::MEMBER->value);
    }

    public function scopeStaff(Builder $query): Builder
    {
        return $query->where('user_type', UserType::STAFF->value);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', UserStatus::ACTIVE->value);
    }

    public function scopeWithStatus(Builder $query, UserStatus $status): Builder
    {
        return $query->where('status', $status->value);
    }
}
