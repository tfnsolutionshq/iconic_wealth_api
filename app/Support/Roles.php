<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Role;

final class Roles
{
    public const MEMBER = 'member';

    public const SUPER_ADMIN = 'super-admin';

    public const ADMIN = 'admin';

    public const FINANCE = 'finance';

    public const SUPPORT = 'support';

    /**
     * Roles that cannot be deleted or renamed.
     *
     * @return list<string>
     */
    public static function immutable(): array
    {
        return [self::SUPER_ADMIN, self::MEMBER];
    }

    /**
     * All staff role names currently in the database.
     *
     * @return list<string>
     */
    public static function staff(): array
    {
        return Role::where('name', '!=', self::MEMBER)
            ->pluck('name')
            ->all();
    }
}
