<?php

namespace App\Console\Commands;

use App\Services\PatientReplyMonitor;
use Illuminate\Console\Command;

class CheckPatientReplies extends Command
{
    protected $signature = 'matches:check-replies {--dry-run : Report without notifying}';

    protected $description = 'Alert hospitals whose matched patient has not replied and has not been phoned';

    public function handle(PatientReplyMonitor $monitor): int
    {
        $dry = (bool) $this->option('dry-run');
        $ids = $monitor->sweep(null, true, $dry);

        foreach ($ids as $id) $this->line("  case #{$id}");
        $this->info(count($ids).($dry ? ' case(s) would be alerted.' : ' case(s) alerted.'));

        return self::SUCCESS;
    }
}
