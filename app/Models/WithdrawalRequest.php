<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\WithdrawalStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WithdrawalRequest extends Model
{
    use HasUuids;

    /**
     * Only what is set at creation. Every later change is made explicitly with
     * forceFill inside an action.
     *
     * @var list<string>
     */
    protected $fillable = [
        'member_id',
        'wallet_transaction_id',
        'amount',
        'fee',
        'status',
        'note',
        'open_member_id',
        'idempotency_key',
        'bank_code',
        'bank_name',
        'account_number',
        'account_name',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = ['release_code_hash'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'fee' => 'decimal:2',
            'status' => WithdrawalStatus::class,
            'needs_attention' => 'boolean',
            'release_code_attempts' => 'integer',
            'reviewed_at' => 'datetime',
            'released_at' => 'datetime',
            'release_code_sent_at' => 'datetime',
            'release_code_expires_at' => 'datetime',
            'last_verified_at' => 'datetime',
            'paid_at' => 'datetime',
        ];
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(User::class, 'member_id');
    }

    public function walletTransaction(): BelongsTo
    {
        return $this->belongsTo(WalletTransaction::class);
    }

    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_id');
    }

    public function releasedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'released_by_id');
    }

    /**
     * What leaves the wallet: the amount the bank receives plus the member's fee.
     */
    public function total(): string
    {
        return bcadd((string) $this->amount, (string) $this->fee, 2);
    }

    public function maskedAccountNumber(): string
    {
        return str_repeat('*', max(0, strlen($this->account_number) - 4)).substr($this->account_number, -4);
    }
}
