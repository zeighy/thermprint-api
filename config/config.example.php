<?php
// Copy to config.php (which is git-ignored) and edit. Anything omitted falls back to src/Config.php DEFAULTS.
//
// Create a client token with:  php bin/make-token.php <client-name>
// and paste the printed "token_hash" below. Give the client the token itself; it is never stored here.

return [
    'printer' => [
        'host' => '10.10.10.19',
        'port' => 9100,
    ],

    'clients' => [
        // 'kitchen-display' => [
        //     'token_hash'  => '<sha256 hex from make-token.php>',
        //     'allowed_ips' => ['10.10.10.0/24'],   // optional: restrict this client to these IPs/CIDRs
        // ],
    ],

    // Optional tweaks (defaults shown in src/Config.php):
    // 'allowed_networks' => ['10.10.10.0/24', '127.0.0.1/32'],
    // 'rate_limit' => ['jobs_per_minute' => 30, 'failed_auth_per_minute' => 10],
    // 'paper' => ['max_image_width' => 512],
];
