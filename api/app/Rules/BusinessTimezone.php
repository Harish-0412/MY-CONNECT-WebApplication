<?php

namespace App\Rules;

use Closure;
use DateTimeZone;
use Illuminate\Contracts\Validation\ValidationRule;
use Throwable;

final class BusinessTimezone implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! preg_match('/\A(?:UTC|Etc\/[A-Za-z0-9_+-]+|[A-Za-z][A-Za-z0-9_+-]*\/[A-Za-z0-9_+\/-]+)\z/', $value)) {
            $fail('Choose a valid time zone name, for example Asia/Kolkata or UTC.');

            return;
        }
        try {
            new DateTimeZone($value);
        } catch (Throwable) {
            $fail('Choose a valid time zone name, for example Asia/Kolkata or UTC.');
        }
    }
}
