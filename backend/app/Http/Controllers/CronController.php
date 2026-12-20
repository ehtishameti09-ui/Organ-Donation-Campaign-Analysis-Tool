<?php

namespace App\Http\Controllers;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * GET|POST /api/cron/run — runs the scheduled jobs that are due, over HTTP.
 *
 * On a normal server `php artisan schedule:work` (see docker/entrypoint.sh) runs
 * routes/console.php's schedule. A serverless host such as Vercel has no
 * long-running process to do that, so an external cron service calls this every
 * five minutes instead. It reads the same schedule, so routes/console.php stays
 * the one place jobs are defined.
 *
 * Jobs run in this request rather than in background processes, since a
 * serverless function is frozen as soon as it responds. Each job holds a cache
 * lock while it runs, the HTTP equivalent of withoutOverlapping().
 *
 * Protected by CRON_SECRET, sent as the X-Cron-Key header or ?key=. With no
 * secret configured the endpoint does not exist (404).
 */
class CronController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $secret = (string) config('services.cron.secret');
        if ($secret === '') {
            abort(404);
        }

        $given = (string) ($request->header('X-Cron-Key') ?: $request->query('key', ''));
        if (!hash_equals($secret, $given)) {
            abort(403, 'Invalid cron key.');
        }

        // Loading the console kernel is what registers routes/console.php, and
        // with it the schedule. An HTTP request does not do that on its own.
        app(ConsoleKernel::class)->bootstrap();
        $app = app();

        $results = [];
        foreach (app(Schedule::class)->events() as $event) {
            if (!$event->isDue($app) || !$event->filtersPass($app)) {
                continue;
            }

            $command = $this->artisanCommand($event);
            if ($command === null) {
                continue;
            }

            $lock = Cache::lock('cron-http:'.$command, 600);
            if (!$lock->get()) {
                $results[] = ['command' => $command, 'status' => 'skipped', 'reason' => 'still running'];
                continue;
            }

            $started = microtime(true);
            try {
                $exitCode = Artisan::call($command);
                $results[] = [
                    'command' => $command,
                    'status' => $exitCode === 0 ? 'ok' : 'failed',
                    'exit_code' => $exitCode,
                    'ms' => (int) round((microtime(true) - $started) * 1000),
                ];
            } catch (Throwable $e) {
                report($e);
                $results[] = ['command' => $command, 'status' => 'failed', 'error' => class_basename($e)];
            } finally {
                $lock->release();
            }
        }

        return response()->json([
            'ran' => $results,
            'checked_at' => now()->toIso8601String(),
        ]);
    }

    /**
     * Scheduled command events store a shell line such as
     * `'/usr/bin/php' 'artisan' organs:check-cold-chain`; return the part after
     * "artisan". Closures and shell commands are not artisan commands: null.
     */
    private function artisanCommand(Event $event): ?string
    {
        if (!preg_match('/artisan[\'"]?\s+(.+)$/', (string) $event->command, $match)) {
            return null;
        }

        return trim($match[1]);
    }
}
