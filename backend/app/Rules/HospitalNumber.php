<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A hospital's registration or licence number, such as PMDC-AKU-1985-001.
 *
 * Sign-up used to accept any five characters while the settings page wanted
 * this format, so a hospital could register with a number it could never save
 * again. Mirrors hospitalNumberProblem() in src/utils/validation.js.
 */
class HospitalNumber implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') return;

        if (!is_string($value) || !preg_match('/\d/', $value)
            || !preg_match('/^[A-Z]{2,}[\-\/][A-Z0-9]+(?:[\-\/][A-Z0-9]+)+$/iD', trim($value))) {
            $fail('The registration and license numbers must look like PMDC-AKU-1985-001: letters first, then parts joined by dashes, with at least one digit.');
        }
    }
}
