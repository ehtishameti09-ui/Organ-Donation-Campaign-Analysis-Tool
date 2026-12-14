<?php

namespace App\Console\Commands;

use App\Models\GovernanceAlert;
use App\Services\GovernanceMonitor;
use Illuminate\Console\Command;

/**
 * Module 11 — unattended governance sweep.
 *
 * The dashboard re-evaluates on demand, but an alert that only appears when
 * somebody opens the page is no use for a failed-login burst at 3 a.m. This runs
 * the same evaluation on the scheduler, so new alerts are raised (and critical
 * ones emailed) whether or not anyone is looking.
 */
class EvaluateGovernance extends Command
{
    protected $signature = 'governance:evaluate';

    protected $description = 'Evaluate governance alert rules and raise or resolve alerts';

    public function handle(GovernanceMonitor $monitor): int
    {
        $before = GovernanceAlert::max('id') ?? 0;
        $snapshot = $monitor->evaluate(immediateEmail: true);

        $breaching = 0;
        foreach ($snapshot['rules'] as $r) {
            $breaching += count(array_filter($r['measurements'], fn ($m) => $m['breached']));
        }
        $new = GovernanceAlert::where('id', '>', $before)->count();

        $this->info("Governance evaluated: {$breaching} breaching, {$new} new alert(s), " . GovernanceAlert::active()->count() . ' live.');
        return self::SUCCESS;
    }
}
