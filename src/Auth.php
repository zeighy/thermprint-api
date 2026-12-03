<?php
declare(strict_types=1);

namespace Thermprint\Api;

final class Auth
{
    /** @param array<string,array<string,mixed>> $clients */
    public function __construct(private readonly array $clients)
    {
    }

    /** Returns the client name for a valid bearer token, else null. Constant-time over all clients. */
    public function authenticate(?string $header): ?string
    {
        if ($header === null || !preg_match('/^Bearer ([A-Za-z0-9._~+\/=-]{16,256})$/', trim($header), $m)) {
            // Still do a comparison so timing doesn't reveal header shape.
            $given = hash('sha256', 'x');
            $matched = null;
        } else {
            $given = hash('sha256', $m[1]);
            $matched = null;
        }
        $valid = isset($m[1]);
        foreach ($this->clients as $name => $client) {
            $stored = (string)($client['token_hash'] ?? '');
            if (hash_equals($stored, $given) && $valid && $stored !== '') {
                $matched = (string)$name;
            }
        }
        return $matched;
    }

    /** @return string[] */
    public function allowedIps(string $client): array
    {
        $ips = $this->clients[$client]['allowed_ips'] ?? [];
        return is_array($ips) ? array_map('strval', $ips) : [];
    }
}
