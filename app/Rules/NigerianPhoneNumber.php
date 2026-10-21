<?php

declare(strict_types=1);

namespace App\Rules;

use App\Services\PhoneNumberNormalizer;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

final class NigerianPhoneNumber implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            $fail('The :attribute must be a valid Nigerian phone number.');

            return;
        }

        if (! app(PhoneNumberNormalizer::class)->isValid($value)) {
            $fail('The :attribute must be a valid Nigerian phone number.');
        }
    }
}
