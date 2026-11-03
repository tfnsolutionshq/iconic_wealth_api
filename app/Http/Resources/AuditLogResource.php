<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin AuditLog
 */
class AuditLogResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var User|null $actor */
        $actor = $this->actor;

        $roleNames = $actor !== null
            ? $actor->roles->pluck('name')->values()->all()
            : [];

        $primaryRole = $roleNames[0] ?? ($actor?->user_type?->value ?? null);
        $roleLabel = match ($primaryRole) {
            'super-admin' => 'Super Administrator',
            'admin' => 'Administrator',
            'finance' => 'Finance',
            'support' => 'Support',
            'member' => 'Member',
            null => $actor === null ? 'System' : 'Staff',
            default => ucfirst(str_replace(['-', '_'], ' ', (string) $primaryRole)),
        };

        return [
            'id' => $this->id,
            'when' => $this->formattedWhen(),
            'created_at' => $this->created_at?->toIso8601String(),
            'who' => [
                'id' => $actor?->id,
                'name' => $actor?->full_name ?? 'System',
                'role' => $roleLabel,
                'roles' => $roleNames,
                'email' => $actor?->email,
            ],
            'action' => $this->action,
            'action_label' => $this->resolveActionLabel(),
            'summary' => ($actor?->full_name ?? 'System') . ' (' . $roleLabel . ') - ' . $this->resolveActionLabel(),
            'record' => $this->resolveRecord(),
            'change' => $this->resolveChange(),
            'type' => $this->resolveType(),
            'type_label' => $this->resolveTypeLabel(),
            'ip_address' => $this->ip_address,
            'user_agent' => $this->user_agent,
            'payload' => $this->payload,
        ];
    }
}

