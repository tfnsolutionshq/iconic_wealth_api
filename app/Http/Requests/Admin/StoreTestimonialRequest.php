<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Support\Permissions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use App\Enums\TestimonialStatus;

class StoreTestimonialRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permissions::TESTIMONIALS_CREATE) ?? false;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'descriptor' => ['nullable', 'string', 'max:100'],
            'content' => ['required', 'string', 'max:1000'],
            'agreed_to_appear' => ['required', 'boolean'],
            'status' => ['nullable', Rule::enum(TestimonialStatus::class)],
        ];
    }
}
