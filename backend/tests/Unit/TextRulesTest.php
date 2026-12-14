<?php

namespace Tests\Unit;

use App\Rules\MeaningfulText;
use App\Rules\PersonName;
use Illuminate\Contracts\Validation\ValidationRule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The free-text rules. src/utils/validation.js mirrors MeaningfulText, so a
 * change to a verdict here needs the same change there.
 */
class TextRulesTest extends TestCase
{
    private function passes(ValidationRule $rule, string $value): bool
    {
        $ok = true;
        $rule->validate('field', $value, function () use (&$ok) { $ok = false; });
        return $ok;
    }

    /** [value, free text passes, label passes] */
    public static function texts(): array
    {
        return [
            'only digits (the reported bug)' => ['13212431241', false, false],
            'only symbols'                  => ['!!!!', false, false],
            'one repeated letter'           => ['aaaa', false, false],
            'one letter and a digit'        => ['a1', false, false],
            'two letters, many digits'      => ['ab12345678', false, false],
            'a percentage'                  => ['99%', false, false],
            'a real cause of death'         => ['Sepsis', true, true],
            'cause with a number'           => ['Covid-19 pneumonia', true, true],
            'cause with punctuation'        => ['Cardiac arrest; multi-organ failure', true, true],
            'an abbreviation'               => ['MI', true, true],
            'not applicable'                => ['N/A', true, true],
            'clinical note with numbers'    => ['BP 120/80, Cr 1.2', true, false],
            'address with numbers'          => ['House 12, Street 4, G-9/2, Islamabad', true, true],
            'medication with a dose'        => ['Tacrolimus 5mg BD', true, true],
            'a question'                    => ['Patient is stable?', true, true],
            'markup'                        => ['<script>alert(1)</script>', true, false],
        ];
    }

    #[DataProvider('texts')]
    public function test_meaningful_text(string $value, bool $free, bool $label): void
    {
        $this->assertSame($free, $this->passes(MeaningfulText::freeText(), $value), "free text: {$value}");
        $this->assertSame($label, $this->passes(MeaningfulText::label(), $value), "label: {$value}");
    }

    public function test_empty_values_are_left_to_the_required_rule(): void
    {
        $this->assertTrue($this->passes(MeaningfulText::freeText(), '   '));
        $this->assertTrue($this->passes(new PersonName, ''));
    }

    public static function names(): array
    {
        return [
            ['Mary-Jane O\'Brien', true],
            ['Dr. Sara Iqbal', true],
            ['Muhammad Ali', true],
            ['13212431241', false],
            ['Donor D001', false],
            ['A', false],
            ['<b>x</b>', false],
            ['CMH Rawalpindi (Contact)', false],
        ];
    }

    #[DataProvider('names')]
    public function test_person_name(string $value, bool $expected): void
    {
        $this->assertSame($expected, $this->passes(new PersonName, $value), $value);
    }
}
