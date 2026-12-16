<?php

namespace Tests\Feature;

use App\Models\DatasetRecord;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * dataset:import brings the ODCAT dataset in without duplicates, and
 * dataset:remove takes out exactly what it added.
 */
class DatasetImportTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;
    private User $kidneyPatient;
    private User $demoDonor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);

        // Already in the system before the import: a kidney CSV patient loaded
        // by KidneyDatasetSeeder, and a demo donor whose name a dataset row uses.
        $this->kidneyPatient = $this->makeUser('recipient', ['name' => 'Kiran Malik', 'email' => 'patient.p5501@odcat.dataset']);
        $this->demoDonor = $this->makeUser('donor', ['name' => 'Salman Bashir', 'email' => 'salman@demo.test']);
        $this->makeUser('super_admin', ['name' => 'Root Admin', 'email' => 'root@odcat.com']);

        $this->dir = storage_path('framework/testing/dataset-' . uniqid());
        File::ensureDirectoryExists($this->dir);
        $this->writeCsv('hospitals', [
            ['hospital_id' => 'HSP-001', 'source' => 'hospitals.xlsx', 'source_id' => 'H001', 'hospital_name' => 'National Multan Specialist Hospital',
             'city' => 'Multan', 'province' => 'Punjab', 'city_type' => 'urban', 'hospital_address' => 'Multan, Punjab, Pakistan',
             'latitude' => '30.16466', 'longitude' => '71.53295', 'registration_number' => 'HRN-DS-0001', 'license_number' => 'TPL-DS-0001',
             'contact_person' => 'Dr. Naveed Mansoor', 'email' => 'hsp-001@odcat-dataset.test', 'transplant_capacity_per_month' => '43',
             'available_surgeons' => '5', 'changes' => '', 'generated_fields' => ''],
        ]);
        $donor = fn (array $o) => array_merge([
            'source' => 'donors.xlsx', 'gender' => 'Male', 'dob' => '1985-11-25', 'age_at_registration' => '39', 'blood_type' => 'O+',
            'pledged_organs' => 'kidney;liver', 'donation_type' => 'deceased', 'city' => 'Multan', 'province' => 'Punjab',
            'address' => 'Multan, Punjab, Pakistan', 'preferred_hospital_id' => 'HSP-001', 'registration_date' => '2025-06-03',
            'medical_clearance' => 'yes', 'donor_status' => 'active', 'verification_status' => 'approved', 'case_status' => 'approved',
            'family_informed' => 'yes', 'weight_kg' => '', 'changes' => '', 'generated_fields' => '',
        ], $o);
        $this->writeCsv('donors', [
            $donor(['donor_id' => 'DNR-00001', 'source_id' => 'D00001', 'full_name' => 'Junaid Abbasi', 'cnic' => '00000-0000001-3',
                    'email' => 'dnr-00001@odcat-dataset.test', 'donor_status' => 'inactive', 'case_status' => 'submitted']),
            $donor(['donor_id' => 'DNR-00002', 'source_id' => 'D00002', 'full_name' => 'Salman Bashir', 'cnic' => '00000-0000002-5',
                    'email' => 'dnr-00002@odcat-dataset.test']),
        ]);
        $recipient = fn (array $o) => array_merge([
            'source' => 'recipients.xlsx+waitlist.xlsx', 'gender' => 'Male', 'dob' => '1973-04-04', 'age_at_registration' => '52',
            'account_type' => 'personal', 'guardian_name' => '', 'guardian_relationship' => '', 'guardian_cnic' => '', 'blood_type' => 'B+',
            'organ_needed' => 'kidney', 'diagnosis' => 'Polycystic kidney disease, CKD stage 5', 'urgency_level' => 'medium',
            'urgency_score' => '6.4', 'comorbidity' => '7.7', 'survival_estimate' => '45', 'urgency_self' => 'moderate', 'city' => 'Multan',
            'province' => 'Punjab', 'hospital_id' => 'HSP-001', 'registration_date' => '2024-04-06', 'days_on_waitlist' => '983',
            'waitlist_status' => 'waiting', 'verification_status' => 'approved', 'case_status' => 'approved', 'weight_kg' => '',
            'bmi' => '', 'changes' => '', 'generated_fields' => '',
        ], $o);
        $this->writeCsv('recipients', [
            $recipient(['recipient_id' => 'RCP-00003', 'source_id' => 'R00003', 'full_name' => 'Ali Hassan', 'dob' => '2010-03-04',
                        'cnic' => '', 'email' => 'rcp-00003@odcat-dataset.test', 'account_type' => 'guardian',
                        'guardian_name' => 'Sumaira Hassan', 'guardian_relationship' => 'Mother', 'guardian_cnic' => '00000-0002203-6']),
            $recipient(['recipient_id' => 'RCP-00004', 'source_id' => 'R00004', 'full_name' => 'Hina Rauf', 'gender' => 'Female',
                        'cnic' => '00000-0002204-8', 'email' => 'rcp-00004@odcat-dataset.test', 'waitlist_status' => 'removed',
                        'case_status' => 'rejected', 'weight_kg' => '61.5', 'bmi' => '22.4']),
            $recipient(['recipient_id' => 'RCP-01201', 'source' => 'kidney_csv', 'source_id' => 'P5501', 'full_name' => 'Kiran Raza',
                        'gender' => 'Female', 'cnic' => '00000-0003401-2', 'email' => 'rcp-01201@odcat-dataset.test']),
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function makeUser(string $role, array $attrs): User
    {
        $u = User::create(array_merge(['password' => 'Password@123', 'role' => $role, 'status' => 'approved',
            'email_verified_at' => now(), 'registration_complete' => true], $attrs));
        $u->syncRoles([$role]);
        return $u;
    }

    private function writeCsv(string $name, array $rows): void
    {
        $h = fopen("{$this->dir}/{$name}.csv", 'w');
        fputcsv($h, array_keys($rows[0]));
        foreach ($rows as $r) fputcsv($h, $r);
        fclose($h);
    }

    private function import(): void
    {
        $this->artisan('dataset:import', ['path' => $this->dir])->assertSuccessful();
    }

    public function test_import_creates_everyone_once_and_sends_nothing(): void
    {
        Mail::fake();
        Notification::fake();
        $before = User::count();

        $this->import();
        $this->import(); // a second run adds nothing

        $this->assertSame($before + 5, User::count()); // 1 hospital, 2 donors, 2 recipients
        $this->assertSame(6, DatasetRecord::count());
        Mail::assertNothingSent();
        Notification::assertNothingSent();

        $hospital = User::where('email', 'hsp-001@odcat-dataset.test')->firstOrFail();
        $this->assertSame('approved', $hospital->status);
        $this->assertTrue($hospital->hasRole('hospital'));
        $this->assertSame('Multan', $hospital->hospitalProfile->city);

        // Inactive donor: withdrawn, so kept out of matching.
        $inactive = User::where('email', 'dnr-00001@odcat-dataset.test')->firstOrFail();
        $this->assertNotNull($inactive->donorProfile->withdrawn_at);
        $this->assertSame(['kidney', 'liver'], $inactive->donorProfile->pledged_organs);
        $this->assertSame($hospital->id, (int) $inactive->preferred_hospital_id);
        $this->assertSame('00000-0000001-3', $inactive->clinicalProfile->cnic);
        $this->assertSame('DNR-00001', $inactive->unique_id);
        $this->assertSame('2025-06-03', $inactive->created_at->toDateString());

        // Guardian account: the account is the parent, the case is the child.
        $guardian = User::where('email', 'rcp-00003@odcat-dataset.test')->firstOrFail();
        $this->assertSame('Sumaira Hassan', $guardian->name);
        $this->assertSame('Ali Hassan', $guardian->recipientProfile->patient_name);
        $this->assertNull($guardian->clinicalProfile->cnic);

        $removed = User::where('email', 'rcp-00004@odcat-dataset.test')->firstOrFail();
        $this->assertSame('rejected', $removed->recipientProfile->case_status);
        $this->assertSame('Weight: 61.5 kg · BMI: 22.4', $removed->recipientProfile->lab_values);
        $this->assertSame(983, $removed->recipientProfile->days_on_waitlist);
    }

    public function test_people_already_in_the_system_are_not_copied_or_changed(): void
    {
        $this->import();

        // The kidney patient is linked, not created again, and left as is.
        $this->assertFalse(User::where('email', 'rcp-01201@odcat-dataset.test')->exists());
        $this->assertSame('linked', DatasetRecord::where('dataset_id', 'RCP-01201')->value('action'));
        $this->assertSame($this->kidneyPatient->id, (int) DatasetRecord::where('dataset_id', 'RCP-01201')->value('user_id'));
        $this->assertSame('Kiran Malik', $this->kidneyPatient->fresh()->name);

        // A dataset name someone already has is changed, keeping the surname.
        $donor = User::where('email', 'dnr-00002@odcat-dataset.test')->firstOrFail();
        $this->assertNotSame('Salman Bashir', $donor->name);
        $this->assertStringEndsWith(' Bashir', $donor->name);
        $this->assertSame(1, User::where('name', 'Salman Bashir')->count());
        $this->assertStringContainsString('name changed', DatasetRecord::where('dataset_id', 'DNR-00002')->first()->payload['notes'][0]);
    }

    public function test_remove_takes_out_only_what_the_import_created(): void
    {
        $this->import();
        $hospitalId = User::where('email', 'hsp-001@odcat-dataset.test')->value('id');
        $donorId = User::where('email', 'dnr-00002@odcat-dataset.test')->value('id');

        // Later activity: an outside donor picks the dataset hospital, and a
        // dataset donor gets a login token and a notification.
        $this->demoDonor->update(['preferred_hospital_id' => $hospitalId]);
        User::find($donorId)->createToken('t');
        DB::table('notifications')->insert(['user_id' => $donorId, 'type' => 'info', 'title' => 'Hello', 'message' => 'Hi', 'created_at' => now(), 'updated_at' => now()]);

        $others = User::whereNotIn('email', ['hsp-001@odcat-dataset.test'])->where('email', 'not like', '%@odcat-dataset.test')->pluck('id')->sort()->values();

        $this->artisan('dataset:remove', ['--force' => true])->assertSuccessful();

        $this->assertSame(0, User::where('email', 'like', '%@odcat-dataset.test')->count());
        $this->assertSame(0, DatasetRecord::count());
        $this->assertSame(0, DB::table('donor_profiles')->where('user_id', $donorId)->count());
        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $donorId)->count());
        $this->assertSame(0, DB::table('notifications')->where('user_id', $donorId)->count());
        $this->assertSame(0, DB::table('model_has_roles')->where('model_id', $donorId)->count());

        // Everyone else is still there, untouched apart from the cleared hospital.
        $this->assertEquals($others->all(), User::pluck('id')->sort()->values()->all());
        $this->assertSame('Kiran Malik', $this->kidneyPatient->fresh()->name);
        $this->assertNull($this->demoDonor->fresh()->preferred_hospital_id);

        // And it can be imported again afterwards.
        $this->import();
        $this->assertSame(6, DatasetRecord::count());
    }
}
