<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Free text must be written in words, not just numbers or symbols.
 *
 * Mirrors `validateText()` in src/utils/validation.js; keep the two in step.
 *
 * Two strengths:
 *
 *  - MeaningfulText::freeText() for notes, reasons, addresses and histories.
 *    Numbers are allowed ("BP 120/80, Cr 1.2" is a real clinical note), but the
 *    text needs at least two letters and letters must make up at least a quarter
 *    of its letters and digits, so "13212431241" or "ab12345678" are refused.
 *
 *  - MeaningfulText::label() for short descriptive values such as a cause of
 *    death, a diagnosis, a relationship or a department. These must be mostly
 *    letters (at least as many letters as digits) and may only use ordinary
 *    punctuation, so "Covid-19 pneumonia" passes and "13212431241" does not.
 *
 * Both refuse control characters and text made of one repeated letter ("aaaa").
 * So is text typed by mashing the keyboard ("dfsdgsdfg"), see mashed().
 * Empty values pass: whether the field is required is the field's own rule.
 */
class MeaningfulText implements ValidationRule
{
    private const LABEL_CHARS = '/^[\p{L}\p{M}\p{N}\s.,\'’"?!()\-\/&:;+#%]+$/u';

    private function __construct(private bool $label) {}

    public static function freeText(): self { return new self(false); }

    public static function label(): self { return new self(true); }

    /**
     * Keys hit at random: one letter four times in a row, or a word of six or
     * more plain letters with no vowel in it. Capitals are left alone, because
     * "MBBS FCPS" is a real answer. In a long note one odd word is a typing
     * mistake, so there at least half of the words have to be like that.
     */
    public static function mashed(string $v, bool $anyWord = true): bool
    {
        preg_match_all('/\p{L}{2,}/u', $v, $m);
        $bad = array_filter($m[0], fn ($w) => preg_match('/(\p{L})\1{3,}/iu', $w)
            || (preg_match('/^[A-Za-z]{6,}$/', $w) && !preg_match('/[aeiouy]/i', $w) && $w !== strtoupper($w)));

        return $bad && ($anyWord || count($bad) * 2 >= count($m[0]));
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null) return;
        if (!is_string($value)) { $fail('The :attribute must be text.'); return; }

        $v = trim($value);
        if ($v === '') return;

        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $v)) {
            $fail('The :attribute contains characters that are not allowed.');
            return;
        }

        $letters = preg_match_all('/\p{L}/u', $v);
        $digits  = preg_match_all('/\p{N}/u', $v);

        if ($letters === 0) {
            $fail($digits > 0
                ? 'The :attribute must be written in words, not only numbers.'
                : 'The :attribute must be written in words.');
            return;
        }
        if ($letters < 2) {
            $fail('The :attribute must be written in words.');
            return;
        }
        // "aaaa" or "zz zz": letters, but not words.
        $distinct = count(array_unique(preg_split('//u', mb_strtolower(preg_replace('/[^\p{L}]/u', '', $v)), -1, PREG_SPLIT_NO_EMPTY)));
        if ($distinct < 2) {
            $fail('The :attribute does not look like real text.');
            return;
        }

        if (self::mashed($v, $this->label)) {
            $fail('The :attribute does not look like real text.');
            return;
        }

        if ($this->label) {
            if ($digits > $letters) {
                $fail('The :attribute is mostly numbers. Please describe it in words.');
                return;
            }
            if (!preg_match(self::LABEL_CHARS, $v)) {
                $fail('The :attribute can only contain letters, numbers, spaces and basic punctuation.');
            }
            return;
        }

        if ($letters / ($letters + $digits) < 0.25) {
            $fail('The :attribute is mostly numbers. Please describe it in words.');
        }
    }
}
