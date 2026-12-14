<?php

namespace Tests\Unit;

use App\Rules\PersonName;
use Database\Seeders\Support\PakistaniNames;
use PHPUnit\Framework\TestCase;

/** Seeded people get real names that pass the app's own name rule. */
class PakistaniNamesTest extends TestCase
{
    public function test_the_same_person_always_gets_the_same_name(): void
    {
        $this->assertSame(PakistaniNames::for('D017', 'Female'), PakistaniNames::for('D017', 'Female'));
    }

    public function test_the_first_name_follows_the_recorded_gender(): void
    {
        foreach (['D001', 'D002', 'P010', 'P5501', 'X'] as $key) {
            $this->assertSame('Female', PakistaniNames::genderOf(PakistaniNames::for($key, 'Female')));
            $this->assertSame('Male', PakistaniNames::genderOf(PakistaniNames::for($key, 'Male')));
        }
    }

    public function test_a_name_someone_already_has_is_skipped(): void
    {
        $first = PakistaniNames::for('D001', 'Male');
        $second = PakistaniNames::for('D001', 'Male', fn (string $n) => $n === $first);
        $this->assertNotSame($first, $second);
    }

    public function test_many_names_are_distinct_valid_and_never_doubled(): void
    {
        $taken = [];
        for ($i = 0; $i < 600; $i++) {
            $name = PakistaniNames::for("P{$i}", $i % 2 ? 'Male' : 'Female', fn (string $n) => isset($taken[$n]));
            $taken[$name] = true;

            [$first, $last] = explode(' ', $name, 2);
            $this->assertNotSame($first, $last, $name);

            $ok = true;
            (new PersonName)->validate('name', $name, function () use (&$ok) { $ok = false; });
            $this->assertTrue($ok, $name);
        }
        $this->assertCount(600, $taken);
    }
}
