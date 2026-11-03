<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\TestimonialStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Testimonial extends Model
{
    use HasUuids;

    protected $fillable = [
        'name',
        'descriptor',
        'content',
        'agreed_to_appear',
        'status',
        'created_by_id',
        'updated_by_id',
        'published_at',
    ];

    protected function casts(): array
    {
        return [
            'agreed_to_appear' => 'boolean',
            'status' => TestimonialStatus::class,
            'published_at' => 'datetime',
        ];
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by_id');
    }
}
