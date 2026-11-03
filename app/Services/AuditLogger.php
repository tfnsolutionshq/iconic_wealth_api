<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

final class AuditLogger
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function log(
        ?User $actor,
        string $action,
        ?Model $auditable = null,
        array $payload = [],
        ?string $type = null,
        ?string $record = null,
        ?string $change = null,
    ): AuditLog {
        $request = request();

        if ($type !== null && ! isset($payload['type'])) {
            $payload['type'] = $type;
        }

        if ($record !== null && ! isset($payload['record'])) {
            $payload['record'] = $record;
        }

        if ($change !== null && ! isset($payload['change'])) {
            $payload['change'] = $change;
        }

        return AuditLog::query()->create([
            'actor_id' => $actor?->getKey(),
            'action' => $action,
            'auditable_type' => $auditable?->getMorphClass(),
            'auditable_id' => $auditable?->getKey(),
            'payload' => $payload === [] ? null : $payload,
            'ip_address' => $request?->ip(),
            'user_agent' => $request?->userAgent(),
        ]);
    }
}
