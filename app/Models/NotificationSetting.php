<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\NotificationEvent;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NotificationSetting extends Model
{
    use HasUuids;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'event',
        'in_app',
        'email',
        'sms',
        'whatsapp',
        'updated_by_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'event'    => NotificationEvent::class,
            'in_app'   => 'boolean',
            'email'    => 'boolean',
            'sms'      => 'boolean',
            'whatsapp' => 'boolean',
        ];
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by_id');
    }

    public function eventLabel(): string
    {
        if ($this->event instanceof NotificationEvent) {
            return $this->event->label();
        }

        return NotificationEvent::tryFrom((string) $this->event)?->label() ?? (string) $this->event;
    }

    /**
     * Ensures all default event rows exist in the database.
     */
    public static function initializeDefaults(): void
    {
        foreach (NotificationEvent::cases() as $event) {
            self::query()->firstOrCreate(
                ['event' => $event->value],
                [
                    'in_app'   => true,
                    'email'    => true,
                    'sms'      => false,
                    'whatsapp' => false,
                ]
            );
        }
    }
}
