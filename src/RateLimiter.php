<?php
declare(strict_types=1);

namespace Thermprint\Api;

/** Small file-backed sliding-window limiter (no external services needed). */
final class RateLimiter
{
    public function __construct(private readonly string $dir)
    {
    }

    /** Seconds until a slot frees up, or 0 if under the limit. Does not record a hit. */
    public function retryAfter(string $key, int $limit, int $window = 60): int
    {
        return $this->run($key, $limit, $window, false);
    }

    /** Record a hit; returns 0 if allowed, else seconds to wait (hit not recorded). */
    public function hit(string $key, int $limit, int $window = 60): int
    {
        return $this->run($key, $limit, $window, true);
    }

    /** Record a hit unconditionally (used for failures). */
    public function record(string $key, int $window = 60): void
    {
        $this->run($key, PHP_INT_MAX, $window, true);
    }

    private function run(string $key, int $limit, int $window, bool $record): int
    {
        $fh = fopen($this->dir . '/rl_' . hash('sha256', $key) . '.json', 'c+');
        if ($fh === false) {
            return 0; // fail open on limiter storage trouble; auth still applies
        }
        flock($fh, LOCK_EX);
        $now = time();
        $stamps = json_decode((string)stream_get_contents($fh), true);
        $stamps = array_values(array_filter(is_array($stamps) ? $stamps : [], fn($t) => is_int($t) && $t > $now - $window));
        $wait = 0;
        if (count($stamps) >= $limit) {
            $wait = max(1, $stamps[count($stamps) - $limit] + $window - $now);
        } elseif ($record) {
            $stamps[] = $now;
        }
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, json_encode($stamps));
        flock($fh, LOCK_UN);
        fclose($fh);
        return $wait;
    }

    /** Remove stale limiter/duplicate files. Cheap; call occasionally. */
    public static function sweep(string $dir, int $maxAge): void
    {
        foreach (glob($dir . '/*') ?: [] as $f) {
            if (is_file($f) && filemtime($f) < time() - $maxAge) {
                @unlink($f);
            }
        }
    }
}
