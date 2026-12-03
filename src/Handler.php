<?php
declare(strict_types=1);

namespace Thermprint\Api;

final class Handler
{
    public function __construct(private readonly Config $config)
    {
    }

    /**
     * @param array<string,mixed> $server  $_SERVER
     * @param callable():string   $readBody reads the request body, given a max byte count via closure scope
     * @return array{0:int,1:array<string,mixed>,2:array<string,string>} status, body, headers
     */
    public function handle(array $server, callable $readBody): array
    {
        $ip = (string)($server['REMOTE_ADDR'] ?? '');
        try {
            $log = new Log($this->config->storage('logs'));
        } catch (ApiException) {
            $log = new Log(null); // falls back to PHP's error log
        }
        $client = null;
        $jobId = null;

        try {
            $limiter = new RateLimiter($this->config->storage('ratelimit'));
            if (($server['REQUEST_METHOD'] ?? '') !== 'POST') {
                throw new ApiException(405, 'method_not_allowed', 'Use POST.', ['Allow' => 'POST']);
            }
            if (!Net::ipInAny($ip, $this->config->get('allowed_networks'))) {
                throw new ApiException(403, 'forbidden', 'Forbidden.');
            }

            $rl = $this->config->get('rate_limit');
            $wait = $limiter->retryAfter('authfail:' . $ip, (int)$rl['failed_auth_per_minute']);
            if ($wait > 0) {
                throw new ApiException(429, 'too_many_failures', 'Too many failed attempts.', ['Retry-After' => (string)$wait]);
            }

            $auth = new Auth($this->config->get('clients'));
            $client = $auth->authenticate($server['HTTP_AUTHORIZATION'] ?? $server['REDIRECT_HTTP_AUTHORIZATION'] ?? null);
            if ($client === null) {
                $limiter->record('authfail:' . $ip);
                $log->write('auth_failed', ['ip' => $ip]);
                throw new ApiException(401, 'unauthorized', 'Invalid or missing bearer token.', ['WWW-Authenticate' => 'Bearer']);
            }
            $allowed = $auth->allowedIps($client);
            if ($allowed !== [] && !Net::ipInAny($ip, $allowed)) {
                $log->write('client_ip_denied', ['ip' => $ip, 'client' => $client]);
                throw new ApiException(403, 'forbidden', 'Forbidden.');
            }

            $wait = $limiter->hit('jobs:' . $client, (int)$rl['jobs_per_minute']);
            if ($wait > 0) {
                $log->write('rate_limited', ['ip' => $ip, 'client' => $client]);
                throw new ApiException(429, 'rate_limited', 'Rate limit exceeded.', ['Retry-After' => (string)$wait]);
            }

            $type = strtolower(trim(explode(';', (string)($server['CONTENT_TYPE'] ?? ''))[0]));
            if ($type !== 'application/json') {
                throw new ApiException(415, 'unsupported_media_type', 'Content-Type must be application/json.');
            }
            $max = (int)$this->config->get('limits', 'max_body_bytes');
            if ((int)($server['CONTENT_LENGTH'] ?? 0) > $max) {
                throw new ApiException(413, 'payload_too_large', "Body exceeds $max bytes.");
            }
            $body = $readBody();
            if (strlen($body) > $max) {
                throw new ApiException(413, 'payload_too_large', "Body exceeds $max bytes.");
            }
            try {
                $job = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw new ApiException(400, 'invalid_json', 'Body is not valid JSON.');
            }
            if (!is_array($job) || array_is_list($job)) {
                throw new ApiException(400, 'invalid_json', 'Body must be a JSON object.');
            }

            if (isset($job['job_id'])) {
                if (!is_string($job['job_id']) || !preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $job['job_id'])) {
                    throw new ApiException(422, 'invalid_job', 'job_id: 1-64 chars of A-Z a-z 0-9 _ . -');
                }
                $jobId = $job['job_id'];
            }

            $bytes = (new JobBuilder($this->config))->build($job);

            // Duplicate suppression, so a client retry after a timeout doesn't print twice.
            $marker = null;
            if ($jobId !== null) {
                $dir = $this->config->storage('jobs');
                $marker = $dir . '/' . hash('sha256', $client . ':' . $jobId);
                $window = (int)$this->config->get('duplicate_window');
                if (is_file($marker) && filemtime($marker) < time() - $window) {
                    @unlink($marker);
                }
                $fh = @fopen($marker, 'x');
                if ($fh === false) {
                    $log->write('duplicate', ['ip' => $ip, 'client' => $client, 'job_id' => $jobId]);
                    return [200, ['success' => true, 'duplicate' => true, 'job_id' => $jobId, 'message' => 'Job already received; not printed again.'], []];
                }
                fclose($fh);
            }

            try {
                (new PrinterClient($this->config))->send($bytes);
            } catch (\Throwable $e) {
                if ($marker !== null) {
                    @unlink($marker); // allow the client to retry
                }
                throw $e;
            }

            if (random_int(1, 100) === 1) {
                RateLimiter::sweep($this->config->storage('ratelimit'), 300);
                RateLimiter::sweep($this->config->storage('jobs'), (int)$this->config->get('duplicate_window') + 60);
            }
            $log->write('printed', ['ip' => $ip, 'client' => $client, 'job_id' => $jobId, 'blocks' => count($job['blocks']), 'bytes' => strlen($bytes)]);
            return [200, ['success' => true, 'job_id' => $jobId, 'message' => 'Job sent to printer.'], []];
        } catch (ApiException $e) {
            if ($e->status >= 400 && $e->status !== 401 && $e->status !== 405) {
                $log->write('rejected', ['ip' => $ip, 'client' => $client, 'job_id' => $jobId, 'status' => $e->status, 'code' => $e->errorCode, 'detail' => $e->getMessage()]);
            }
            return [$e->status, ['success' => false, 'error' => ['code' => $e->errorCode, 'message' => $e->getMessage()]], $e->headers];
        } catch (\Throwable $e) {
            $log->write('error', ['ip' => $ip, 'client' => $client, 'exception' => get_class($e), 'detail' => $e->getMessage()]);
            return [500, ['success' => false, 'error' => ['code' => 'server_error', 'message' => 'Internal server error.']], []];
        }
    }
}
