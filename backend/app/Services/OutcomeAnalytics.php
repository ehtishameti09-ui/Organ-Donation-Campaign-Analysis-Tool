<?php

namespace App\Services;

use App\Models\Organ;
use App\Models\RecipientProfile;
use App\Models\TransplantFollowUp;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Module 10 — the single definition of "did the transplant work?".
 *
 * Module 10 (outcome dashboard), Module 11 (the survival-below-baseline alert)
 * and Module 12 (public survival rates) all report survival. They read it from
 * here so the three can never disagree about what a survival rate means.
 *
 * DEFINITIONS (these are the conventional registry ones):
 *
 *  - A TRANSPLANT is an organ in status "transplanted" (Modules 8/9 set it).
 *  - The TRANSPLANT CENTRE is the hospital that implanted it: the receiving
 *    hospital on a cross-hospital case, otherwise the organ's own hospital.
 *  - PATIENT SURVIVAL at horizon H: alive at H. Known if a follow-up at or after
 *    H says alive, or one at or before H says deceased. Otherwise UNKNOWN, and
 *    left out of the denominator rather than guessed at.
 *  - GRAFT SURVIVAL at H: the organ still functioning AND the patient alive.
 *    Death counts as graft loss ("overall graft survival"), which is the figure
 *    registries headline; it can only be lower than patient survival.
 *  - ISCHEMIA is measured as a fraction of the organ type's own limit, because
 *    six hours is routine for a kidney and fatal for a heart.
 */
class OutcomeAnalytics
{
    /** @var array<int,array>|null memoised network-wide rows */
    private ?array $rows = null;

    // ------------------------------------------------------------------ rows

    /**
     * Every transplant in the network as a flat analysable row.
     *
     * Loaded once per request and filtered in PHP: the transplant count is in
     * the hundreds, and the centre has to be derived from the approval case,
     * which is awkward to express as a WHERE clause.
     */
    public function rows(): array
    {
        if ($this->rows !== null) return $this->rows;

        $organs = Organ::with(['approval:id,recipient_hospital_id'])
            ->where('status', 'transplanted')
            ->whereNotNull('transplanted_at')
            ->orderBy('transplanted_at')
            ->get();

        $followUps = TransplantFollowUp::with('recorder:id,name')
            ->whereIn('organ_id', $organs->pluck('id'))
            ->get()->groupBy('organ_id');

        $urgency = RecipientProfile::whereIn('user_id', $organs->pluck('recipient_user_id')->filter()->unique())
            ->pluck('urgency_score', 'user_id');

        $this->rows = $organs->map(function (Organ $o) use ($followUps, $urgency) {
            $cc = $o->coldChain();
            $limit = max(1, (int) $o->cold_ischemia_limit_minutes);
            $u = $o->recipient_user_id ? ($urgency[$o->recipient_user_id] ?? null) : null;

            return [
                'organ_id'         => $o->id,
                'code'             => self::codeFor($o->id),
                'reference'        => $o->reference,
                'organ_type'       => strtolower((string) $o->organ_type),
                'centre_id'        => self::centreFor($o),
                'procuring_id'     => (int) $o->hospital_id,
                'recipient_user_id'=> $o->recipient_user_id,
                'transplanted_at'  => $o->transplanted_at,
                'ischemia_minutes' => (int) $cc['elapsed_minutes'],
                'ischemia_limit'   => $limit,
                'ischemia_ratio'   => round($cc['elapsed_minutes'] / $limit, 4),
                'urgency'          => $u !== null ? (float) $u : null,
                'follow_ups'       => ($followUps[$o->id] ?? collect())->keyBy('milestone')->all(),
            ];
        })->all();

        return $this->rows;
    }

    /** Rows for one transplant centre, or the whole network when $scope is null. */
    public function rowsFor(?int $scope): array
    {
        $rows = $this->rows();
        if ($scope === null) return $rows;
        return array_values(array_filter($rows, fn ($r) => $r['centre_id'] === $scope));
    }

    public static function centreFor(Organ $o): int
    {
        $receiving = $o->relationLoaded('approval') ? $o->approval?->recipient_hospital_id : $o->approval()->value('recipient_hospital_id');
        return (int) ($receiving ?: $o->hospital_id);
    }

    /**
     * A stable, non-reversible code for a transplant in exported data.
     *
     * Exports leave the system (that is their purpose), so they carry neither the
     * patient nor the organ reference - the reference can be looked up in the
     * registry by anyone with access. An HMAC with the app key is stable across
     * exports, so a researcher can join two exports, but cannot be reversed.
     */
    public static function codeFor(int $organId): string
    {
        return 'TX-' . strtoupper(substr(hash_hmac('sha256', (string) $organId, (string) config('app.key')), 0, 8));
    }

    // -------------------------------------------------------------- outcomes

    /**
     * Patient / graft / complication status of one transplant at a horizon.
     * Each value is true, false, or null (not yet known).
     */
    public function outcomeAt(array $row, string $horizon): array
    {
        $h = TransplantFollowUp::milestoneIndex($horizon);
        $patient = null; $graft = null; $complication = null;

        foreach ($row['follow_ups'] as $key => $f) {
            $i = TransplantFollowUp::milestoneIndex($key);
            if ($i < 0) continue;

            if ($i <= $h) {
                if ($f->patient_status === 'deceased') $patient = false;
                if ($f->patient_status === 'deceased' || $f->graft_status === 'failed') $graft = false;
                $complication = $complication || !empty($f->complications);
            }
            if ($i >= $h) {
                if ($f->patient_status === 'alive' && $patient === null) $patient = true;
                if ($f->patient_status === 'alive' && $f->graft_status === 'functioning' && $graft === null) $graft = true;
            }
        }

        return ['patient' => $patient, 'graft' => $graft, 'complication' => $complication];
    }

    /** A rate over a list of true/false/null outcomes. Nulls are excluded. */
    public static function rate(array $values): array
    {
        $known = array_values(array_filter($values, fn ($v) => $v !== null));
        $n = count($known);
        $yes = count(array_filter($known));
        return [
            'n'          => $n,
            'events'     => $yes,
            'rate'       => $n > 0 ? round($yes / $n * 100, 1) : null,
            'low_sample' => $n < (int) config('outcomes.min_sample_rate', 5),
        ];
    }

    /**
     * Pearson correlation. With a 0/1 outcome this is the point-biserial
     * coefficient, the standard measure for "continuous predictor vs binary
     * outcome".
     */
    public static function correlation(array $xs, array $ys): array
    {
        $n = count($xs);
        $min = (int) config('outcomes.min_sample_correlation', 30);
        $base = ['r' => null, 'n' => $n, 'strength' => 'insufficient data', 'direction' => null, 'low_sample' => $n < $min];
        if ($n < 3) return $base;

        $mx = array_sum($xs) / $n;
        $my = array_sum($ys) / $n;
        $sxy = 0; $sxx = 0; $syy = 0;
        for ($i = 0; $i < $n; $i++) {
            $dx = $xs[$i] - $mx; $dy = $ys[$i] - $my;
            $sxy += $dx * $dy; $sxx += $dx * $dx; $syy += $dy * $dy;
        }
        if ($sxx == 0 || $syy == 0) return ['strength' => 'no variation'] + $base;

        $r = $sxy / sqrt($sxx * $syy);
        $a = abs($r);

        return [
            'r'          => round($r, 3),
            'n'          => $n,
            'strength'   => $a < 0.1 ? 'negligible' : ($a < 0.3 ? 'weak' : ($a < 0.5 ? 'moderate' : 'strong')),
            'direction'  => $r > 0 ? 'positive' : ($r < 0 ? 'negative' : null),
            'low_sample' => $n < $min,
        ];
    }

    private static function band(float $value, array $bands): ?string
    {
        foreach ($bands as $b) {
            if ($value >= $b['min'] && ($b['max'] === null || $value < $b['max'])) return $b['key'];
        }
        return null;
    }

    // ------------------------------------------------------------- summaries

    /** Headline figures for a set of rows at a horizon. */
    public function summary(array $rows, string $horizon): array
    {
        $outcomes = array_map(fn ($r) => $this->outcomeAt($r, $horizon), $rows);

        $curve = [];
        foreach (TransplantFollowUp::milestoneKeys() as $m) {
            $at = array_map(fn ($r) => $this->outcomeAt($r, $m), $rows);
            $curve[] = [
                'milestone' => $m,
                'label'     => config("outcomes.milestones.{$m}.label"),
                'patient'   => self::rate(array_column($at, 'patient')),
                'graft'     => self::rate(array_column($at, 'graft')),
            ];
        }

        $ischemia = array_column($rows, 'ischemia_minutes');
        sort($ischemia);

        return [
            'transplants'       => count($rows),
            'with_follow_up'    => count(array_filter($rows, fn ($r) => !empty($r['follow_ups']))),
            'patient_survival'  => self::rate(array_column($outcomes, 'patient')),
            'graft_survival'    => self::rate(array_column($outcomes, 'graft')),
            'complication_rate' => self::rate(array_column($outcomes, 'complication')),
            'median_ischemia_minutes' => $ischemia ? $ischemia[intdiv(count($ischemia), 2)] : null,
            'curve'             => $curve,
        ];
    }

    /**
     * 10.1 — the full correlation dashboard payload.
     *
     * @param int|null $scope  transplant centre, or null for the whole network
     */
    public function dashboard(?int $scope, string $horizon): array
    {
        $rows = $this->rowsFor($scope);

        // --- urgency vs survival
        $uBands = config('outcomes.urgency_bands');
        $urgency = [];
        foreach ($uBands as $b) $urgency[$b['key']] = ['key' => $b['key'], 'label' => $b['label'], 'p' => [], 'g' => []];
        $ux = []; $uy = [];

        // --- ischemia vs survival
        $iBands = config('outcomes.ischemia_bands');
        $ischemia = [];
        foreach ($iBands as $b) $ischemia[$b['key']] = ['key' => $b['key'], 'label' => $b['label'], 'p' => [], 'g' => [], 'minutes' => []];
        $ix = []; $iy = [];

        $byOrgan = [];

        foreach ($rows as $r) {
            $o = $this->outcomeAt($r, $horizon);

            if ($r['urgency'] !== null && ($k = self::band($r['urgency'], $uBands))) {
                $urgency[$k]['p'][] = $o['patient'];
                $urgency[$k]['g'][] = $o['graft'];
                if ($o['patient'] !== null) { $ux[] = $r['urgency']; $uy[] = $o['patient'] ? 1 : 0; }
            }

            if ($k = self::band($r['ischemia_ratio'], $iBands)) {
                $ischemia[$k]['p'][] = $o['patient'];
                $ischemia[$k]['g'][] = $o['graft'];
                $ischemia[$k]['minutes'][] = $r['ischemia_minutes'];
                if ($o['graft'] !== null) { $ix[] = $r['ischemia_ratio']; $iy[] = $o['graft'] ? 1 : 0; }
            }

            $t = $r['organ_type'];
            $byOrgan[$t] ??= ['organ_type' => $t, 'p' => [], 'g' => [], 'transplants' => 0];
            $byOrgan[$t]['transplants']++;
            $byOrgan[$t]['p'][] = $o['patient'];
            $byOrgan[$t]['g'][] = $o['graft'];
        }

        $finish = fn ($b) => [
            'key'     => $b['key'] ?? null,
            'label'   => $b['label'] ?? null,
            'patient' => self::rate($b['p']),
            'graft'   => self::rate($b['g']),
        ];

        $ischemiaOut = array_map(function ($b) use ($finish) {
            $m = $b['minutes'];
            return $finish($b) + [
                'transplants'           => count($m),
                'mean_ischemia_minutes' => $m ? (int) round(array_sum($m) / count($m)) : null,
            ];
        }, array_values($ischemia));

        $organOut = array_map(fn ($b) => [
            'organ_type'  => $b['organ_type'],
            'transplants' => $b['transplants'],
            'patient'     => self::rate($b['p']),
            'graft'       => self::rate($b['g']),
        ], array_values($byOrgan));
        usort($organOut, fn ($a, $b) => $b['transplants'] <=> $a['transplants']);

        return [
            'horizon'   => $horizon,
            'summary'   => $this->summary($rows, $horizon),
            'urgency'   => [
                'bands'       => array_map($finish, array_values($urgency)),
                // Positive r = higher urgency, more likely to survive.
                'correlation' => self::correlation($ux, $uy),
            ],
            'ischemia'  => [
                'bands'       => $ischemiaOut,
                // Positive r = longer ischemia, more likely the graft survives
                // (so the clinically expected sign is negative).
                'correlation' => self::correlation($ix, $iy),
            ],
            'by_organ'  => $organOut,
            'hospitals' => $this->hospitalComparison($scope, $horizon),
        ];
    }

    /**
     * Per-centre comparison. The network view names every centre; a hospital
     * sees only its own row against the network average, since another
     * hospital's outcome record is that hospital's business.
     */
    public function hospitalComparison(?int $scope, string $horizon): array
    {
        $all = $this->rows();
        $grouped = [];
        foreach ($all as $r) $grouped[$r['centre_id']][] = $r;

        $names = User::whereIn('id', array_keys($grouped))->pluck('name', 'id');

        $line = function (string $label, ?int $id, array $rows) use ($horizon, $scope) {
            $s = $this->summary($rows, $horizon);
            $comparisonRate = function (array $rate) use ($id, $scope) {
                if ($scope === null && $id !== null && $rate['n'] < (int) config('outcomes.min_sample_rate', 5)) {
                    return array_merge($rate, [
                        'n' => null,
                        'events' => null,
                        'rate' => null,
                        'low_sample' => true,
                        'suppressed' => true,
                    ]);
                }

                return $rate + ['suppressed' => false];
            };

            return [
                'hospital_id'        => $id,
                'hospital_name'      => $label,
                'transplants'        => $s['transplants'],
                'with_follow_up'     => $s['with_follow_up'],
                'patient_survival'   => $comparisonRate($s['patient_survival']),
                'graft_survival'     => $comparisonRate($s['graft_survival']),
                'complication_rate'  => $comparisonRate($s['complication_rate']),
                'median_ischemia_minutes' => $s['median_ischemia_minutes'],
            ];
        };

        if ($scope === null) {
            $out = [];
            foreach ($grouped as $id => $rows) $out[] = $line($names[$id] ?? "Hospital #{$id}", (int) $id, $rows);
            usort($out, fn ($a, $b) => strcasecmp($a['hospital_name'], $b['hospital_name']));
            $out[] = $line('Network (all centres)', null, $all) + ['is_network' => true];
            return $out;
        }

        return [
            $line($names[$scope] ?? 'Your hospital', $scope, $grouped[$scope] ?? []),
            $line('Network average (all centres)', null, $all) + ['is_network' => true],
        ];
    }

    /**
     * 10.2 — complication frequency over time.
     *
     * Cohorts are the QUARTER OF TRANSPLANT, not the quarter the follow-up was
     * written down: the question is "are the transplants we did recently going
     * worse than the ones before?", and a follow-up recorded in Q3 can belong to
     * a transplant from the previous year.
     */
    public function riskTrends(?int $scope, int $quarters = 8): array
    {
        $rows = $this->rowsFor($scope);
        $types = config('outcomes.complications');
        $milestones = TransplantFollowUp::milestoneKeys();

        $start = now()->startOfQuarter()->subQuarters($quarters - 1);
        $buckets = [];
        for ($q = $start->copy(); $q <= now(); $q->addQuarter()) {
            $key = $q->year . '-Q' . $q->quarter;
            $buckets[$key] = ['quarter' => $key, 'transplants' => 0, 'followed' => 0, 'with_complication' => 0,
                              'by_type' => array_fill_keys(array_keys($types), 0)];
        }

        $typeTotals = array_fill_keys(array_keys($types), 0);
        $byMilestone = [];
        foreach ($milestones as $m) $byMilestone[$m] = ['milestone' => $m, 'label' => config("outcomes.milestones.{$m}.label"), 'assessed' => 0, 'with_complication' => 0];
        $followedTotal = 0;
        $byOrgan = [];

        foreach ($rows as $r) {
            $fs = $r['follow_ups'];
            $types_here = [];
            foreach ($fs as $m => $f) {
                if (isset($byMilestone[$m])) {
                    $byMilestone[$m]['assessed']++;
                    if (!empty($f->complications)) $byMilestone[$m]['with_complication']++;
                }
                foreach ((array) $f->complications as $c) $types_here[$c] = true;
            }

            if ($fs) {
                $followedTotal++;
                foreach (array_keys($types_here) as $c) if (isset($typeTotals[$c])) $typeTotals[$c]++;
                $t = $r['organ_type'];
                $byOrgan[$t] ??= ['organ_type' => $t, 'followed' => 0, 'with_complication' => 0];
                $byOrgan[$t]['followed']++;
                if ($types_here) $byOrgan[$t]['with_complication']++;
            }

            $at = $r['transplanted_at'];
            $key = $at->year . '-Q' . $at->quarter;
            if (!isset($buckets[$key])) continue;

            // The quarterly series uses the FIRST checkpoint only. Counting every
            // checkpoint would bias the trend: a two-year-old transplant has had
            // three chances to report a complication and last quarter's has had
            // one, so complications would appear to "fall" even if nothing had
            // changed. Every cohort has an equal-length 30-day window.
            $buckets[$key]['transplants']++;
            $first = $fs[$milestones[0]] ?? null;
            if ($first) {
                $buckets[$key]['followed']++;
                if (!empty($first->complications)) $buckets[$key]['with_complication']++;
                foreach ((array) $first->complications as $c) if (isset($buckets[$key]['by_type'][$c])) $buckets[$key]['by_type'][$c]++;
            }
        }

        $pct = fn ($a, $b) => $b > 0 ? round($a / $b * 100, 1) : null;

        $series = array_map(fn ($b) => $b + ['rate' => $pct($b['with_complication'], $b['followed'])], array_values($buckets));

        // Trend: the last two quarters with data against the two before them.
        $withData = array_values(array_filter($series, fn ($b) => $b['followed'] > 0));
        $trend = ['direction' => 'insufficient data', 'recent_rate' => null, 'previous_rate' => null, 'change_pp' => null];
        if (count($withData) >= 4) {
            $recent = array_slice($withData, -2); $prev = array_slice($withData, -4, 2);
            $rr = $pct(array_sum(array_column($recent, 'with_complication')), array_sum(array_column($recent, 'followed')));
            $pr = $pct(array_sum(array_column($prev, 'with_complication')), array_sum(array_column($prev, 'followed')));
            $d = round($rr - $pr, 1);
            $trend = [
                // 5 percentage points either way is treated as noise on samples this size.
                'direction'     => $d > 5 ? 'rising' : ($d < -5 ? 'falling' : 'stable'),
                'recent_rate'   => $rr, 'previous_rate' => $pr, 'change_pp' => $d,
            ];
        }

        $typeOut = [];
        foreach ($types as $k => $label) {
            $typeOut[] = ['key' => $k, 'label' => $label, 'count' => $typeTotals[$k], 'rate' => $pct($typeTotals[$k], $followedTotal)];
        }
        usort($typeOut, fn ($a, $b) => $b['count'] <=> $a['count']);

        return [
            'series_milestone' => ['key' => $milestones[0], 'label' => config("outcomes.milestones.{$milestones[0]}.label")],
            'quarters'     => $series,
            'types'        => $typeOut,
            'by_milestone' => array_map(fn ($m) => $m + ['rate' => $pct($m['with_complication'], $m['assessed'])], array_values($byMilestone)),
            'by_organ'     => array_map(fn ($o) => $o + ['rate' => $pct($o['with_complication'], $o['followed'])], array_values($byOrgan)),
            'followed_transplants' => $followedTotal,
            'trend'        => $trend,
            'labels'       => $types,
        ];
    }

    /**
     * 10.3 — de-identified rows for the academic survival export.
     *
     * No names, no organ reference, no exact dates: the transplant is reduced to
     * its quarter, and the patient to a stable pseudonymous code.
     */
    public function exportRows(?int $scope): array
    {
        $rows = $this->rowsFor($scope);
        $names = User::whereIn('id', array_unique(array_column($rows, 'centre_id')))->pluck('name', 'id');
        $milestones = TransplantFollowUp::milestoneKeys();
        $uBands = collect(config('outcomes.urgency_bands'))->keyBy('key');
        $iBands = collect(config('outcomes.ischemia_bands'))->keyBy('key');

        $header = ['transplant_code', 'organ_type', 'transplant_centre', 'transplant_quarter',
                   'urgency_score', 'urgency_band', 'ischemia_minutes', 'ischemia_limit_minutes', 'ischemia_pct_of_limit', 'ischemia_band'];
        foreach ($milestones as $m) {
            array_push($header, "{$m}_patient", "{$m}_graft", "{$m}_complications");
        }

        $out = [$header];
        foreach ($rows as $r) {
            $uKey = $r['urgency'] !== null ? self::band($r['urgency'], config('outcomes.urgency_bands')) : null;
            $iKey = self::band($r['ischemia_ratio'], config('outcomes.ischemia_bands'));
            $line = [
                $r['code'],
                $r['organ_type'],
                $names[$r['centre_id']] ?? '',
                $r['transplanted_at']->year . '-Q' . $r['transplanted_at']->quarter,
                $r['urgency'] ?? '',
                $uKey ? $uBands[$uKey]['label'] : '',
                $r['ischemia_minutes'],
                $r['ischemia_limit'],
                round($r['ischemia_ratio'] * 100, 1),
                $iKey ? $iBands[$iKey]['label'] : '',
            ];
            foreach ($milestones as $m) {
                $f = $r['follow_ups'][$m] ?? null;
                array_push($line,
                    $f?->patient_status ?? 'not recorded',
                    $f?->graft_status ?? 'not recorded',
                    $f ? implode('; ', (array) $f->complications) : '');
            }
            $out[] = $line;
        }
        return $out;
    }
}
