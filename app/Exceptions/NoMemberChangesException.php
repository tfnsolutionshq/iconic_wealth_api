<?php

declare(strict_types=1);

namespace App\Exceptions;

class NoMemberChangesException extends DomainException
{
    public function __construct()
    {
        parent::__construct(
            'Nothing to update: the details sent match the member record.',
            422,
            'no_member_changes',
        );
    }
}
