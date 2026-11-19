<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\Interest;

use App\Support\Roles;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Http\FormRequest;

class GrantInterestExceptionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasRole(Roles::SUPER_ADMIN) ?? false;
    }

    protected function failedAuthorization(): void
    {
        throw new AuthorizationException('Only a super-admin can grant exceptions.');
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [];
    }
}
