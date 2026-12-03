<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

use Thermprint\Api\ApiException;
use Thermprint\Api\Config;
use Thermprint\Api\Handler;

ini_set('display_errors', '0');
set_time_limit(120);
ini_set('memory_limit', '128M');

header('Content-Type: application/json');

function fail(int $status, string $code, string $message): never
{
    error_log("print-api: $code: $message");
    http_response_code($status);
    echo json_encode(['success' => false, 'error' => ['code' => $code, 'message' => $message]]);
    exit;
}

// Preflight: report a missing requirement by name instead of a blank 500.
if (PHP_VERSION_ID < 80100) {
    fail(500, 'unsupported_php', 'PHP 8.1 or newer is required (running ' . PHP_VERSION . ').');
}
foreach (['gd', 'mbstring', 'json'] as $ext) {
    if (!extension_loaded($ext)) {
        fail(500, 'missing_php_extension', "PHP extension '$ext' is not enabled.");
    }
}
// Fatal errors (which bypass try/catch) still get logged.
register_shutdown_function(static function (): void {
    $e = error_get_last();
    if ($e !== null && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        error_log("print-api: fatal: {$e['message']} in {$e['file']}:{$e['line']}");
    }
});
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

try {
    $config = Config::load();
} catch (ApiException $e) {
    http_response_code($e->status);
    echo json_encode(['success' => false, 'error' => ['code' => $e->errorCode, 'message' => $e->getMessage()]]);
    exit;
}

$max = (int)$config->get('limits', 'max_body_bytes');
$reader = static fn(): string => (string)stream_get_contents(fopen('php://input', 'rb'), $max + 1);

try {
    [$status, $body, $headers] = (new Handler($config))->handle($_SERVER, $reader);
} catch (Throwable $e) {
    fail(500, 'server_error', 'Internal server error. See the PHP/web server error log.');
}

http_response_code($status);
foreach ($headers as $k => $v) {
    header("$k: $v");
}
echo json_encode($body, JSON_UNESCAPED_SLASHES);
