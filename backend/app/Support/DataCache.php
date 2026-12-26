<?php

namespace App\Support;

use App\Services\GovernanceMonitor;
use Illuminate\Support\Facades\Cache;

/**
 * Throw away cached figures without throwing away everything else.
 *
 * Decisions used to end with Cache::flush(). The same store holds the sign-in
 * throttles, two-factor challenges, password reset codes and job locks, so each
 * recorded match also reset every password-guessing limit and cancelled whatever
 * sign-ins and resets were under way. Cached figures now carry a version in
 * their key: bump() starts a new version, and old entries simply expire.
 */
class DataCache
{
    private const VERSION = 'data:version';

    public static function key(string $key): string
    {
        return $key.':d'.Cache::get(self::VERSION, '0');
    }

    public static function bump(): void
    {
        Cache::forever(self::VERSION, bin2hex(random_bytes(6)));
        Cache::forget(GovernanceMonitor::SNAPSHOT_KEY);
        Cache::forget('hospitals:overview:v1');
    }
}
