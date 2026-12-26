<?php

namespace App\Console\Commands;

use App\Models\DatasetRecord;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\Support\PakistaniNames;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\PermissionRegistrar;

/**
 * Brings the ODCAT dataset (hospitals.csv, donors.csv, recipients.csv) into
 * the system.
 *
 * - Nothing is created twice: every row is written to dataset_records, and a
 *   row already there is skipped, so the command can be run again safely.
 * - People already loaded by KidneyDatasetSeeder (same kidney CSV row) are
 *   linked, not copied, and are left exactly as they are.
 * - A name that someone in the system already has is replaced by another
 *   name with the same surname; the change is kept in the record's payload.
 * - No mail or notifications are sent: rows are written directly.
 * - Rows are written in batches, a few hundred statements in all, so it is
 *   quick even against a database in another region (e.g. a hosted MySQL).
 * - Everything is one transaction: an interrupted run leaves nothing behind.
 *
 * Undo with: php artisan dataset:remove
 */
class ImportDataset extends Command
{
    public const DATASET = 'odcat_dataset';
    private const BATCH = 250;

    protected $signature = 'dataset:import
        {path? : Folder holding hospitals.csv, donors.csv and recipients.csv (default: database/data/odcat_dataset)}
        {--dry-run : Check the files and report what would happen, without writing}';

    protected $description = 'Import the ODCAT dataset (40 hospitals, 2,200 donors, 2,200 recipients); undo with dataset:remove';

    /** Names already in use, lower-cased: everyone in the system plus names given out by this run. */
    private array $taken = [];
    /** Dataset names nobody in the system has; a replacement name must not take one. */
    private array $reservedFree = [];
    /** Accounts KidneyDatasetSeeder made: lower-cased email => [id, role]. */
    private array $kidneySeeded = [];
    /** HSP-001 => users.id */
    private array $hospitalIds = [];
    private array $hospitalNames = [];
    private array $roleIds = [];
    private array $passwords = [];
    private array $counts = [];
    private int $renamed = 0;

    /** Users waiting to be inserted: email => [row, callback(int $id)]. */
    private array $pendingUsers = [];
    /** Rows waiting to be inserted, by table. */
    private array $buffer = [];

    public function handle(): int
    {
        $dir = rtrim($this->argument('path') ?: database_path('data/odcat_dataset'), '/\\');
        $files = [];
        foreach (['hospitals', 'donors', 'recipients'] as $f) {
            $path = "{$dir}/{$f}.csv";
            if (!is_file($path)) {
                $this->error("Missing {$path}");
                return self::FAILURE;
            }
            $files[$f] = $this->readCsv($path);
        }

        $done = DatasetRecord::where('dataset', self::DATASET)->pluck('dataset_id')->flip()->all();
        $this->info(sprintf(
            'Read %d hospitals, %d donors, %d recipients from %s (%d already imported).',
            count($files['hospitals']), count($files['donors']), count($files['recipients']), $dir, count($done)
        ));

        if ($this->option('dry-run')) {
            return $this->dryRun($files, $done);
        }

        $this->prepare($files);
        $this->hospitalIds = DatasetRecord::where('dataset', self::DATASET)->where('record_type', 'hospital')
            ->pluck('user_id', 'dataset_id')->all();
        foreach ($files['hospitals'] as $h) $this->hospitalNames[$h['hospital_id']] = $h['hospital_name'];

        $todo = fn (string $f, string $key) => array_values(array_filter($files[$f], fn ($r) => !isset($done[$r[$key]])));
        $started = microtime(true);

        DB::transaction(function () use ($todo) {
            // Hospitals first: donors and recipients point at their ids.
            foreach ($todo('hospitals', 'hospital_id') as $row) $this->queueHospital($row);
            $this->flushUsers();
            $this->line('  hospitals written');

            foreach ($todo('donors', 'donor_id') as $row) $this->queueDonor($row);
            $this->flushUsers();
            $this->line('  donors written');

            foreach ($todo('recipients', 'recipient_id') as $row) $this->queueRecipient($row);
            $this->flushUsers();
            $this->line('  recipients written');

            $this->flushBuffer();
        });

        $this->forgetCaches();

        $this->table(['', 'Created', 'Linked (already in the system)'], collect(['hospital', 'donor', 'recipient'])->map(fn ($t) => [
            ucfirst($t) . 's', $this->counts["{$t}:created"] ?? 0, $this->counts["{$t}:linked"] ?? 0,
        ])->all());
        $this->line("Names changed because someone in the system already had them: {$this->renamed}");
        $this->info(sprintf('Done in %.1fs. Undo any time with: php artisan dataset:remove', microtime(true) - $started));
        return self::SUCCESS;
    }

    // ------------------------------------------------------------------

    private function queueHospital(array $r): void
    {
        $at = now();
        $user = $this->userRow($r['hospital_id'], $r['hospital_name'], $r['email'], 'hospital', 'approved',
            $this->password('Hospital@123'), null, $at);

        $this->queueUser($user, function (int $id) use ($r, $at) {
            $this->buffer['hospital_profiles'][] = [
                'user_id'             => $id,
                'hospital_name'       => $r['hospital_name'],
                'registration_number' => $r['registration_number'],
                'license_number'      => $r['license_number'],
                'hospital_address'    => $r['hospital_address'],
                'latitude'            => $r['latitude'] !== '' ? $r['latitude'] : null,
                'longitude'           => $r['longitude'] !== '' ? $r['longitude'] : null,
                'city_type'           => in_array($r['city_type'], ['urban', 'rural'], true) ? $r['city_type'] : 'urban',
                'city'                => $r['city'],
                'contact_person'      => $r['contact_person'] ?: null,
                'approved_by'         => $this->superAdminId(),
                'approved_at'         => $at,
                'created_at'          => $at,
                'updated_at'          => $at,
            ];
            $this->assignRole($id, 'hospital');
            $this->hospitalIds[$r['hospital_id']] = $id;
            $this->record('hospital', $r['hospital_id'], $r, $id, 'created');
        });
    }

    private function queueDonor(array $r): void
    {
        if ($linked = $this->alreadyLoaded('donor', $r)) {
            $this->record('donor', $r['donor_id'], $r, $linked, 'linked');
            return;
        }

        [$name, $notes] = $this->uniqueName($r['full_name'], $r['gender'], $r['donor_id']);
        $registered = $this->registeredAt($r['registration_date']);
        $approved = $r['verification_status'] === 'approved';
        $inactive = $r['donor_status'] === 'inactive';
        $familyInformed = strtolower($r['family_informed']) === 'yes';

        $user = $this->userRow($r['donor_id'], $name, $r['email'], 'donor', $approved ? 'approved' : 'submitted',
            $this->password('Donor@123'), $r['preferred_hospital_id'] ?? null, $registered);

        $this->queueUser($user, function (int $id) use ($r, $registered, $inactive, $familyInformed, $notes) {
            $this->buffer['donor_profiles'][] = [
                'user_id'             => $id,
                'blood_type'          => $r['blood_type'],
                'pledged_organs'      => json_encode(array_values(array_filter(explode(';', $r['pledged_organs'])))),
                'donation_type'       => $r['donation_type'],
                'family_informed'     => $familyInformed,
                'family_notified'     => $familyInformed,
                'verification_status' => $r['verification_status'],
                'case_status'         => $r['case_status'],
                // The website has no "inactive" donor; a withdrawn pledge is the
                // same thing to it (kept out of matching, visible to the hospital).
                'withdrawn_at'        => $inactive ? $registered : null,
                'withdrawal_reason'   => $inactive ? 'Marked inactive in the source registry.' : null,
                'consent_signed'      => true,
                'consent_date'        => $registered,
                'submission_date'     => $registered,
                'donation_consent'    => true,
                'created_at'          => $registered,
                'updated_at'          => now(),
            ];
            $this->clinical($id, $r['cnic'], $r['dob'], $r['gender'], $r['address'], $registered);
            $this->assignRole($id, 'donor');
            $this->record('donor', $r['donor_id'], $r, $id, 'created', $notes);
        });
    }

    private function queueRecipient(array $r): void
    {
        if ($linked = $this->alreadyLoaded('recipient', $r)) {
            $this->record('recipient', $r['recipient_id'], $r, $linked, 'linked');
            return;
        }

        $guardian = $r['account_type'] === 'guardian';
        [$patientName, $notes] = $this->uniqueName($r['full_name'], $r['gender'], $r['recipient_id']);
        $accountName = $patientName;
        if ($guardian) {
            [$accountName, $n2] = $this->uniqueName($r['guardian_name'], PakistaniNames::genderOf($r['guardian_name']), $r['recipient_id'] . '-guardian');
            $notes = array_merge($notes, $n2);
        }

        $registered = $this->registeredAt($r['registration_date']);
        $approved = $r['verification_status'] === 'approved';
        $removed = $r['waitlist_status'] === 'removed';
        $labs = array_filter([
            $r['weight_kg'] !== '' ? "Weight: {$r['weight_kg']} kg" : null,
            $r['bmi'] !== '' ? "BMI: {$r['bmi']}" : null,
        ]);

        $user = $this->userRow($r['recipient_id'], $accountName, $r['email'], 'recipient', $approved ? 'approved' : 'submitted',
            $this->password('Recipient@123'), $r['hospital_id'] ?? null, $registered);

        $this->queueUser($user, function (int $id) use ($r, $guardian, $patientName, $accountName, $registered, $removed, $labs, $notes) {
            $this->buffer['recipient_profiles'][] = [
                'user_id'               => $id,
                'account_type'          => $guardian ? 'guardian' : 'personal',
                'patient_name'          => $guardian ? $patientName : null,
                'guardian_name'         => $guardian ? $accountName : null,
                'guardian_relationship' => $guardian ? ($r['guardian_relationship'] ?: null) : null,
                'guardian_cnic'         => $guardian ? ($r['guardian_cnic'] ?: null) : null,
                'blood_type'            => $r['blood_type'],
                'organ_needed'          => $r['organ_needed'],
                'diagnosis'             => $r['diagnosis'],
                'lab_values'            => $labs ? implode(' · ', $labs) : null,
                'urgency_score'         => $r['urgency_score'],
                'comorbidity'           => $r['comorbidity'],
                'survival_estimate'     => $r['survival_estimate'],
                'current_hospital'      => $this->hospitalNames[$r['hospital_id']] ?? null,
                'days_on_waitlist'      => (int) $r['days_on_waitlist'],
                'verification_status'   => $r['verification_status'],
                'case_status'           => $r['case_status'],
                'rejection_reason'      => $removed ? 'Removed from the waiting list in the source registry.' : null,
                'rejected_at'           => $removed ? $registered : null,
                'urgency_self'          => in_array($r['urgency_self'], ['low', 'moderate', 'high'], true) ? $r['urgency_self'] : 'moderate',
                'consent_signed'        => true,
                'consent_date'          => $registered,
                'submission_date'       => $registered,
                'created_at'            => $registered,
                'updated_at'            => now(),
            ];
            // A guardian account's clinical record is the child's; children have no CNIC.
            $this->clinical($id, $guardian ? '' : $r['cnic'], $r['dob'], $r['gender'], null, $registered);
            $this->assignRole($id, 'recipient');
            $this->record('recipient', $r['recipient_id'], $r, $id, 'created', $notes);
        });
    }

    // ------------------------------------------------------------------

    /** Every users row has the same columns, so rows can share one INSERT. */
    private function userRow(string $datasetId, string $name, string $email, string $role, string $status,
                             string $password, ?string $hospital, Carbon $at): array
    {
        $this->taken[mb_strtolower($name)] = true;
        return [
            'unique_id'             => $datasetId,
            'name'                  => $name,
            'email'                 => strtolower($email),
            'phone'                 => null, // the dataset has no phone numbers, on purpose
            'password'              => $password,
            'role'                  => $role,
            'status'                => $status,
            'registration_type'     => 'user_self',
            'registration_complete' => true,
            'preferred_hospital_id' => $hospital ? ($this->hospitalIds[$hospital] ?? null) : null,
            'email_verified_at'     => $at,
            'created_at'            => $at,
            'updated_at'            => now(),
        ];
    }

    private function queueUser(array $row, callable $then): void
    {
        $this->pendingUsers[$row['email']] = [$row, $then];
    }

    /** Insert queued users in batches, then hand each its new id. */
    private function flushUsers(): void
    {
        foreach (array_chunk($this->pendingUsers, self::BATCH, true) as $chunk) {
            DB::table('users')->insert(array_column($chunk, 0));
            $ids = DB::table('users')->whereIn('email', array_keys($chunk))->pluck('id', 'email');
            foreach ($chunk as $email => [, $then]) {
                $then((int) $ids[$email]);
            }
        }
        $this->pendingUsers = [];
    }

    private function flushBuffer(): void
    {
        foreach ($this->buffer as $table => $rows) {
            foreach (array_chunk($rows, self::BATCH) as $chunk) {
                DB::table($table)->insert($chunk);
            }
        }
        $this->buffer = [];
    }

    private function clinical(int $userId, string $cnic, string $dob, string $gender, ?string $address, Carbon $at): void
    {
        $this->buffer['clinical_profiles'][] = [
            'user_id'    => $userId,
            'cnic'       => $cnic !== '' ? $cnic : null,
            'dob'        => $dob ?: null,
            'gender'     => in_array($gender, ['Male', 'Female', 'Other'], true) ? $gender : null,
            'age'        => $dob ? Carbon::parse($dob)->age : null,
            'address'    => $address ?: null,
            'created_at' => $at,
            'updated_at' => now(),
        ];
    }

    /** A kidney CSV person KidneyDatasetSeeder already created (same source row). */
    private function alreadyLoaded(string $type, array $r): ?int
    {
        if ($r['source'] !== 'kidney_csv') return null;
        $prefix = $type === 'donor' ? 'donor.' : 'patient.';
        $hit = $this->kidneySeeded[$prefix . strtolower($r['source_id']) . '@odcat.dataset'] ?? null;
        return $hit && $hit[1] === $type ? $hit[0] : null;
    }

    /** @return array{0:string,1:array} the name to use, and a note if it was changed */
    private function uniqueName(string $name, ?string $gender, string $key): array
    {
        if (!isset($this->taken[mb_strtolower($name)])) {
            $this->taken[mb_strtolower($name)] = true;
            return [$name, []];
        }
        $new = PakistaniNames::alternative($name, $gender, $key, fn (string $n) =>
            isset($this->taken[mb_strtolower($n)]) || isset($this->reservedFree[mb_strtolower($n)]));
        $this->taken[mb_strtolower($new)] = true;
        $this->renamed++;
        return [$new, ["name changed from \"{$name}\" to \"{$new}\": someone in the system already had it"]];
    }

    private function prepare(array $files): void
    {
        // Names in the system (rows imported on an earlier run included), so a
        // dataset name someone already has is replaced.
        $existing = DB::table('users')->pluck('name')
            ->merge(DB::table('recipient_profiles')->whereNotNull('patient_name')->pluck('patient_name'));
        $inSystem = [];
        foreach ($existing as $n) $inSystem[mb_strtolower($n)] = true;
        $this->taken = $inSystem;

        // Reserve dataset names that are free, so no renamed person takes one
        // that a later row needs. A name in $inSystem stays taken (it clashes).
        $reserved = [];
        foreach (array_merge($files['donors'], $files['recipients']) as $r) {
            $reserved[mb_strtolower($r['full_name'])] = true;
            if (!empty($r['guardian_name'])) $reserved[mb_strtolower($r['guardian_name'])] = true;
        }
        $this->reservedFree = array_diff_key($reserved, $inSystem);

        foreach (DB::table('users')->where('email', 'like', '%@odcat.dataset')->get(['id', 'email', 'role']) as $u) {
            $this->kidneySeeded[strtolower($u->email)] = [(int) $u->id, $u->role];
        }

        $this->roleIds = DB::table('roles')->where('guard_name', 'web')->pluck('id', 'name')->all();
    }

    private function record(string $type, string $datasetId, array $row, int $userId, string $action, array $notes = []): void
    {
        $this->buffer['dataset_records'][] = [
            'dataset'     => self::DATASET,
            'record_type' => $type,
            'dataset_id'  => $datasetId,
            'source'      => $row['source'],
            'source_id'   => $row['source_id'],
            'user_id'     => $userId,
            'action'      => $action,
            'payload'     => json_encode(['row' => $row, 'notes' => $notes], JSON_UNESCAPED_UNICODE),
            'created_at'  => now(),
            'updated_at'  => now(),
        ];
        $this->counts["{$type}:{$action}"] = ($this->counts["{$type}:{$action}"] ?? 0) + 1;
    }

    private function assignRole(int $userId, string $role): void
    {
        $this->buffer['model_has_roles'][] = [
            'role_id'    => $this->roleIds[$role],
            'model_type' => User::class,
            'model_id'   => $userId,
        ];
    }

    private function password(string $plain): string
    {
        return $this->passwords[$plain] ??= Hash::make($plain);
    }

    private function registeredAt(string $date): Carbon
    {
        return Carbon::parse($date)->setTime(9, 0);
    }

    private ?int $superAdmin = null;
    private function superAdminId(): ?int
    {
        return $this->superAdmin ??= User::where('role', 'super_admin')->orderBy('id')->value('id');
    }

    private function forgetCaches(): void
    {
        foreach (['hospitals:overview:v1', 'allocation:hospital-distances', 'governance:snapshot',
                  'public:overview:v1', 'public:login:v1'] as $key) {
            Cache::forget($key);
        }
        \App\Support\DataCache::bump();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function readCsv(string $path): array
    {
        $h = fopen($path, 'r');
        $headers = fgetcsv($h);
        $headers[0] = preg_replace('/^\xEF\xBB\xBF/', '', $headers[0]); // BOM
        $rows = [];
        while (($line = fgetcsv($h)) !== false) {
            if ($line === [null]) continue;
            $rows[] = array_combine($headers, $line);
        }
        fclose($h);
        return $rows;
    }

    private function dryRun(array $files, array $done): int
    {
        $this->prepare($files);
        $plan = [];
        foreach (['donors' => 'donor', 'recipients' => 'recipient'] as $f => $type) {
            $idKey = "{$type}_id";
            foreach ($files[$f] as $r) {
                if (isset($done[$r[$idKey]])) { $plan[$type]['skip'] = ($plan[$type]['skip'] ?? 0) + 1; continue; }
                $k = $this->alreadyLoaded($type, $r) ? 'link' : 'create';
                $plan[$type][$k] = ($plan[$type][$k] ?? 0) + 1;
                if ($k === 'create') {
                    $this->uniqueName($r['full_name'], $r['gender'], $r[$idKey]);
                    if (($r['account_type'] ?? '') === 'guardian') {
                        $this->uniqueName($r['guardian_name'], PakistaniNames::genderOf($r['guardian_name']), $r[$idKey] . '-guardian');
                    }
                }
            }
        }
        $hosp = collect($files['hospitals'])->reject(fn ($h) => isset($done[$h['hospital_id']]))->count();
        $this->table(['', 'Create', 'Link (already in the system)', 'Skip (imported before)'], [
            ['Hospitals', $hosp, 0, count($files['hospitals']) - $hosp],
            ['Donors', $plan['donor']['create'] ?? 0, $plan['donor']['link'] ?? 0, $plan['donor']['skip'] ?? 0],
            ['Recipients', $plan['recipient']['create'] ?? 0, $plan['recipient']['link'] ?? 0, $plan['recipient']['skip'] ?? 0],
        ]);
        $this->line("Names that would change because someone in the system already has them: {$this->renamed}");
        $this->comment('Dry run: nothing was written.');
        return self::SUCCESS;
    }
}
