<?php

namespace Database\Seeders;

use App\Models\Organ;
use App\Models\OrganEvent;
use App\Models\TransplantFollowUp;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Module 10 demo history: ~2.5 years of past transplants and their follow-ups.
 *
 * The live demo data has three transplanted organs, which is nothing to compute
 * a survival rate - let alone a correlation - from. This adds a plausible
 * history so the outcome dashboard, the governance alerts (Module 11) and the
 * public portal (Module 12) have something real to show.
 *
 *   php artisan db:seed --class=OutcomeDemoSeeder
 *
 * The outcomes are generated from stated rules rather than at random, so the
 * analytics have genuine patterns to find:
 *  - survival differs by organ (kidney best, lung worst - the real ordering);
 *  - long cold ischemia raises graft failure, sharply past the limit;
 *  - the most urgent recipients do somewhat worse (they are sicker);
 *  - one centre runs below the network, so Module 11 has a variance to flag.
 *
 * Deterministic (fixed seed) and safe to re-run: it skips itself if its own
 * rows already exist. Everything it creates is marked - organ events say
 * "Seeded outcome history." and follow-ups say "Seeded demo follow-up." - so it
 * can be told apart from, and removed without touching, real records.
 */
class OutcomeDemoSeeder extends Seeder
{
    public const NOTE = 'Seeded demo follow-up.';
    public const EVENT = 'Seeded outcome history.';

    public function run(): void
    {
        if (TransplantFollowUp::where('notes', self::NOTE)->exists()) {
            $this->command?->info('  outcome history: already present, skipped');
            return;
        }

        $hospitals = User::where('role', 'hospital')->where('status', 'approved')->orderBy('id')->get();
        if ($hospitals->isEmpty()) { $this->command?->warn('  outcome history: no approved hospitals, skipped'); return; }

        $recipients = User::where('role', 'recipient')->whereHas('recipientProfile')->with('recipientProfile')->orderBy('id')->get();
        $donors = User::where('role', 'donor')->orderBy('id')->pluck('id');
        $doctors = User::where('role', 'doctor')->get()->groupBy('linked_hospital_id');

        mt_srand(20261208);
        $rand = fn () => mt_rand() / mt_getrandmax();

        // 1-year patient survival baseline per organ; graft survival is lower.
        $organs = [
            // type       weight  patient  graft-loss-extra
            ['kidney',    55,     0.96,    0.04],
            ['liver',     25,     0.88,    0.04],
            ['heart',      8,     0.87,    0.03],
            ['lung',       6,     0.82,    0.05],
            ['pancreas',   6,     0.92,    0.08],
        ];
        $pickOrgan = function () use ($organs, $rand) {
            $x = $rand() * array_sum(array_column($organs, 1));
            foreach ($organs as $o) { if (($x -= $o[1]) <= 0) return $o; }
            return $organs[0];
        };

        // Per-centre adjustment to 1-year mortality. The fourth centre is the
        // under-performer Module 11's baseline alert should catch.
        $centreRisk = [0 => 0.0, 1 => -0.02, 2 => 0.01, 3 => 0.13, 4 => 0.0];

        $complicationPool = ['acute_rejection', 'infection', 'delayed_graft_function', 'surgical', 'vascular_thrombosis', 'chronic_rejection', 'other'];

        $total = 130;
        $made = 0; $followUps = 0;

        DB::transaction(function () use (&$made, &$followUps, $total, $hospitals, $recipients, $donors, $doctors, $rand, $pickOrgan, $centreRisk, $complicationPool) {
            for ($i = 0; $i < $total; $i++) {
                $hIdx = $i % $hospitals->count();
                $hospital = $hospitals[$hIdx];
                [$type, , $baseSurvival, $graftExtra] = $pickOrgan();

                $recipient = $recipients->get($i % max(1, $recipients->count()));
                $urgency = (float) ($recipient?->recipientProfile?->urgency_score ?? 5);

                // Spread over the last ~30 months, newest within the last few weeks.
                $transplanted = now()->subDays(10 + (int) round($rand() * 900))->setTime(8 + mt_rand(0, 10), mt_rand(0, 59));

                // Cold ischemia as a fraction of the limit: mostly well inside it,
                // a tail running close to it, and a few past it.
                $limit = Organ::limitFor($type);
                $r = $rand();
                $ratio = $r < 0.70 ? 0.15 + $rand() * 0.45 : ($r < 0.93 ? 0.6 + $rand() * 0.38 : 1.0 + $rand() * 0.15);
                $recovered = $transplanted->copy()->subMinutes((int) round($ratio * $limit));

                $organ = Organ::create([
                    'donor_user_id'      => $donors->isNotEmpty() ? $donors[$i % $donors->count()] : null,
                    'recipient_user_id'  => $recipient?->id,
                    'hospital_id'        => $hospital->id,
                    'organ_type'         => $type,
                    'reference'          => $this->reference($transplanted->year),
                    'status'             => 'transplanted',
                    'recovered_at'       => $recovered,
                    'cold_ischemia_limit_minutes' => $limit,
                    'transplanted_at'    => $transplanted,
                    // Historical: never raise a live cold-chain alert for it.
                    'breach_notified_at' => $ratio >= 1 ? $transplanted : null,
                ]);
                // created_at in the past too, so "recently added" lists are not flooded.
                $organ->forceFill(['created_at' => $recovered, 'updated_at' => $transplanted])->saveQuietly();

                OrganEvent::record($organ->id, 'recovered', 'Organ recovered', self::EVENT, null, [], $recovered);
                OrganEvent::record($organ->id, 'transplanted', 'Transplanted', self::EVENT, null, [], $transplanted);
                $made++;

                // ---- the outcome this transplant will have, decided up front
                $mortality = (1 - $baseSurvival) + ($centreRisk[$hIdx] ?? 0)
                    + ($urgency >= 9 ? 0.07 : ($urgency >= 7 ? 0.02 : 0))
                    + ($ratio >= 1 ? 0.05 : 0);
                $graftLoss = $graftExtra + ($ratio >= 1 ? 0.25 : ($ratio >= 0.75 ? 0.10 : 0)) + ($centreRisk[$hIdx] ?? 0) / 2;

                // When (as a fraction of the first year) the event happens.
                $deathAt = $rand() < $mortality ? $rand() : null;          // fraction of 365 days
                $graftFailAt = $rand() < $graftLoss ? $rand() * 0.9 : null;
                $complicationRisk = 0.18 + ($ratio >= 0.75 ? 0.12 : 0) + ($urgency >= 9 ? 0.06 : 0) + ($centreRisk[$hIdx] ?? 0)
                    // Complications have been falling over time - a real trend for 10.2 to show.
                    + max(0, ($transplanted->diffInDays(now()) - 300) / 900 * 0.12);

                $doctor = optional($doctors->get($hospital->id))->first();
                $dead = false; $failed = false;

                foreach (TransplantFollowUp::milestoneKeys() as $m) {
                    $days = TransplantFollowUp::milestoneDays($m);
                    $due = $transplanted->copy()->addDays($days);
                    if ($due->isFuture() || $dead) break;

                    // A few follow-ups are simply missing - lost to follow-up, or
                    // overdue - which is what the "unknown" handling is for.
                    if ($rand() < 0.07) continue;

                    $frac = $days / 365;
                    if ($deathAt !== null && $deathAt <= $frac) $dead = true;
                    if ($graftFailAt !== null && $graftFailAt <= $frac) $failed = true;

                    $comps = [];
                    $p = $m === '30d' ? $complicationRisk : $complicationRisk * 0.7;
                    if ($rand() < $p) {
                        $comps[] = $m === '30d'
                            ? $complicationPool[mt_rand(0, 3)]                   // early: rejection, infection, DGF, surgical
                            : $complicationPool[mt_rand(0, count($complicationPool) - 1)];
                        if ($rand() < 0.2) $comps[] = 'infection';
                    }
                    if ($failed) $comps[] = $m === '30d' ? 'acute_rejection' : 'chronic_rejection';
                    $comps = array_values(array_unique($comps));

                    $assessed = $due->copy()->addDays(mt_rand(-5, 12));
                    if ($assessed->isFuture()) $assessed = now()->copy();

                    TransplantFollowUp::create([
                        'organ_id'          => $organ->id,
                        'hospital_id'       => $hospital->id,
                        'recipient_user_id' => $recipient?->id,
                        'milestone'         => $m,
                        'patient_status'    => $dead ? 'deceased' : 'alive',
                        'graft_status'      => ($failed || $dead) ? 'failed' : 'functioning',
                        'complications'     => $comps,
                        'cause_of_death'    => $dead ? ['Sepsis', 'Cardiovascular event', 'Graft failure with multi-organ failure', 'Post-operative haemorrhage'][mt_rand(0, 3)] : null,
                        'notes'             => self::NOTE,
                        'assessed_on'       => $assessed->toDateString(),
                        'recorded_by'       => $doctor?->id,
                        'created_at'        => $assessed,
                        'updated_at'        => $assessed,
                    ]);
                    $followUps++;
                }
            }
        });

        $this->command?->info("  outcome history: +{$made} past transplants, +{$followUps} follow-ups");
    }

    private function reference(int $year): string
    {
        $n = Organ::where('reference', 'like', "ORG-{$year}-%")->count() + 1;
        do {
            $ref = sprintf('ORG-%d-%04d', $year, $n++);
        } while (Organ::where('reference', $ref)->exists());
        return $ref;
    }
}
