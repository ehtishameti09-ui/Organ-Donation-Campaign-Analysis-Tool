<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Server-side mirror of the frontend's `validateName()` (src/utils/auth.js).
 *
 * A person's name is letters, spaces, hyphens, apostrophes and periods, with at
 * least two actual letters: "Mary-Jane O'Brien" and "Dr. Singh" pass, while
 * "13212431241", "A1" and "<b>x</b>" do not. Length limits stay on the field's
 * own max rule, so the same rule serves a 60-character account name and a
 * 191-character next-of-kin field.
 *
 * Empty values pass: whether the field is required is the field's own rule.
 */
class PersonName implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null) return;
        if (!is_string($value)) { $fail('The :attribute must be text.'); return; }

        $v = trim($value);
        if ($v === '') return;

        if (preg_match('/\d/u', $v)) {
            $fail('The :attribute cannot contain numbers.');
            return;
        }
        if (!preg_match('/^[\p{L}\p{M}\s\'.\-]+$/u', $v)) {
            $fail('The :attribute can only contain letters, spaces, hyphens, apostrophes and periods.');
            return;
        }
        if (preg_match_all('/\p{L}/u', $v) < 2 || MeaningfulText::mashed($v)) {
            $fail('Please enter a valid :attribute.');
        }
    }
}
