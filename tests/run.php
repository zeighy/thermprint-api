<?php
declare(strict_types=1);

// Dependency-free tests. Run: php tests/run.php
require dirname(__DIR__) . '/src/bootstrap.php';

use Thermprint\Api\{ApiException, Config, Handler, JobBuilder, Net};

$fail = 0;
function check(string $name, bool $ok, string $extra = ''): void
{
    global $fail;
    echo ($ok ? "  ok   " : "  FAIL ") . $name . ($ok ? '' : "  $extra") . "\n";
    $fail += $ok ? 0 : 1;
}

function png(int $w, int $h, bool $alpha = false): string
{
    $im = imagecreatetruecolor($w, $h);
    if ($alpha) {
        imagealphablending($im, false);
        imagesavealpha($im, true);
        imagefill($im, 0, 0, imagecolorallocatealpha($im, 0, 0, 0, 127));
    } else {
        imagefill($im, 0, 0, imagecolorallocate($im, 255, 255, 255));
        imagefilledrectangle($im, 0, 0, intdiv($w, 2) - 1, $h - 1, imagecolorallocate($im, 0, 0, 0));
    }
    ob_start();
    imagepng($im);
    return (string)ob_get_clean();
}

$tmp = sys_get_temp_dir() . '/thermprint_api_test_' . getmypid();
mkdir($tmp);
$port = random_int(20000, 60000);
$out = "$tmp/printed.bin";
$printer = proc_open([PHP_BINARY, __DIR__ . '/fake_printer.php', (string)$port, $out], [], $pipes);
usleep(300_000);

$token = bin2hex(random_bytes(32));
$cfg = new Config([
    'storage_path' => "$tmp/storage",
    'printer' => ['host' => '127.0.0.1', 'port' => $port, 'lock_wait' => 2],
    'clients' => ['t' => ['token_hash' => hash('sha256', $token)], 'ipbound' => ['token_hash' => hash('sha256', 'b' . $token), 'allowed_ips' => ['10.1.1.1']]],
    'rate_limit' => ['jobs_per_minute' => 1000, 'failed_auth_per_minute' => 3],
]);

function call(Config $cfg, string $token, mixed $job, array $over = []): array
{
    $body = is_string($job) ? $job : json_encode($job);
    $server = $over + ['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '192.168.1.5', 'CONTENT_TYPE' => 'application/json',
        'CONTENT_LENGTH' => (string)strlen($body), 'HTTP_AUTHORIZATION' => "Bearer $token"];
    return (new Handler($cfg))->handle($server, fn() => $body);
}

echo "JobBuilder\n";
$b = new JobBuilder($cfg);
$bytes = $b->build(['blocks' => [['type' => 'text', 'text' => "Hi \x1b@\x1d\x56\x00 \x10\x04 é€\u{200B}\tx", 'bold' => true]]]);
$body = substr($bytes, 5); // after init
check('text: bold on', str_contains($bytes, "\x1bE\x01"));
$line = substr($bytes, strpos($bytes, "Hi"), strpos($bytes, "\n", strpos($bytes, "Hi")) - strpos($bytes, "Hi"));
check('text: user control bytes stripped', !preg_match('/[\x00-\x1f]/', $line), bin2hex($line));
check('text: cp858 transcode (é=0x82 €=0xD5)', str_contains($bytes, "\x82\xd5"));
check('cut present', str_ends_with($bytes, "\x1dV\x01"));
check('cut none', !str_contains($b->build(['cut' => 'none', 'blocks' => [['type' => 'feed', 'lines' => 1]]]), "\x1dV"));

$r = $b->build(['blocks' => [['type' => 'image', 'data' => base64_encode(png(20, 3)), 'align' => 'center']]]);
check('image: raster header GS v 0, 3 bytes wide, 3 rows', str_contains($r, "\x1dv0\x00\x03\x00\x03\x00"));
check('image: left half black', str_contains($r, "\xff\xc0\x00" . "\xff\xc0\x00"));  // 10 of 20 dots black
$r = $b->build(['blocks' => [['type' => 'image', 'data' => base64_encode(png(8, 1, true))]]]);
check('image: transparent => white', str_contains($r, "\x1dv0\x00\x01\x00\x01\x00\x00"));

$bad = [
    'unknown top field' => ['blocks' => [['type' => 'feed']], 'raw' => 'x'],
    'unknown type' => ['blocks' => [['type' => 'raw', 'data' => 'x']]],
    'unknown block field' => ['blocks' => [['type' => 'text', 'text' => 'a', 'cmd' => 1]]],
    'empty blocks' => ['blocks' => []],
    'bad align' => ['blocks' => [['type' => 'text', 'text' => 'a', 'align' => 'up']]],
    'size too big' => ['blocks' => [['type' => 'text', 'text' => 'a', 'width' => 9]]],
    'string bool' => ['blocks' => [['type' => 'text', 'text' => 'a', 'bold' => 'yes']]],
    'not an image' => ['blocks' => [['type' => 'image', 'data' => base64_encode('hello world')]]],
    'bad base64' => ['blocks' => [['type' => 'image', 'data' => '***']]],
    'too wide' => ['blocks' => [['type' => 'image', 'data' => base64_encode(png(513, 2))]]],
    'too tall' => ['blocks' => [['type' => 'image', 'data' => base64_encode(png(8, 4001))]]],
    'too many blocks' => ['blocks' => array_fill(0, 201, ['type' => 'feed'])],
    'invalid utf8' => ['blocks' => [['type' => 'text', 'text' => "\xff\xfe"]]],
    'bad cut' => ['cut' => 'explode', 'blocks' => [['type' => 'feed']]],
];
foreach ($bad as $name => $job) {
    try {
        $b->build($job);
        check("rejects: $name", false, 'accepted');
    } catch (ApiException $e) {
        check("rejects: $name", $e->status === 422);
    }
}

check('divider is exactly 42 columns', str_contains($b->build(['blocks' => [['type' => 'divider', 'char' => '=']]]), str_repeat('=', 42) . "\n") && !str_contains($b->build(['blocks' => [['type' => 'divider', 'char' => '=']]]), str_repeat('=', 43)));

check('cp858: Zoë Müller', \Thermprint\Api\Cp858::encode('Zoë Müller') === "Zo\x89 M\x81ller");
check('cp858: unmappable is per-char ?', \Thermprint\Api\Cp858::encode('a日b') === 'a?b');
check('cp858: smart quotes and dashes', \Thermprint\Api\Cp858::encode('“a” – b') === '"a" - b');

echo "Net\n";
check('cidr in', Net::ipInRange('192.168.5.9', '192.168.0.0/16'));
check('cidr out', !Net::ipInRange('8.8.8.8', '192.168.0.0/16'));
check('ipv6 loopback', Net::ipInRange('::1', '::1/128'));
check('v4-mapped', Net::ipInRange('::ffff:10.0.0.1', '10.0.0.0/8'));

echo "Handler\n";
$ok = ['blocks' => [['type' => 'text', 'text' => 'hello'], ['type' => 'divider']]];
[$s, $j] = call($cfg, $token, $ok + ['job_id' => 'abc-1']);
check('valid job prints (200)', $s === 200 && $j['success'] === true, json_encode($j));
for ($i = 0; $i < 20 && !is_file("$out.done"); $i++) usleep(100_000);
check('printer received job', is_file($out) && str_contains((string)file_get_contents($out), 'hello'));
[$s, $j] = call($cfg, $token, $ok + ['job_id' => 'abc-1']);
check('duplicate job_id not reprinted', $s === 200 && ($j['duplicate'] ?? false) === true);
check('no token => 401', call($cfg, '', $ok)[0] === 401);
check('wrong token => 401', call($cfg, str_repeat('a', 64), $ok)[0] === 401);
call($cfg, str_repeat('c', 64), $ok);
check('repeated failures => 429', call($cfg, str_repeat('b', 64), $ok)[0] === 429);
$s = call($cfg, $token, $ok, ['REMOTE_ADDR' => '8.8.8.8'])[0];
check('public IP => 403', $s === 403, (string)$s);
check('GET => 405', call($cfg, $token, $ok, ['REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => '192.168.1.6'])[0] === 405);
check('wrong content-type => 415', call($cfg, $token, $ok, ['CONTENT_TYPE' => 'text/plain', 'REMOTE_ADDR' => '192.168.1.7'])[0] === 415);
check('bad json => 400', call($cfg, $token, '{nope', ['REMOTE_ADDR' => '192.168.1.8'])[0] === 400);
check('oversize => 413', call($cfg, $token, str_repeat(' ', 2097153), ['REMOTE_ADDR' => '192.168.1.9'])[0] === 413);
check('invalid job => 422', call($cfg, $token, ['blocks' => 'x'], ['REMOTE_ADDR' => '192.168.1.10'])[0] === 422);
check('client ip binding => 403', call($cfg, 'b' . $token, $ok, ['REMOTE_ADDR' => '192.168.1.11'])[0] === 403);

proc_terminate($printer);
exec('rm -rf ' . escapeshellarg($tmp));
echo $fail === 0 ? "\nAll passed\n" : "\n$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
