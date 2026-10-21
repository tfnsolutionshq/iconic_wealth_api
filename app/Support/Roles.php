<?php

declare(strict_types=1);

namespace App\Support;

final class Roles
{
    public const MEMBER = 'member';

    public const SUPER_ADMIN = 'super-admin';

    public const ADMIN = 'admin';

    public const FINANCE = 'finance';

    public const SUPPORT = 'support';

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        return [
            self::MEMBER,
            ...self::staff(),
        ];
    }

    /**
     * @return list<string>
     */
    public static function staff(): array
    {
        return [
            self::SUPER_ADMIN,
            self::ADMIN,
            self::FINANCE,
            self::SUPPORT,
        ];
    }
}
