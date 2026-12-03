<?php
declare(strict_types=1);

// Usage: php bin/make-token.php <client-name>
if (PHP_SAPI !== 'cli') {
    exit(1);
}
$name = $argv[1] ?? 'client';
$token = bin2hex(random_bytes(32));
echo "Client:      $name\n";
echo "Token:       $token   (give this to the client; it cannot be recovered later)\n\n";
echo "Add to config/config.php under 'clients':\n\n";
echo "    " . var_export($name, true) . " => [\n";
echo "        'token_hash' => '" . hash('sha256', $token) . "',\n";
echo "    ],\n";
