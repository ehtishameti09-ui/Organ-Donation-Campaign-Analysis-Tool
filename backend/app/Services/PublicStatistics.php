<?php

namespace App\Services;

use App\Models\AllocationDecision;
use App\Models\GovernanceAlert;
use App\Models\Organ;
use App\Models\RecipientProfile;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Module 12 — the figures the public portal is allowed to show.
 *
 * PRIVACY. Everything here is a combined total for the whole network: no
 * hospital, patient, donor or staff member is named or identified, and nothing
 * leaves this class without going through count(), breakdown() or rate():
 *
 *  - count():     a number describing 1 to (min_cell - 1) people becomes null
 *                 ("fewer than min_cell", 10 by default). Zero stays zero: it
 *                 says nothing about anyone.
 *  - breakdown(): every cell goes through count(); then, if exactly one cell is
 *                 hidden, the next-smallest is hidden too. One hidden cell next
 *                 to a published total can be recovered by subtraction.
 *  - rate():      a percentage is only published when at least min_cell people
 *                 are behind it; rates() protects a set of rates by their
 *                 group sizes the same way breakdown() protects counts.
 *
 * Hiding a cell is pointless if another published table gives its total (a
 * year's total minus three published quarters reveals the fourth). So:
 *  - every figure is "as of" the end of the last COMPLETE quarter, the same
 *    cut-off for every table, so a part-quarter is never published;
 *  - annual reports exist only for complete years;
 *  - in a quarterly series the second hidden cell is chosen from the SAME
 *    year, so the annual report cannot be used to separate the two.
 *
 * DEFINITIONS. Survival comes from OutcomeAnalytics (Module 10), the same
 * definition the outcome dashboard and the governance alerts use, so the public
 * figure can never disagree with the clinical one. The fairness summary is the
 * public face of Module 11: the same decisions, ages and alerts, network-wide.
 *
 *  - WAITING LIST: recipients whose registration has been verified and not
 *    rejected, on an active account. Listed on their submission date; off the
 *    list on the date of their first transplant.
 *  - REGISTERED DONOR: a donor account that has completed registration.
 */
class PublicStatistics
{
    /** @var array<int,array{listed:Carbon,transplanted:?Carbon,organ:string}>|null */
    private ?array $waitlist = null;

    public function __construct(private OutcomeAnalytics $outcomes) {}

    // ============================================================== privacy

    public function minCell(): int
    {
        return max(1, (int) config('public_portal.min_cell', 10));
    }

    /** A count safe to publish, or null for a group of 1 to min_cell-1 people. */
    public function count(int $n): ?int
    {
        return $n > 0 && $n < $this->minCell() ? null : $n;
    }

    /**
     * A breakdown safe to publish (primary + complementary suppression).
     *
     * @param  array<string|int,int>  $cells
     * @return array<string|int,?int>
     */
    public function breakdown(array $cells): array
    {
        $out = array_map(fn ($n) => $this->count((int) $n), $cells);

        $hidden = array_filter($out, fn ($v) => $v === null);
        if (count($hidden) === 1) {
            $visible = array_filter($out, fn ($v) => $v !== null && $v > 0);
            if ($visible) {
                asort($visible);
                $out[array_key_first($visible)] = null;
            }
        }
        return $out;
    }

    /**
     * A quarterly series ('2025-Q3' => n) safe to publish: as breakdown(), but
     * the second hidden cell comes from the same year as the first, so the
     * annual report's total cannot separate them.
     */
    public function quarterlyBreakdown(array $cells): array
    {
        $out = array_map(fn ($n) => $this->count((int) $n), $cells);

        $years = [];
        foreach (array_keys($out) as $key) $years[substr((string) $key, 0, 4)][] = $key;
        foreach ($years as $keys) {
            $group = array_intersect_key($out, array_flip($keys));
            if (count(array_filter($group, fn ($v) => $v === null)) !== 1) continue;
            $visible = array_filter($group, fn ($v) => $v !== null && $v > 0);
            if ($visible) { asort($visible); $out[array_key_first($visible)] = null; }
        }
        // And across the whole series, against the overall total.
        return $this->rehide($out);
    }

    /** breakdown() over a series that already has hidden (null) cells. */
    private function rehide(array $out): array
    {
        if (count(array_filter($out, fn ($v) => $v === null)) === 1) {
            $visible = array_filter($out, fn ($v) => $v !== null && $v > 0);
            if ($visible) { asort($visible); $out[array_key_first($visible)] = null; }
        }
        return $out;
    }

    /** A rate (from OutcomeAnalytics::rate) safe to publish. */
    public function rate(array $r): array
    {
        $ok = $r['n'] >= $this->minCell();
        return ['rate' => $ok ? $r['rate'] : null, 'n' => $this->count($r['n'])];
    }

    /**
     * A set of rates that add up to a published whole (survival by organ):
     * group sizes are protected like a breakdown, and a rate whose group size
     * is hidden is hidden with it. Otherwise the hidden group's size and
     * outcome could be recovered from the overall figure.
     *
     * @param  array<string,array> $rates  key => OutcomeAnalytics::rate()
     * @return array<string,array{rate:?float,n:?int}>
     */
    public function rates(array $rates): array
    {
        $ns = $this->breakdown(array_map(fn ($r) => (int) $r['n'], $rates));
        $out = [];
        foreach ($rates as $k => $r) {
            $out[$k] = $ns[$k] === null ? ['rate' => null, 'n' => null] : $this->rate($r);
        }
        return $out;
    }

    // ============================================================ reference

    /**
     * Every figure is as of the end of the last complete quarter. A quarter
     * still in progress is never published, so no table can be subtracted
     * from another to reveal its small numbers.
     */
    public function asOf(): Carbon
    {
        return now()->firstOfQuarter()->subDay()->endOfDay();
    }

    // ================================================================= data

    /** Transplants up to the reference date. */
    private function transplants(): array
    {
        $asOf = $this->asOf();
        return array_values(array_filter($this->outcomes->rows(), fn ($r) => $r['transplanted_at'] <= $asOf));
    }

    /** Everyone who has been on the waiting list, with the dates they joined and left it. */
    private function waitlist(): array
    {
        if ($this->waitlist !== null) return $this->waitlist;

        $firstTransplant = Organ::where('status', 'transplanted')
            ->whereNotNull('recipient_user_id')->whereNotNull('transplanted_at')
            ->selectRaw('recipient_user_id, min(transplanted_at) as first_at')
            ->groupBy('recipient_user_id')
            ->pluck('first_at', 'recipient_user_id');

        $rows = RecipientProfile::query()
            ->join('users', 'users.id', '=', 'recipient_profiles.user_id')
            ->where('users.role', 'recipient')
            ->where('users.status', 'approved')
            ->where('users.banned', false)
            ->where('users.is_deleted', false)
            ->where('recipient_profiles.verification_status', 'approved')
            ->where('recipient_profiles.case_status', '!=', 'rejected')
            ->get(['recipient_profiles.user_id', 'recipient_profiles.organ_needed', 'recipient_profiles.submission_date', 'recipient_profiles.created_at']);

        $asOf = $this->asOf();
        $out = [];
        foreach ($rows as $r) {
            $listed = $r->submission_date ?? $r->created_at;
            if (!$listed || Carbon::parse($listed) > $asOf) continue;
            $t = $firstTransplant[$r->user_id] ?? null;
            $out[] = [
                'listed'       => Carbon::parse($listed),
                'transplanted' => $t ? Carbon::parse($t) : null,
                'organ'        => self::organKey($r->organ_needed),
            ];
        }
        return $this->waitlist = $out;
    }

    private static function organKey(?string $organ): string
    {
        $o = strtolower(trim((string) $organ));
        return $o === '' ? 'other' : $o;
    }

    private static function organLabel(string $key): string
    {
        return ucfirst($key);
    }

    private static function waitingAt(array $w, Carbon $at): bool
    {
        return $w['listed'] <= $at && ($w['transplanted'] === null || $w['transplanted'] > $at);
    }

    /** The last N complete calendar quarters, oldest first, ending at the reference date. */
    private function quarters(int $n): array
    {
        $start = $this->asOf()->firstOfQuarter()->subQuarters($n - 1)->startOfDay();
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $s = $start->copy()->addQuarters($i);
            $out[] = [
                'key'   => $s->year . '-Q' . $s->quarter,
                'label' => 'Q' . $s->quarter . ' ' . $s->year,
                'start' => $s,
                'end'   => $s->copy()->lastOfQuarter()->endOfDay(),
            ];
        }
        return $out;
    }

    /** @param array<string,int> $counts */
    private static function labelled(array $counts): array
    {
        $out = [];
        foreach ($counts as $k => $v) $out[] = ['key' => (string) $k, 'label' => self::organLabel((string) $k), 'value' => $v];
        return $out;
    }

    // ============================================================= overview

    /** Everything the portal page shows. */
    public function overview(): array
    {
        $rows = $this->transplants();
        $wait = $this->waitlist();
        $asOf = $this->asOf();

        // --- headline (the awareness statistics) ---------------------------
        $waitingNow = array_filter($wait, fn ($w) => self::waitingAt($w, $asOf));
        $oneYear = $this->rate(OutcomeAnalytics::rate(array_map(fn ($r) => $this->outcomes->outcomeAt($r, '1y')['patient'], $rows)));
        $lastFullYear = $this->reportYears()[0] ?? null;

        $headline = [
            'waiting'               => $this->count(count($waitingNow)),
            'transplants_total'     => $this->count(count($rows)),
            'transplants_last_full_year' => $lastFullYear === null ? null : [
                'year'  => $lastFullYear,
                'value' => $this->count(count(array_filter($rows, fn ($r) => Carbon::parse($r['transplanted_at'])->year === $lastFullYear))),
            ],
            'registered_donors'     => $this->count($this->registeredDonors()),
            'hospitals'             => $this->participatingHospitals(),
            'one_year_survival'     => $oneYear,
        ];

        // --- 12.1 total transplants ----------------------------------------
        $byOrgan = [];
        foreach ($rows as $r) $byOrgan[$r['organ_type'] ?: 'other'] = ($byOrgan[$r['organ_type'] ?: 'other'] ?? 0) + 1;
        arsort($byOrgan);

        // --- 12.1 waiting trends --------------------------------------------
        $quarters = $this->quarters((int) config('public_portal.trend_quarters', 8));
        $listings = [];
        $done = [];
        $waiting = [];
        foreach ($quarters as $q) {
            $listings[$q['key']] = count(array_filter($wait, fn ($w) => $w['listed'] >= $q['start'] && $w['listed'] <= $q['end']));
            $done[$q['key']] = count(array_filter($rows, fn ($r) => $r['transplanted_at'] >= $q['start'] && $r['transplanted_at'] <= $q['end']));
            $waiting[$q['key']] = count(array_filter($wait, fn ($w) => self::waitingAt($w, $q['end'])));
        }
        $listings = $this->quarterlyBreakdown($listings);
        $done = $this->quarterlyBreakdown($done);

        $waitingByOrgan = [];
        foreach ($waitingNow as $w) $waitingByOrgan[$w['organ']] = ($waitingByOrgan[$w['organ']] ?? 0) + 1;
        arsort($waitingByOrgan);

        // --- 12.1 survival rates --------------------------------------------
        $curve = [];
        foreach ($this->outcomes->summary($rows, '1y')['curve'] as $c) {
            $curve[] = ['key' => $c['milestone'], 'label' => $c['label'], 'patient' => $this->rate($c['patient']), 'graft' => $this->rate($c['graft'])];
        }
        $organRates = [];
        foreach (array_keys($byOrgan) as $organ) {
            $mine = array_filter($rows, fn ($r) => ($r['organ_type'] ?: 'other') === $organ);
            $organRates[$organ] = OutcomeAnalytics::rate(array_map(fn ($r) => $this->outcomes->outcomeAt($r, '1y')['patient'], $mine));
        }
        $survivalByOrgan = [];
        foreach ($this->rates($organRates) as $organ => $r) {
            $survivalByOrgan[] = ['key' => $organ, 'label' => self::organLabel($organ), 'patient' => $r];
        }

        return [
            'generated_at' => now()->toIso8601String(),
            'as_of'        => $asOf->toDateString(),
            'min_cell'     => $this->minCell(),
            'headline'     => $headline,
            'transplants'  => [
                'by_quarter' => array_map(fn ($q) => ['label' => $q['label'], 'value' => $done[$q['key']]], $quarters),
                'by_organ'   => self::labelled($this->breakdown($byOrgan)),
            ],
            'waiting'      => [
                'by_quarter' => array_map(fn ($q) => [
                    'label'        => $q['label'],
                    'waiting'      => $this->count($waiting[$q['key']]),
                    'new_listings' => $listings[$q['key']],
                    'transplants'  => $done[$q['key']],
                ], $quarters),
                'by_organ'   => self::labelled($this->breakdown($waitingByOrgan)),
            ],
            'survival'     => [
                'curve'       => $curve,
                'by_organ_1y' => $survivalByOrgan,
            ],
            'fairness'     => $this->fairness(),
            'report_years' => $this->reportYears(),
        ];
    }

    private function registeredDonors(): int
    {
        return User::where('role', 'donor')->where('status', 'approved')->where('registration_complete', true)
            ->where('banned', false)->where('is_deleted', false)
            ->whereDoesntHave('donorProfile', fn ($q) => $q->whereNotNull('withdrawn_at'))
            ->count();
    }

    /** Hospitals are organisations, not people: their number is not suppressed. */
    private function participatingHospitals(): int
    {
        return User::where('role', 'hospital')->where('status', 'approved')->where('banned', false)->where('is_deleted', false)->count();
    }

    /** Public figures, shared by the login page so the two never disagree. */
    public function loginStats(): array
    {
        return [
            'transplants'  => $this->count(count($this->transplants())),
            'activeDonors' => $this->count($this->registeredDonors()),
            'hospitals'    => $this->participatingHospitals(),
        ];
    }

    // ============================================================= fairness

    /**
     * The public fairness summary: Module 11's measures, network-wide, over the
     * look-back window. No hospital is named; a hospital that wants its own
     * figures has them on its Governance page.
     */
    public function fairness(): array
    {
        $months = (int) config('public_portal.fairness_window_months', 12);
        $since = now()->subMonths($months);

        $decisions = AllocationDecision::with('run:id,results')
            ->where('status', 'confirmed')
            ->where('was_rejected', false)
            ->where('created_at', '>=', $since)
            ->get(['id', 'allocation_run_id', 'selected_recipient_id', 'was_override']);

        $total = $decisions->count();
        $topRanked = $decisions->filter(fn ($d) => !$d->was_override)->count();

        // Age and gender of the chosen recipient against the eligible pool
        // recorded with each decision (the Module 11 age-deviation definition).
        $chosenAges = []; $poolAges = [];
        $chosenWomen = []; $poolWomen = [];
        foreach ($decisions as $d) {
            $pool = $d->run?->results ?? [];
            $ages = []; $women = []; $chosen = null;
            foreach ($pool as $c) {
                $isChosen = (int) ($c['user_id'] ?? 0) === (int) $d->selected_recipient_id;
                if (isset($c['age']) && is_numeric($c['age'])) $ages[] = (float) $c['age'];
                $g = strtolower((string) ($c['gender'] ?? ''));
                if ($g === 'female' || $g === 'male') $women[] = $g === 'female' ? 1 : 0;
                if ($isChosen) $chosen = $c;
            }
            if ($chosen === null) continue;
            if (isset($chosen['age']) && is_numeric($chosen['age']) && $ages) {
                $chosenAges[] = (float) $chosen['age'];
                $poolAges[] = array_sum($ages) / count($ages);
            }
            $cg = strtolower((string) ($chosen['gender'] ?? ''));
            if (($cg === 'female' || $cg === 'male') && $women) {
                $chosenWomen[] = $cg === 'female' ? 1 : 0;
                $poolWomen[] = array_sum($women) / count($women);
            }
        }

        $k = $this->minCell();
        $mean = fn (array $v) => round(array_sum($v) / count($v), 1);
        $age = count($chosenAges) >= $k ? [
            'decisions'     => count($chosenAges),
            'chosen_mean'   => $mean($chosenAges),
            'waitlist_mean' => $mean($poolAges),
            'difference'    => round($mean($chosenAges) - $mean($poolAges), 1),
        ] : null;
        $gender = count($chosenWomen) >= $k ? [
            'decisions'          => count($chosenWomen),
            'chosen_women_pct'   => round(array_sum($chosenWomen) / count($chosenWomen) * 100, 1),
            'waitlist_women_pct' => round(array_sum($poolWomen) / count($poolWomen) * 100, 1),
        ] : null;

        // Module 11 accountability: alerts raised in the window and how they were handled.
        $alerts = GovernanceAlert::where('first_detected_at', '>=', $since)
            ->get(['rule', 'first_detected_at', 'acknowledged_at', 'resolved_at']);
        $byRule = [];
        foreach (array_keys(config('governance_alerts.rules', [])) as $rule) $byRule[$rule] = 0;
        foreach ($alerts as $a) $byRule[$a->rule] = ($byRule[$a->rule] ?? 0) + 1;
        $ackHours = $alerts->filter(fn ($a) => $a->acknowledged_at)
            ->map(fn ($a) => $a->first_detected_at->diffInMinutes($a->acknowledged_at, true) / 60)
            ->sort()->values();
        $acknowledged = $ackHours->count();

        $ruleRows = [];
        foreach ($this->breakdown($byRule) as $rule => $n) {
            $ruleRows[] = ['key' => $rule, 'label' => config("governance_alerts.rules.{$rule}.label", $rule), 'value' => $n];
        }

        return [
            'window_months' => $months,
            'since'         => $since->toDateString(),
            'decisions'     => $this->count($total),
            'top_ranked'    => $this->rate(['n' => $total, 'rate' => $total ? round($topRanked / $total * 100, 1) : null]),
            'age'           => $age,
            'gender'        => $gender,
            'governance'    => [
                'alerts_raised'          => $this->count($alerts->count()),
                'by_rule'                => $ruleRows,
                'acknowledged'           => $this->rate(['n' => $alerts->count(), 'rate' => $alerts->count() ? round($acknowledged / $alerts->count() * 100, 1) : null]),
                'median_hours_to_acknowledge' => $acknowledged >= $k ? round($ackHours[intdiv($acknowledged, 2)], 1) : null,
                'still_open'             => $this->count(GovernanceAlert::whereNull('acknowledged_at')->whereNull('resolved_at')->count()),
            ],
        ];
    }

    // ============================================================== reports

    /** Complete years with any transplant or listing, newest first. A year still in progress has no report. */
    public function reportYears(): array
    {
        $asOf = $this->asOf();
        $lastComplete = $asOf->month === 12 ? $asOf->year : $asOf->year - 1;
        $years = [];
        foreach ($this->transplants() as $r) $years[Carbon::parse($r['transplanted_at'])->year] = true;
        foreach ($this->waitlist() as $w) $years[$w['listed']->year] = true;
        $years = array_filter(array_keys($years), fn ($y) => $y <= $lastComplete);
        rsort($years);
        return array_values($years);
    }

    /**
     * 12.3 — annual transplant statistics for one year, one row per organ plus
     * a total. Counts are suppressed per column (each column is a breakdown).
     */
    public function annual(int $year): array
    {
        $start = Carbon::create($year, 1, 1)->startOfDay();
        $end = $start->copy()->endOfYear();
        $asOf = $end;

        $rows = array_filter($this->transplants(), fn ($r) => $r['transplanted_at'] >= $start && $r['transplanted_at'] <= $end);
        $wait = $this->waitlist();

        $organs = [];
        foreach ($rows as $r) $organs[$r['organ_type'] ?: 'other'] = true;
        foreach ($wait as $w) if ($w['listed'] <= $asOf) $organs[$w['organ']] = true;
        $organs = array_keys($organs);
        sort($organs);

        $tx = []; $listed = []; $waiting = []; $survival = [];
        foreach ($organs as $o) {
            $mine = array_filter($rows, fn ($r) => ($r['organ_type'] ?: 'other') === $o);
            $tx[$o] = count($mine);
            $listed[$o] = count(array_filter($wait, fn ($w) => $w['organ'] === $o && $w['listed'] >= $start && $w['listed'] <= $end));
            $waiting[$o] = count(array_filter($wait, fn ($w) => $w['organ'] === $o && self::waitingAt($w, $asOf)));
            $survival[$o] = OutcomeAnalytics::rate(array_map(fn ($r) => $this->outcomes->outcomeAt($r, '1y')['patient'], $mine));
        }
        $survival = $this->rates($survival);
        $txP = $this->breakdown($tx);
        $listedP = $this->breakdown($listed);
        $waitingP = $this->breakdown($waiting);

        $lines = [];
        foreach ($organs as $o) {
            $lines[] = [
                'organ'          => self::organLabel($o),
                'transplants'    => $txP[$o],
                'new_listings'   => $listedP[$o],
                'waiting_at_end' => $waitingP[$o],
                'survival_1y'    => $survival[$o],
            ];
        }
        $lines[] = [
            'organ'          => 'All organs',
            'transplants'    => $this->count(array_sum($tx)),
            'new_listings'   => $this->count(array_sum($listed)),
            'waiting_at_end' => $this->count(array_sum($waiting)),
            'survival_1y'    => $this->rate(OutcomeAnalytics::rate(array_map(fn ($r) => $this->outcomes->outcomeAt($r, '1y')['patient'], $rows))),
        ];

        return ['year' => $year, 'as_of' => $asOf->toDateString(), 'rows' => $lines];
    }
}
