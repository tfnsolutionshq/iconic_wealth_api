<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Support\Permissions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use App\Enums\TestimonialStatus;

class UpdateTestimonialRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permissions::TESTIMONIALS_UPDATE) ?? false;
    }

    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'descriptor' => ['nullable', 'string', 'max:100'],
            'content' => ['sometimes', 'required', 'string', 'max:1000'],
            'agreed_to_appear' => ['sometimes', 'boolean'],
            'status' => ['sometimes', Rule::enum(TestimonialStatus::class)],
        ];
    }
}
