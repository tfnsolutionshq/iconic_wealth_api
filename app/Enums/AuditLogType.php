<?php

declare(strict_types=1);

namespace App\Enums;

enum AuditLogType: string
{
    case ALL = 'all';
    case FINANCIAL = 'financial';
    case MEMBERS = 'members';
    case ACCESS = 'access';
    case ROLES = 'roles';

    public function label(): string
    {
        return match ($this) {
            self::ALL => 'All',
            self::FINANCIAL => 'Financial',
            self::MEMBERS => 'Members',
            self::ACCESS => 'Access',
            self::ROLES => 'Roles',
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /**
     * @return list<string>
     */
    public static function categories(): array
    {
        return [
            self::FINANCIAL->value,
            self::MEMBERS->value,
            self::ACCESS->value,
            self::ROLES->value,
        ];
    }
}

