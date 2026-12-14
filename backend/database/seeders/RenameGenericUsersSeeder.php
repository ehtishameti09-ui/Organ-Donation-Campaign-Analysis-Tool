<?php

namespace Database\Seeders;

use App\Models\ConsentForm;
use App\Models\HospitalProfile;
use App\Models\RecipientProfile;
use App\Models\User;
use Database\Seeders\Support\PakistaniNames;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * One-off cleanup for databases seeded before DatasetSeeder used real names:
 * replaces placeholders such as "Donor D003" / "Patient P017" with realistic
 * names that match each person's recorded gender, and fixes the two default
 * accounts whose names carried a role in brackets.
 *
 *   php artisan db:seed --class=RenameGenericUsersSeeder
 *
 * Safe to run more than once: it only touches names that are still placeholders.
 * The same name is written wherever the placeholder was copied (the signed
 * consent form and the recipient's patient name), so the records agree.
 */
class RenameGenericUsersSeeder extends Seeder
{
    /** Default accounts: email => [account name, hospital contact person or null]. */
    private const DEFAULTS = [
        'dr.ali@odcat.com' => ['Dr. Ali Raza', null],
        'cmh@odcat.com'    => ['CMH Rawalpindi', 'Dr. Asif Mehmood'],
    ];

    public function run(): void
    {
        $generic = User::where(function ($q) {
            $q->where('name', 'REGEXP', '^Donor D[0-9]+$')
              ->orWhere('name', 'REGEXP', '^Patient P[0-9]+$');
        })->with('clinicalProfile')->orderBy('id')->get();

        $count = 0;
        DB::transaction(function () use ($generic, &$count) {
            foreach ($generic as $user) {
                $old = $user->name;
                // "Donor D017" -> "D017": the same key DatasetSeeder now uses, so
                // a fresh seed and this cleanup give a person the same name.
                $key = preg_replace('/^(Donor|Patient) /', '', $old);
                $new = PakistaniNames::for($key, $user->clinicalProfile?->gender,
                    fn (string $n) => User::where('name', $n)->where('id', '!=', $user->id)->exists());

                $user->update(['name' => $new]);
                $this->replaceCopies($user->id, $old, $new);
                $count++;
            }

            $count += $this->fixKidneyDataset();

            foreach (self::DEFAULTS as $email => [$name, $contact]) {
                $user = User::where('email', $email)->first();
                if (!$user) continue;
                if (preg_match('/\(.*\)/', $user->name)) $user->update(['name' => $name]);
                if ($contact) {
                    HospitalProfile::where('user_id', $user->id)
                        ->where('contact_person', 'REGEXP', '\\(.*\\)')
                        ->update(['contact_person' => $contact]);
                }
            }
        });

        $this->command?->info($count
            ? "Renamed {$count} placeholder users to realistic names."
            : 'No placeholder-named users found.');
    }

    /**
     * KidneyDatasetSeeder used to name each row's patient and donor identically
     * and to pick first names without regard to gender. Rename only the people
     * affected: a donor who shares a name with someone else, anyone whose first
     * name contradicts their recorded gender, and names like "Ali Ali".
     * Everyone else keeps the name they already have.
     */
    private function fixKidneyDataset(): int
    {
        $people = User::where('email', 'like', '%@odcat.dataset')
            ->with('clinicalProfile')
            ->orderByRaw("role = 'donor'")   // patients keep their names; donors move
            ->orderBy('id')
            ->get();

        $fixed = 0;
        foreach ($people as $user) {
            $gender = $user->clinicalProfile?->gender;
            [$first, $last] = array_pad(explode(' ', $user->name, 2), 2, '');

            $duplicate = User::where('name', $user->name)->where('id', '<', $user->id)->exists()
                || ($user->role === 'donor' && User::where('name', $user->name)->where('id', '!=', $user->id)->exists());
            $named = PakistaniNames::genderOf($user->name);
            $wrongGender = $named && in_array($gender, ['Male', 'Female'], true) && $named !== $gender;
            $doubled = $first === $last;

            if (!$duplicate && !$wrongGender && !$doubled) continue;

            $key = strtoupper(strtok(explode('@', $user->email)[0], '.') === 'patient' ? 'P' : 'D')
                . preg_replace('/^\D+/', '', explode('@', $user->email)[0]);
            $old = $user->name;
            $new = PakistaniNames::for($key, $gender,
                fn (string $n) => User::where('name', $n)->where('id', '!=', $user->id)->exists());

            $user->update(['name' => $new]);
            $this->replaceCopies($user->id, $old, $new);
            $fixed++;
        }

        if ($fixed) $this->command?->info("Fixed {$fixed} kidney-dataset names (duplicates or gender mismatches).");
        return $fixed;
    }

    /** The placeholder was copied into these records when they were seeded. */
    private function replaceCopies(int $userId, string $old, string $new): void
    {
        ConsentForm::where('user_id', $userId)->where('full_name', $old)->update(['full_name' => $new]);
        ConsentForm::where('user_id', $userId)->where('signature', $old)->update(['signature' => $new]);
        RecipientProfile::where('user_id', $userId)->where('patient_name', $old)->update(['patient_name' => $new]);
    }
}
