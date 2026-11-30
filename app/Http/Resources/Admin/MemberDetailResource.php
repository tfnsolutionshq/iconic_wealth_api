<?php

declare(strict_types=1);

namespace App\Http\Resources\Admin;

use App\Http\Resources\MemberResource;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * The full admin member record. Sections the viewer lacks permission for are
 * passed as null.
 */
class MemberDetailResource extends MemberResource
{
    /**
     * @param  array<string, mixed>  $sections
     */
    public function __construct(User $member, private readonly array $sections)
    {
        parent::__construct($member);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return array_merge(parent::toArray($request), [
            'joined_at' => ($this->approved_at ?? $this->created_at)?->toIso8601String(),
            'age' => $this->dob?->age,
            'last_login_at' => $this->last_login_at?->toIso8601String(),
        ], $this->sections);
    }
}
