<?php
declare(strict_types=1);

namespace Thermprint\Api;

/** JSON-lines log. Never log job content or tokens, only metadata. */
final class Log
{
    private const MAX_BYTES = 5 * 1024 * 1024;

    public function __construct(private readonly ?string $dir)
    {
    }

    /** @param array<string,mixed> $ctx */
    public function write(string $event, array $ctx = []): void
    {
        $line = json_encode(['t' => date('c'), 'event' => $event] + $ctx, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($this->dir !== null) {
            $file = $this->dir . '/api.log';
            if (is_file($file) && filesize($file) > self::MAX_BYTES) {
                @rename($file, $file . '.1');
            }
            if (@file_put_contents($file, $line . "\n", FILE_APPEND | LOCK_EX) !== false) {
                return;
            }
        }
        // App log unavailable: fall back to PHP's error log (web server error log / stderr).
        error_log('print-api: ' . $line);
    }
}
