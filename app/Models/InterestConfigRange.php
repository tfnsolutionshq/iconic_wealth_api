<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InterestConfigRange extends Model
{
    use HasUuids;

    protected $table = 'interest_config_ranges';

    protected $fillable = [
        'interest_config_id',
        'from_amount',
        'to_amount',
        'rate',
        'order',
    ];

    protected function casts(): array
    {
        return [
            'from_amount' => 'decimal:2',
            'to_amount'   => 'decimal:2',
            'rate'        => 'decimal:2',
            'order'       => 'integer',
        ];
    }

    public function config(): BelongsTo
    {
        return $this->belongsTo(InterestConfig::class, 'interest_config_id');
    }
}

