<?php
declare(strict_types=1);

namespace Thermprint\Api;

final class Net
{
    /** @param string[] $rules IPs or CIDR ranges */
    public static function ipInAny(string $ip, array $rules): bool
    {
        foreach ($rules as $rule) {
            if (self::ipInRange($ip, (string)$rule)) {
                return true;
            }
        }
        return false;
    }

    public static function ipInRange(string $ip, string $rule): bool
    {
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return false;
        }
        // Treat IPv4-mapped IPv6 (::ffff:a.b.c.d) as plain IPv4.
        if (strlen($bin) === 16 && str_starts_with($bin, "\0\0\0\0\0\0\0\0\0\0\xff\xff")) {
            $bin = substr($bin, 12);
        }
        $parts = explode('/', $rule, 2);
        $net = @inet_pton($parts[0]);
        if ($net === false || strlen($net) !== strlen($bin)) {
            return false;
        }
        $bits = isset($parts[1]) ? (int)$parts[1] : strlen($net) * 8;
        if ($bits < 0 || $bits > strlen($net) * 8) {
            return false;
        }
        $bytes = intdiv($bits, 8);
        if ($bytes > 0 && substr($bin, 0, $bytes) !== substr($net, 0, $bytes)) {
            return false;
        }
        $rem = $bits % 8;
        if ($rem === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rem)) & 0xFF;
        return (ord($bin[$bytes]) & $mask) === (ord($net[$bytes]) & $mask);
    }
}
