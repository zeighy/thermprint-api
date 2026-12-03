<?php
declare(strict_types=1);

namespace Thermprint\Api;

final class Config
{
    public const DEFAULTS = [
        'storage_path' => null, // defaults to <api>/storage
        'printer' => [
            'host' => '10.10.10.19',
            'port' => 9100,
            'connect_timeout' => 3,   // seconds
            'write_timeout' => 60,    // seconds
            'lock_wait' => 10,        // seconds to wait for another job to finish sending
        ],
        'paper' => [
            'max_image_width' => 512,   // dots. 80mm paper is 576 dots wide at most.
            'max_image_height' => 4000, // dots per image
            'columns' => 42,            // characters per line in font A (512-dot print area / 12). Font B is 9 dots wide.
            'code_page' => 19,          // ESC t n: 19 = PC858 (Latin-1 + euro); the encoder in src/Cp858.php must match.
            'feed_before_cut' => 6,     // lines
        ],
        'limits' => [
            'max_body_bytes' => 2097152,
            'max_blocks' => 200,
            'max_text_block_chars' => 4000,
            'max_total_text_chars' => 20000,
            'max_images' => 10,
            'max_image_bytes' => 1048576,       // decoded bytes per image
            'max_total_image_height' => 8000,   // dots across all images in a job
            'max_feed_lines' => 20,
        ],
        // Only peers in these networks may talk to the API at all. Default: loopback + private ranges.
        'allowed_networks' => [
            '127.0.0.0/8', '::1/128',
            '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', 'fc00::/7',
        ],
        'rate_limit' => [
            'jobs_per_minute' => 30,           // per client
            'failed_auth_per_minute' => 10,    // per source IP
        ],
        'duplicate_window' => 600, // seconds a client-supplied job_id is remembered
        // name => ['token_hash' => sha256 hex of the token, 'allowed_ips' => [optional CIDR/IP list]]
        'clients' => [],
    ];

    /** @var array<string,mixed> */
    private array $data;

    /** @param array<string,mixed> $overrides */
    public function __construct(array $overrides)
    {
        $this->data = array_replace_recursive(self::DEFAULTS, $overrides);
        // array_replace_recursive would merge list arrays by index, so replace these wholesale.
        foreach (['allowed_networks', 'clients'] as $k) {
            if (array_key_exists($k, $overrides)) {
                $this->data[$k] = $overrides[$k];
            }
        }
        if ($this->data['storage_path'] === null) {
            $this->data['storage_path'] = dirname(__DIR__) . '/storage';
        }
    }

    public static function load(?string $path = null): self
    {
        $path ??= dirname(__DIR__) . '/config/config.php';
        if (!is_file($path)) {
            throw new ApiException(500, 'server_misconfigured', 'Server is not configured.');
        }
        $overrides = require $path;
        if (!is_array($overrides)) {
            throw new ApiException(500, 'server_misconfigured', 'Server is not configured.');
        }
        return new self($overrides);
    }

    public function get(string $section, ?string $key = null): mixed
    {
        return $key === null ? $this->data[$section] : $this->data[$section][$key];
    }

    public function storage(string $sub = ''): string
    {
        $dir = rtrim((string)$this->data['storage_path'], '/') . ($sub !== '' ? '/' . $sub : '');
        if ((!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) || !is_writable($dir)) {
            error_log("print-api: storage directory '$dir' is missing or not writable by user '" . (function_exists('posix_geteuid') ? (posix_getpwuid(posix_geteuid())['name'] ?? '?') : get_current_user()) . "'");
            throw new ApiException(500, 'storage_not_writable', 'Server storage directory is not writable by the web server user.');
        }
        return $dir;
    }
}
