<?php

declare(strict_types=1);

namespace App\Enums;

enum InterestConfigStatus: string
{
    case DRAFT       = 'draft';
    case SUBMITTED   = 'submitted';
    case APPROVED    = 'approved';
    case REJECTED    = 'rejected';
    case DISBURSING  = 'disbursing';
    case COMPLETED   = 'completed';

    public function label(): string
    {
        return match ($this) {
            self::DRAFT      => 'Draft',
            self::SUBMITTED  => 'Submitted',
            self::APPROVED   => 'Approved',
            self::REJECTED   => 'Rejected',
            self::DISBURSING => 'Disbursing',
            self::COMPLETED  => 'Completed',
        };
    }

    public function isReadOnly(): bool
    {
        return in_array($this, [self::DISBURSING, self::COMPLETED], true);
    }
}
