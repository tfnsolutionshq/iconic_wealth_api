<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\WalletTransactionStatus;
use App\Enums\WalletTransactionType;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Wallet extends Model
{
    use HasUuids;

    protected $fillable = ['member_id', 'balance'];

    protected function casts(): array
    {
        return [
            'balance' => 'decimal:2',
        ];
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(User::class, 'member_id');
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(WalletTransaction::class);
    }

    public function pendingTopups(): string
    {
        return bcadd(
            (string) $this->transactions()
                ->where('type', WalletTransactionType::TOPUP->value)
                ->where('status', WalletTransactionStatus::PENDING->value)
                ->sum('amount'),
            '0',
            2
        );
    }

    public function pendingWithdrawals(): string
    {
        return bcadd(
            (string) $this->transactions()
                ->where('type', WalletTransactionType::WITHDRAWAL->value)
                ->where('status', WalletTransactionStatus::PENDING->value)
                ->sum('amount'),
            '0',
            2
        );
    }

    public function credit(string $amount): void
    {
        $this->increment('balance', $amount);
    }
}
