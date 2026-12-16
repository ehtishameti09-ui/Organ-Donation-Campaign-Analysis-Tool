<?php

namespace Tests\Feature;

use App\Models\AllocationDecision;
use App\Models\AllocationPolicy;
use App\Models\AllocationRun;
use App\Models\GovernanceAlert;
use App\Models\Organ;
use App\Models\RecipientProfile;
use App\Models\TransplantFollowUp;
use App\Models\User;
use App\Services\PublicStatistics;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Module 12 — Public Campaign Analysis & Awareness Portal.
 *
 * What has to hold:
 *  - it works without signing in, and never names a hospital or a person;
 *  - no figure describes fewer than 10 people (config public_portal.min_cell),
 *    directly or by subtraction
 *    (a second cell is hidden; a part-quarter or part-year is never published);
 *  - survival is Module 10's definition and the fairness summary is Module 11's
 *    data, so the public figures agree with the clinical ones;
 *  - the reports download as CSV with the same protection applied.
 */
class PublicPortalTest extends TestCase
{
    use RefreshDatabase;

    private ?AllocationPolicy $policy = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        Cache::flush();
        // Mid Q4 2026: the reference date is 30 Sep 2026, the last complete year 2025.
        $this->travelTo(Carbon::parse('2026-11-15 12:00:00'));
    }

    private function makeUser(string $role, array $attrs = []): User
    {
        $u = User::create(array_merge([
            'name'                  => ucfirst($role) . ' ' . fake()->unique()->randomNumber(5),
            'email'                 => $role . fake()->unique()->randomNumber(6) . '@test.local',
            'password'              => 'Password@123',
            'role'                  => $role,
            'status'                => 'approved',
            'email_verified_at'     => now(),
            'registration_complete' => true,
        ], $attrs));
        $u->syncRoles([$role]);
        return $u;
    }

    private function stats(): PublicStatistics
    {
        return app(PublicStatistics::class);
    }

    private function overview(): array
    {
        return $this->getJson('/api/public/overview')->assertOk()->json();
    }

    /** A recipient on the waiting list since $listed. */
    private function recipient(string $listed, string $organ = 'kidney', array $profile = [], array $user = []): User
    {
        $u = $this->makeUser('recipient', $user);
        RecipientProfile::create(array_merge([
            'user_id' => $u->id, 'organ_needed' => $organ, 'blood_type' => 'O+',
            'verification_status' => 'approved', 'case_status' => 'approved',
            'submission_date' => Carbon::parse($listed),
        ], $profile));
        return $u;
    }

    /** $n transplants of $organ on $date, each with a 1-year follow-up ($dead of them deceased). */
    private function transplants(User $hospital, int $n, string $organ, string $date, int $dead = 0, ?User $recipient = null): void
    {
        for ($i = 0; $i < $n; $i++) {
            $at = Carbon::parse($date);
            $o = Organ::create([
                'hospital_id' => $hospital->id, 'organ_type' => $organ, 'reference' => Organ::nextReference(),
                'recipient_user_id' => $recipient?->id,
                'status' => 'transplanted', 'recovered_at' => $at->copy()->subHours(4),
                'transplanted_at' => $at, 'cold_ischemia_limit_minutes' => Organ::limitFor($organ),
            ]);
            if ($at->copy()->addYear() <= now()) {
                $dies = $i < $dead;
                TransplantFollowUp::create([
                    'organ_id' => $o->id, 'hospital_id' => $hospital->id, 'milestone' => '1y',
                    'patient_status' => $dies ? 'deceased' : 'alive', 'graft_status' => $dies ? 'failed' : 'functioning',
                    'complications' => [], 'cause_of_death' => $dies ? 'Sepsis' : null,
                    'assessed_on' => $at->copy()->addYear()->toDateString(),
                ]);
            }
        }
    }

    // ============================================================ privacy

    public function test_small_counts_are_hidden_and_a_second_cell_protects_them(): void
    {
        $s = $this->stats();
        $this->assertSame(10, $s->minCell(), 'the shipped threshold');
        $this->assertSame(0, $s->count(0));
        $this->assertNull($s->count(1));
        $this->assertNull($s->count(9));
        $this->assertSame(10, $s->count(10));

        // One small cell next to a published total would be recoverable: hide the next smallest too.
        $this->assertSame(['heart' => null, 'liver' => null, 'kidney' => 40], $s->breakdown(['heart' => 3, 'liver' => 12, 'kidney' => 40]));
        // Zeros say nothing about anyone and stay.
        $this->assertSame(['heart' => 0, 'kidney' => 40], $s->breakdown(['heart' => 0, 'kidney' => 40]));
        // Two small cells already protect each other.
        $this->assertSame(['a' => null, 'b' => null, 'c' => 19], $s->breakdown(['a' => 2, 'b' => 7, 'c' => 19]));

        // In a quarterly series the partner comes from the same year, so the annual report cannot separate them.
        $this->assertSame(
            ['2025-Q1' => null, '2025-Q2' => null, '2025-Q3' => 20, '2026-Q1' => 11],
            $s->quarterlyBreakdown(['2025-Q1' => 3, '2025-Q2' => 12, '2025-Q3' => 20, '2026-Q1' => 11])
        );

        // Rates that add up to a whole are protected by their group sizes.
        $r = $s->rates(['heart' => ['n' => 3, 'rate' => 66.7], 'liver' => ['n' => 12, 'rate' => 91.7], 'kidney' => ['n' => 30, 'rate' => 90.0]]);
        $this->assertSame(['rate' => null, 'n' => null], $r['heart']);
        $this->assertSame(['rate' => null, 'n' => null], $r['liver']);
        $this->assertSame(['rate' => 90.0, 'n' => 30], $r['kidney']);
    }

    public function test_the_portal_needs_no_sign_in_and_names_no_one(): void
    {
        $h = $this->makeUser('hospital', ['name' => 'Saint Zebedee Transplant Centre']);
        $patient = $this->recipient('2025-03-01', user: ['name' => 'Qudsia Farooqui', 'email' => 'qudsia.private@test.local']);
        $this->transplants($h, 10, 'kidney', '2025-02-10', recipient: $patient);
        for ($i = 0; $i < 10; $i++) $this->recipient('2025-04-01');

        $res = $this->getJson('/api/public/overview')->assertOk();
        $body = $res->getContent();
        foreach (['Saint Zebedee', 'Qudsia', 'qudsia.private', 'ORG-', 'user_id', 'hospital_id'] as $leak) {
            $this->assertStringNotContainsString($leak, $body, "the public overview must not contain {$leak}");
        }
        $res->assertJsonPath('headline.transplants_total', 10)->assertJsonPath('min_cell', 10);
    }

    public function test_a_small_organ_group_is_hidden_everywhere(): void
    {
        $h = $this->makeUser('hospital');
        $this->transplants($h, 3, 'heart', '2025-02-10', dead: 1);
        $this->transplants($h, 12, 'liver', '2025-03-10');
        $this->transplants($h, 30, 'kidney', '2025-04-10', dead: 2);

        $d = $this->overview();
        $byOrgan = collect($d['transplants']['by_organ'])->keyBy('key');
        $this->assertNull($byOrgan['heart']['value']);
        $this->assertNull($byOrgan['liver']['value']);   // its partner
        $this->assertSame(30, $byOrgan['kidney']['value']);

        $survival = collect($d['survival']['by_organ_1y'])->keyBy('key');
        $this->assertNull($survival['heart']['patient']['rate']);
        $this->assertNull($survival['liver']['patient']['rate']);
        $this->assertEquals(93.3, $survival['kidney']['patient']['rate']);
    }

    public function test_the_quarter_in_progress_is_never_published(): void
    {
        $h = $this->makeUser('hospital');
        $this->transplants($h, 10, 'kidney', '2026-08-10');
        $this->transplants($h, 3, 'kidney', '2026-10-20');   // Q4 2026, still in progress

        $d = $this->overview();
        $this->assertSame('2026-09-30', $d['as_of']);
        $this->assertSame(10, $d['headline']['transplants_total']);
        $this->assertSame('Q3 2026', collect($d['transplants']['by_quarter'])->last()['label']);
        $this->assertSame(10, collect($d['transplants']['by_quarter'])->last()['value']);

        // Nor is the year in progress: no 2026 report until 2026 is over.
        $this->assertNotContains(2026, $d['report_years']);
        $this->getJson('/api/public/reports/annual-statistics.csv?year=2026')->assertStatus(422);
    }

    // ======================================================= definitions

    public function test_survival_is_module_10s_definition(): void
    {
        $h = $this->makeUser('hospital');
        $this->transplants($h, 10, 'kidney', '2025-01-15', dead: 2);
        $this->transplants($h, 2, 'kidney', '2025-12-15');   // 1-year outcome not known yet: left out, not guessed

        $d = $this->overview();
        $this->assertEquals(['rate' => 80.0, 'n' => 10], $d['headline']['one_year_survival']);

        $m10 = app(\App\Services\OutcomeAnalytics::class)->summary(app(\App\Services\OutcomeAnalytics::class)->rows(), '1y');
        $this->assertEquals($m10['patient_survival']['rate'], $d['headline']['one_year_survival']['rate']);
    }

    public function test_the_waiting_list_counts_verified_patients_not_yet_transplanted(): void
    {
        $h = $this->makeUser('hospital');
        for ($i = 0; $i < 11; $i++) $this->recipient('2025-06-01');
        $this->recipient('2025-06-01', profile: ['verification_status' => 'pending']);
        $this->recipient('2025-06-01', profile: ['case_status' => 'rejected']);
        $this->recipient('2025-06-01', user: ['banned' => true]);
        $done = $this->recipient('2025-06-01');
        $this->transplants($h, 1, 'kidney', '2026-02-01', recipient: $done);
        $this->recipient('2026-10-05');   // listed after the reference date

        $d = $this->overview();
        $this->assertSame(11, $d['headline']['waiting']);
        // On the list at the end of Q4 2025 the transplanted patient still counted.
        $q = collect($d['waiting']['by_quarter'])->keyBy('label');
        $this->assertSame(12, $q['Q4 2025']['waiting']);
        $this->assertSame(11, $q['Q3 2026']['waiting']);
    }

    public function test_the_fairness_summary_is_module_11s_data_without_names(): void
    {
        $h = $this->makeUser('hospital', ['name' => 'Hospital Kept Private']);
        $this->policy = AllocationPolicy::create(['version' => 'pub-1', 'name' => 'Test', 'weights' => ['urgency' => 1], 'is_active' => true]);
        for ($i = 0; $i < 10; $i++) {
            $chosen = $this->makeUser('recipient');
            $other = $this->makeUser('recipient');
            $run = AllocationRun::create([
                'policy_id' => $this->policy->id, 'donor_user_id' => $this->makeUser('donor')->id, 'organ' => 'kidney',
                'weights_snapshot' => [], 'dataset_snapshot' => [], 'candidate_count' => 2,
                'results' => [
                    ['user_id' => $chosen->id, 'age' => 30, 'gender' => $i < 5 ? 'Female' : 'Male'],
                    ['user_id' => $other->id, 'age' => 50, 'gender' => 'Female'],
                ],
            ]);
            AllocationDecision::create([
                'allocation_run_id' => $run->id, 'selected_recipient_id' => $chosen->id,
                'selected_rank' => $i < 2 ? 2 : 1, 'was_override' => $i < 2, 'was_rejected' => false,
                'override_reason' => $i < 2 ? 'Clinical judgement recorded in the chart.' : null,
                'decided_by' => $h->id, 'hospital_id' => $h->id, 'status' => 'confirmed',
            ]);
        }
        GovernanceAlert::create([
            'rule' => 'override_rate', 'severity' => 'warning', 'hospital_id' => $h->id, 'subject_key' => "hospital:{$h->id}",
            'subject_label' => 'Hospital Kept Private', 'title' => 'Hospital Kept Private: override rate 25%', 'message' => 'x',
            'first_detected_at' => now()->subDays(3), 'last_detected_at' => now(),
        ]);

        $f = $this->overview()['fairness'];
        $this->assertSame(10, $f['decisions']);
        $this->assertEquals(80.0, $f['top_ranked']['rate']);
        $this->assertEquals(-10.0, $f['age']['difference']);          // chosen 30 vs pools averaging 40
        $this->assertEquals(50.0, $f['gender']['chosen_women_pct']);
        $this->assertEquals(75.0, $f['gender']['waitlist_women_pct']);
        $this->assertNull($f['governance']['alerts_raised']);         // one alert: fewer than 10

        $csv = $this->get('/api/public/reports/fairness-summary.csv')->assertOk();
        $this->assertStringContainsString('text/csv', $csv->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment', $csv->headers->get('Content-Disposition'));
        $text = $csv->streamedContent();
        $this->assertStringContainsString('Went to the top-ranked candidate', $text);
        $this->assertStringNotContainsString('Hospital Kept Private', $text);
    }

    // ============================================================ reports

    public function test_the_annual_report_downloads_with_the_same_protection(): void
    {
        $h = $this->makeUser('hospital', ['name' => 'Annual Report Hospital']);
        $this->transplants($h, 3, 'heart', '2025-02-10');
        $this->transplants($h, 12, 'liver', '2025-03-10');
        $this->transplants($h, 20, 'kidney', '2025-05-10', dead: 1);

        $res = $this->get('/api/public/reports/annual-statistics.csv?year=2025')->assertOk();
        $this->assertStringContainsString('odcat-annual-transplant-statistics-2025.csv', $res->headers->get('Content-Disposition'));
        $text = $res->streamedContent();
        $this->assertStringNotContainsString('Annual Report Hospital', $text);
        $this->assertMatchesRegularExpression('/^Heart,<10,/m', $text);
        $this->assertMatchesRegularExpression('/^Liver,<10,/m', $text);     // hidden as Heart's partner
        $this->assertMatchesRegularExpression('/^Kidney,20,/m', $text);
        $this->assertMatchesRegularExpression('/^"All organs",35,/m', $text);

        $this->getJson('/api/public/reports/annual-statistics.csv?year=1999')->assertStatus(422);
    }

    public function test_page_data_tolerates_a_shared_network_but_downloads_are_limited(): void
    {
        // Many people behind one address (a hospital network) polling the sign-in figures.
        for ($i = 0; $i < 80; $i++) $this->getJson('/api/stats/public')->assertOk();
        $this->getJson('/api/public/overview')->assertOk();

        for ($i = 0; $i < 20; $i++) $this->get('/api/public/reports/fairness-summary.csv')->assertOk();
        $this->get('/api/public/reports/fairness-summary.csv')->assertStatus(429);
        // The page itself is unaffected by the download limit.
        $this->getJson('/api/public/overview')->assertOk();
    }

    public function test_the_sign_in_page_shows_real_transplants_not_donors(): void
    {
        $h = $this->makeUser('hospital');
        for ($i = 0; $i < 12; $i++) $this->makeUser('donor');
        $this->transplants($h, 10, 'kidney', '2025-05-10');

        $this->getJson('/api/stats/public')->assertOk()
            ->assertJsonPath('transplants', 10)
            ->assertJsonPath('activeDonors', 12)
            ->assertJsonPath('hospitals', 1);
    }
}
