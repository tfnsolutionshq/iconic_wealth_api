<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\Pivot;

class InterestConfigMember extends Pivot
{
    use HasUuids;

    protected $table = 'interest_config_members';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'interest_config_id',
        'member_id',
    ];
}
