<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * GET /api/cron/run: routes/console.php's schedule, run over HTTP for hosts with
 * no scheduler process (the live site on Vercel, driven by an external cron).
 */
class CronEndpointTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'test-cron-key-0123456789';

    private const FIVE_MINUTE_JOBS = ['organs:check-cold-chain', 'offers:check-stalled', 'matches:check-replies', 'governance:evaluate'];

    public function test_the_endpoint_does_not_exist_without_a_configured_secret(): void
    {
        config(['services.cron.secret' => null]);

        $this->getJson('/api/cron/run?key=anything')->assertNotFound();
    }

    public function test_a_wrong_or_missing_key_is_refused(): void
    {
        config(['services.cron.secret' => self::KEY]);

        $this->getJson('/api/cron/run')->assertForbidden();
        $this->getJson('/api/cron/run?key=wrong')->assertForbidden();
    }

    public function test_it_runs_the_five_minute_jobs_when_they_are_due(): void
    {
        config(['services.cron.secret' => self::KEY]);
        $this->travelTo(now()->setTime(10, 5));

        $response = $this->getJson('/api/cron/run?key='.self::KEY)->assertOk();

        $ran = collect($response->json('ran'));
        $this->assertEqualsCanonicalizing(self::FIVE_MINUTE_JOBS, $ran->pluck('command')->all());
        $this->assertSame(['ok'], $ran->pluck('status')->unique()->values()->all());
    }

    public function test_the_key_can_be_sent_as_a_header(): void
    {
        config(['services.cron.secret' => self::KEY]);
        $this->travelTo(now()->setTime(10, 5));

        $this->getJson('/api/cron/run', ['X-Cron-Key' => self::KEY])
            ->assertOk()
            ->assertJsonCount(count(self::FIVE_MINUTE_JOBS), 'ran');
    }

    public function test_nothing_runs_between_the_five_minute_marks(): void
    {
        config(['services.cron.secret' => self::KEY]);
        $this->travelTo(now()->setTime(10, 7));

        $this->getJson('/api/cron/run?key='.self::KEY)->assertOk()->assertJsonCount(0, 'ran');
    }

    public function test_the_daily_purge_runs_at_five_past_midnight(): void
    {
        config(['services.cron.secret' => self::KEY]);
        $this->travelTo(now()->setTime(0, 5));

        $commands = collect($this->getJson('/api/cron/run?key='.self::KEY)->assertOk()->json('ran'))->pluck('command');

        $this->assertContains('activity:purge-daily', $commands);
        foreach (self::FIVE_MINUTE_JOBS as $job) {
            $this->assertContains($job, $commands);
        }
    }

    public function test_a_job_that_is_still_running_is_skipped(): void
    {
        config(['services.cron.secret' => self::KEY]);
        $this->travelTo(now()->setTime(10, 5));
        $lock = Cache::lock('cron-http:organs:check-cold-chain', 600);
        $lock->get();

        $ran = collect($this->getJson('/api/cron/run?key='.self::KEY)->assertOk()->json('ran'))->keyBy('command');

        $this->assertSame('skipped', $ran['organs:check-cold-chain']['status']);
        $this->assertSame('ok', $ran['offers:check-stalled']['status']);
        $lock->release();
    }
}
