<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PlatformSetting extends Model
{
    use HasUuids;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'key',
        'value',
        'updated_by_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'value' => 'array',
        ];
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by_id');
    }

    /**
     * Retrieve the global notification reminder days setting.
     *
     * @return list<int>
     */
    public static function getReminder(): array
    {
        $record = self::query()->firstOrCreate(
            ['key' => 'notification_reminder_days'],
            ['value' => [1, 3, 5]]
        );

        $value = $record->value;

        if (! is_array($value)) {
            return [1, 3, 5];
        }

        $days = array_values(array_unique(array_map('intval', $value)));
        sort($days);

        return $days;
    }

    /**
     * Persist the global notification reminder days setting.
     *
     * @param  list<int>  $days
     */
    public static function setReminder(array $days, string $actorId): void
    {
        $days = array_values(array_unique(array_map('intval', $days)));
        sort($days);

        self::query()->updateOrCreate(
            ['key' => 'notification_reminder_days'],
            [
                'value'          => $days,
                'updated_by_id'  => $actorId,
            ]
        );
    }
}

