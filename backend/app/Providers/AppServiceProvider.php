<?php

namespace App\Providers;

use App\Support\Filesystem\DatabaseFilesystemAdapter;
use App\Support\MailRecipientFilter;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Event;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Filesystem;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // The "database" disk keeps files in the database, for hosts with no
        // lasting disk (see App\Support\Filesystem\DatabaseFilesystemAdapter).
        Storage::extend('database', function ($app, array $config) {
            $adapter = new DatabaseFilesystemAdapter($config['connection'] ?? null);

            return new FilesystemAdapter(new Filesystem($adapter, $config), $adapter, $config);
        });

        // Drop mail to the demo data's made-up domains (MAIL_SKIP_DOMAINS).
        Event::listen(MessageSending::class, [MailRecipientFilter::class, 'handle']);

        RateLimiter::for('api', function ($request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        RateLimiter::for('login', function ($request) {
            return Limit::perMinute(5)->by($request->ip());
        });

        // Restoring a deleted account checks a password without a session, so
        // it is a password-guessing target: 5 tries a minute per account, and
        // 20 per address across all accounts.
        RateLimiter::for('restore-self-public', function ($request) {
            return [
                Limit::perMinute(5)->by('restore:'.strtolower((string) $request->input('email')).'|'.$request->ip()),
                Limit::perMinute(20)->by('restore-ip:'.$request->ip()),
            ];
        });

        // Finishing a sign-in: the Google code exchange and the two-factor step.
        RateLimiter::for('sign-in-step', function ($request) {
            return Limit::perMinute(30)->by('sign-in-step:'.$request->ip());
        });

        RateLimiter::for('password-reset', function ($request) {
            return Limit::perTenMinutes(3)->by($request->ip());
        });

        RateLimiter::for('email-verification', function ($request) {
            return Limit::perFiveMinutes(3)->by($request->ip());
        });

        // Module 12 — public portal. The figures are cached and cheap, and many
        // people can share one address (a hospital or university network, where
        // every open sign-in page polls the splash figures every 30 s), so the
        // page data gets a generous budget of its own. Report downloads get a
        // tighter one: nobody needs more than a few a minute.
        RateLimiter::for('public-portal', function ($request) {
            return Limit::perMinute(240)->by($request->ip());
        });
        // A waiting patient telling their hospital about a change. Named, so
        // it keeps its own counter: a plain `throttle:N,M` on a route keys on
        // the user id exactly like the global API throttle and shares its
        // count, which blocked the first report after one dashboard load.
        RateLimiter::for('patient-reports', function ($request) {
            return Limit::perHour(10)->by('patient-report:'.($request->user()?->id ?: $request->ip()));
        });
        // Kept apart from patient-reports: someone who has sent many updates must
        // still be able to answer about their match.
        RateLimiter::for('match-response', function ($request) {
            return Limit::perHour(20)->by('match-response:'.($request->user()?->id ?: $request->ip()));
        });
        RateLimiter::for('document-uploads', function ($request) {
            return Limit::perHour(60)->by('document-upload:'.($request->user()?->id ?: $request->ip()));
        });
        RateLimiter::for('public-reports', function ($request) {
            return Limit::perMinute(20)->by($request->ip());
        });
    }
}
