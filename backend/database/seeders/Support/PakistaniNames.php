<?php

namespace Database\Seeders\Support;

/**
 * Realistic names for seeded people, in place of placeholders such as
 * "Donor D001" or "Patient P017" (which also fail the app's own name rule).
 *
 * Deterministic: the same key and gender always give the same name, so
 * re-running a seeder does not rename anyone. The first name follows the
 * recorded gender. A name already used by someone else is skipped.
 */
final class PakistaniNames
{
    private const MALE = [
        'Ahmed', 'Ali', 'Hassan', 'Hussain', 'Bilal', 'Faisal', 'Imran', 'Junaid',
        'Kamran', 'Khalid', 'Nasir', 'Naveed', 'Omar', 'Rashid', 'Saad', 'Salman',
        'Tariq', 'Umar', 'Usman', 'Waseem', 'Yasir', 'Zain', 'Abdullah', 'Hamza',
        'Arsalan', 'Asad', 'Atif', 'Babar', 'Danish', 'Ehsan', 'Furqan', 'Ghulam',
        'Haris', 'Idrees', 'Jamshed', 'Kashif', 'Mansoor', 'Mubeen', 'Nadeem', 'Shahid',
    ];

    private const FEMALE = [
        'Fatima', 'Ayesha', 'Maryam', 'Khadija', 'Sara', 'Zainab', 'Hina', 'Nadia',
        'Saima', 'Sana', 'Sumaira', 'Asma', 'Bushra', 'Farah', 'Iqra', 'Lubna',
        'Mehwish', 'Nimra', 'Rabia', 'Samia', 'Tahira', 'Uzma', 'Yasmin', 'Zoya',
        'Aliya', 'Beenish', 'Dua', 'Eman', 'Faiza', 'Gulnaz', 'Hafsa', 'Ifra',
        'Javeria', 'Kiran', 'Laiba', 'Mahnoor', 'Noor', 'Rida', 'Sadaf', 'Tayyaba',
    ];

    private const LAST = [
        'Khan', 'Ahmed', 'Ali', 'Hussain', 'Malik', 'Sheikh', 'Iqbal', 'Hassan',
        'Raza', 'Qureshi', 'Siddiqui', 'Mahmood', 'Saleem', 'Akhtar', 'Aziz',
        'Bashir', 'Cheema', 'Dar', 'Ghazi', 'Haider', 'Jamil', 'Khalil', 'Latif',
        'Mansoor', 'Naqvi', 'Pasha', 'Rauf', 'Shah', 'Tariq', 'Wahid', 'Yousaf',
        'Zafar', 'Aslam', 'Butt', 'Chaudhary', 'Farooq', 'Gilani', 'Hashmi', 'Ismail',
        'Abbasi', 'Awan', 'Bhatti', 'Durrani', 'Javed', 'Kazmi', 'Mirza', 'Niazi',
    ];

    /** 'Male' or 'Female' when the first name is on one of the lists, otherwise null. */
    public static function genderOf(string $fullName): ?string
    {
        $first = strtok(trim($fullName), ' ');
        if (in_array($first, self::MALE, true)) return 'Male';
        if (in_array($first, self::FEMALE, true)) return 'Female';
        return null;
    }

    /**
     * @param string        $key     Stable identifier, e.g. the dataset ID "D017".
     * @param string|null   $gender  'Male', 'Female' or anything else (mixed list).
     * @param callable|null $taken   fn(string $name): bool, true if someone else has it.
     */
    public static function for(string $key, ?string $gender, ?callable $taken = null): string
    {
        $firsts = match (strtolower((string) $gender)) {
            'male'   => self::MALE,
            'female' => self::FEMALE,
            default  => array_merge(self::MALE, self::FEMALE),
        };

        $h = crc32($key);
        $combinations = count($firsts) * count(self::LAST);

        for ($i = 0; $i < $combinations; $i++) {
            $n = ($h + $i * 7919) % $combinations; // 7919 is prime, so this visits every combination
            $first = $firsts[$n % count($firsts)];
            $last  = self::LAST[intdiv($n, count($firsts)) % count(self::LAST)];
            if ($first === $last) continue; // no "Ali Ali"
            $name = "{$first} {$last}";
            if (!$taken || !$taken($name)) return $name;
        }

        return $firsts[$h % count($firsts)] . ' ' . self::LAST[$h % count(self::LAST)];
    }

    /**
     * Another name for someone whose name is already taken, keeping their
     * surname (so a child still shares a guardian's). Tries "First Surname",
     * then "First Middle Surname". Deterministic for the same key.
     *
     * @param callable $taken fn(string $name): bool, true if someone else has it.
     */
    public static function alternative(string $name, ?string $gender, string $key, callable $taken): string
    {
        $parts = preg_split('/\s+/', trim($name));
        $last = count($parts) > 1 ? end($parts) : self::LAST[crc32($key) % count(self::LAST)];
        $firsts = match (strtolower((string) $gender)) {
            'male'   => self::MALE,
            'female' => self::FEMALE,
            default  => array_merge(self::MALE, self::FEMALE),
        };
        $n = count($firsts);
        $h = crc32($key);
        $at = fn (int $i) => $firsts[($h + $i * 7) % $n]; // 7 and 40 share no factor, so all are visited

        for ($i = 0; $i < $n; $i++) {
            $candidate = "{$at($i)} {$last}";
            if ($at($i) !== $last && !$taken($candidate)) return $candidate;
        }
        for ($i = 0; $i < $n; $i++) {
            for ($j = 1; $j < $n; $j++) {
                [$first, $middle] = [$at($i), $at($i + $j)];
                if ($first === $middle || $middle === $last) continue;
                $candidate = "{$first} {$middle} {$last}";
                if (!$taken($candidate)) return $candidate;
            }
        }
        return $name; // 1,560 three-part names all taken; not reachable in practice
    }
}
