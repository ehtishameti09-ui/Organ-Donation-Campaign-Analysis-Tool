<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** A CNIC or B-Form number: XXXXX-XXXXXXX-X. Mirrors cnicProblem() in src/utils/validation.js. */
class ValidCnic implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') return;

        if (!is_string($value) || !preg_match('/^\d{5}-\d{7}-\d$/D', $value)) {
            $fail('The CNIC must have 13 digits, in the format XXXXX-XXXXXXX-X.');
            return;
        }
        if (count(array_unique(str_split(str_replace('-', '', $value)))) === 1) {
            $fail('Please enter the real CNIC number.');
        }
    }
}
