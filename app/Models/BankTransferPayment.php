<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\BankTransferStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A member's manual bank transfer for a savings contribution. The contribution
 * itself stays the record that counts towards savings; this holds the
 * narration code and the admin approval journey.
 */
class BankTransferPayment extends Model
{
    use HasFactory;
    use HasUuids;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'savings_contribution_id',
        'member_id',
        'narration_code',
        'amount',
        'bank_name',
        'account_number',
        'account_name',
        'status',
        'marked_paid_at',
        'reviewed_by_id',
        'reviewed_at',
        'rejection_reason',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'status' => BankTransferStatus::class,
            'marked_paid_at' => 'datetime',
            'reviewed_at' => 'datetime',
        ];
    }

    public function contribution(): BelongsTo
    {
        return $this->belongsTo(SavingsContribution::class, 'savings_contribution_id');
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(User::class, 'member_id');
    }

    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_id');
    }
}
