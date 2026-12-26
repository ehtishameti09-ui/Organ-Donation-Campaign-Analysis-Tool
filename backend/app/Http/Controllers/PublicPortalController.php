<?php

namespace App\Http\Controllers;

use App\Support\Csv;
use App\Services\PublicStatistics;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Module 12 — Public Campaign Analysis & Awareness Portal.
 *
 * No sign-in. Everything returned is a network-wide total that has already been
 * through PublicStatistics' small-number suppression; nothing here reads a
 * patient, donor or hospital record directly.
 *
 * The FAQs and myth-busting are fixed page content in the frontend, not data.
 */
class PublicPortalController extends Controller
{
    public function __construct(private PublicStatistics $stats) {}

    private function cached(string $key, callable $fn)
    {
        return Cache::remember(\App\Support\DataCache::key("public:{$key}:v1"), (int) config('public_portal.cache_seconds', 600), $fn);
    }

    /** GET /api/public/overview */
    public function overview(): JsonResponse
    {
        return response()->json($this->cached('overview', fn () => $this->stats->overview()));
    }

    /** GET /api/stats/public — the three figures on the sign-in page. */
    public function loginStats(): JsonResponse
    {
        return response()->json($this->cached('login', fn () => $this->stats->loginStats()));
    }

    /** A published count, or "<k" where it was hidden. */
    private function cell($v): string
    {
        return $v === null ? '<' . $this->stats->minCell() : (string) $v;
    }

    private function csv(string $filename, array $lines): StreamedResponse
    {
        return response()->streamDownload(function () use ($lines) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // so Excel reads the UTF-8 correctly
            // Formula-safe cells (App\Support\Csv). These reports are network
            // totals with no user-typed text today; this keeps them safe if one is added.
            foreach ($lines as $line) fputcsv($out, array_map([Csv::class, 'neutralise'], $line));
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }

    private function preamble(string $title): array
    {
        $k = $this->stats->minCell();
        return [
            [$title],
            ['Source', 'Organ Donation Campaign Analysis Tool — public portal'],
            ['Generated', now()->toDateTimeString()],
            ['Figures as of', $this->stats->asOf()->toDateString() . ' (the end of the last complete quarter)'],
            ['Privacy', "Combined totals for the whole network only. No hospital or person is named. A count for fewer than {$k} people is shown as \"<{$k}\", a rate needs at least {$k} people behind it, and where only one figure in a group would be hidden a second one is hidden too, so it cannot be worked out by subtraction. Only complete quarters and complete years are published, for the same reason."],
            [],
        ];
    }

    /** GET /api/public/reports/annual-statistics.csv?year=2025 */
    public function annualCsv(Request $request): StreamedResponse
    {
        $years = $this->stats->reportYears();
        $data = $request->validate(['year' => ['sometimes', 'integer', function ($attr, $value, $fail) use ($years) {
            if (!in_array((int) $value, $years, true)) $fail('No statistics are available for that year.');
        }]]);
        $year = (int) ($data['year'] ?? ($years[0] ?? now()->year));

        $report = $this->cached("annual:{$year}", fn () => $this->stats->annual($year));

        $lines = $this->preamble("Annual transplant statistics {$year}");
        $lines[] = ['Definitions', 'Transplants: organs transplanted in the year. New registrations: patients added to the waiting list in the year. Waiting at year end: on the waiting list and not yet transplanted. 1-year patient survival: of transplants in the year whose 1-year outcome is known, the share alive at one year.'];
        $lines[] = [];
        $lines[] = ['Organ', 'Transplants', 'New waiting-list registrations', 'Waiting at year end', '1-year patient survival (%)', 'Known 1-year outcomes'];
        foreach ($report['rows'] as $r) {
            $lines[] = [
                $r['organ'],
                $this->cell($r['transplants']),
                $this->cell($r['new_listings']),
                $this->cell($r['waiting_at_end']),
                $r['survival_1y']['rate'] ?? 'not published',
                $this->cell($r['survival_1y']['n']),
            ];
        }

        return $this->csv("odcat-annual-transplant-statistics-{$year}.csv", $lines);
    }

    /** GET /api/public/reports/fairness-summary.csv */
    public function fairnessCsv(): StreamedResponse
    {
        $f = $this->cached('overview', fn () => $this->stats->overview())['fairness'];

        $lines = $this->preamble("Allocation fairness summary — last {$f['window_months']} months (since {$f['since']})");
        $lines[] = ['Measure', 'Value', 'What it means'];
        $lines[] = ['Confirmed allocation decisions', $this->cell($f['decisions']), 'Organs allocated to a recipient. Refusals are not counted.'];
        $lines[] = ['Went to the top-ranked candidate (%)', $f['top_ranked']['rate'] ?? 'not published', 'The rest were overrides, each recorded with a written clinical reason and reviewed under the governance rules.'];
        if ($f['age']) {
            $lines[] = ['Average age of chosen recipients', $f['age']['chosen_mean'], "Across {$f['age']['decisions']} decisions."];
            $lines[] = ['Average age of the eligible waiting list', $f['age']['waitlist_mean'], 'The candidates each organ was offered to, recorded with the decision.'];
            $lines[] = ['Difference (years)', $f['age']['difference'], 'Negative means younger recipients were chosen than the waiting-list average.'];
        } else {
            $lines[] = ['Age comparison', 'not published', 'Too few decisions to publish.'];
        }
        if ($f['gender']) {
            $lines[] = ['Women among chosen recipients (%)', $f['gender']['chosen_women_pct'], "Across {$f['gender']['decisions']} decisions."];
            $lines[] = ['Women on the eligible waiting lists (%)', $f['gender']['waitlist_women_pct'], 'Average over the same decisions.'];
        } else {
            $lines[] = ['Gender comparison', 'not published', 'Too few decisions to publish.'];
        }
        $g = $f['governance'];
        $lines[] = [];
        $lines[] = ['Governance alerts raised', $this->cell($g['alerts_raised']), 'Automatic checks on override rates, survival, age patterns, sign-in attacks and approval delays.'];
        foreach ($g['by_rule'] as $r) $lines[] = ['  ' . $r['label'], $this->cell($r['value']), ''];
        $lines[] = ['Alerts acknowledged (%)', $g['acknowledged']['rate'] ?? 'not published', 'Acknowledging means a named person recorded what was done about it.'];
        $lines[] = ['Median hours to acknowledge', $g['median_hours_to_acknowledge'] ?? 'not published', ''];
        $lines[] = ['Alerts open right now', $this->cell($g['still_open']), 'Still holding and not yet acknowledged.'];

        return $this->csv('odcat-fairness-summary.csv', $lines);
    }
}
