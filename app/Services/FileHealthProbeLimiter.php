<?php

namespace App\Services;

use App\Contracts\HealthProbeLimiter;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Throwable;

class FileHealthProbeLimiter implements HealthProbeLimiter
{
    public function __construct(private CacheFactory $cache) {}

    public function allows(string $endpoint, string $identity, int $maximumAttempts): bool
    {
        try {
            // This deliberately names Laravel's local persistent file store rather
            // than using the configured default, which may be database-backed.
            $store = $this->cache->store('file');
            $key = 'health-probe:'.hash('sha256', $endpoint.'|'.$identity);
            // File-store locks serialize the read/modify/write sequence. Wait at
            // most one second: that covers the tiny critical section without
            // making a health probe a long blocking request.
            $result = $store->lock($key.':lock', 1)->block(1, function () use ($store, $key, $maximumAttempts): array {
                // Fixed one-minute window: the expiry is set once, when the
                // bucket is created, and increment() keeps it. Re-putting the
                // key with a fresh TTL on every probe slid the window forward,
                // so a probe every 30 s never let it expire and the counter
                // walked up to the limit (issue #74).
                // GIA RD 11 Dec 2026: keep the window start inside the value.
                // Laravel 13.42 FileStore::increment() on a missing key (race or
                // failed non-blocking add) rewrote the expiry as 0 = forever, so
                // the one-minute window never reset and /health/live stuck on 429.
                // Here an old-format integer or missing value simply starts a new window.
                $now = time();
                $bucket = $store->get($key);
                if (! is_array($bucket) || ($now - (int) ($bucket['start'] ?? 0)) >= 60) {
                    $bucket = ['start' => $now, 'count' => 0];
                }
                $bucket['count'] = (int) $bucket['count'] + 1;
                $store->put($key, $bucket, 120);

                return ['allowed' => $bucket['count'] <= max(1, $maximumAttempts)];
            });

            return $result['allowed'];
        } catch (LockTimeoutException) {
            // Contention is not a limiter/backend failure. Reject rather than
            // letting a contested request bypass the protective limit.
            return false;
        } catch (Throwable) {
            // A probe must still report the outage it observes if its limiter's
            // filesystem/cache backend is itself unavailable.
            return true;
        }
    }
}
