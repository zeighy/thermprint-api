# thermprint-api

Dependency-free PHP (8.1+, needs `gd` and `mbstring`) service that accepts JSON print jobs over HTTP and sends them to an Epson ESC/POS thermal printer over TCP 9100. No Composer, no framework: clone it, configure it, and serve `public/`.

## Layout
```
public/    web root: print.php (the API), index.php (landing), howto/ (client docs), demo.html (manual test page)
src/       classes (namespace Thermprint\Api), loaded by src/bootstrap.php
config/    config.example.php; copy to config.php (git-ignored)
storage/   runtime data: logs, rate-limit state, printer lock (contents git-ignored)
bin/       make-token.php
tests/     run.php (test suite), fake_printer.php, make_test_sheet.php, samples/
```

## Setup
1. Clone the repo somewhere outside your existing document roots, e.g. `git clone https://github.com/zeighy/thermprint-api /var/www/thermprint-api`.
2. Point the web server's document root (or an alias) at `public/`. Only that directory should be served; the `.htaccess` files deny the rest on Apache. On nginx, don't serve anything outside `public/`.
3. `cp config/config.example.php config/config.php` and set at least the printer `host`.
4. Make `storage/` writable by the web server user, e.g. `sudo chown -R www-data: storage && sudo chmod 770 storage` (user may differ: php-fpm/apache/nginx). If it isn't, the API returns `storage_not_writable`.
5. `php bin/make-token.php <client-name>`: give the client the token and paste the hash into `config/config.php`.
6. Serve over HTTPS if the API is ever reachable beyond a trusted LAN. Tokens are bearer credentials.
7. `public/demo.html` is a manual test page; remove it in production.

## Tests
`php tests/run.php` runs the suite against a fake printer on localhost; it needs no config and writes only to the system temp dir. `php tests/make_test_sheet.php` regenerates `tests/samples/test-sheet.json`, a job that exercises every formatting option for printing on real hardware.

## Help page for client developers
`/howto/` (served from `public/howto/index.php`) documents the format, supported characters, image prep, limits and errors for people integrating with the API. The numbers shown come from the live config, so they stay accurate if you change limits. `/` has a small landing page linking to it and the demo.

## Troubleshooting
Startup problems (unwritable storage, missing config, missing PHP extension, old PHP) return a JSON 500 with a specific `error.code` and are also written to the PHP/web server error log (`error_log`), since the app log may be what's broken. Normal events go to `storage/logs/api.log`.

## Request
`POST /print.php` with `Authorization: Bearer <token>` and `Content-Type: application/json`.

```json
{
  "job_id": "order-42",
  "blocks": [
    {"type": "text", "text": "ORDER #42", "align": "center", "bold": true, "invert": true, "width": 2, "height": 2},
    {"type": "divider", "char": "-"},
    {"type": "text", "text": "2x Widget", "underline": true, "font": "b"},
    {"type": "image", "data": "<base64 PNG/JPEG/GIF>", "align": "center", "threshold": 128},
    {"type": "feed", "lines": 2}
  ],
  "cut": "partial"
}
```

| Block | Fields |
|---|---|
| `text` | `text` (required, UTF-8), `align` left/center/right, `bold`, `underline` (bool or 0-2), `invert`, `font` a/b, `width` 1-4, `height` 1-4, `newline` (default true) |
| `image` | `data` base64 (data: URL tolerated), `align`, `threshold` 1-254. Max 512x4000 dots, 1 MB decoded. Converted to 1-bit by threshold only (no scaling or dithering; send print-ready images). Transparency is flattened onto white. |
| `divider` | `char` one of `- = * _ .`. Fills one line (`paper.columns`, default 42 for a 512-dot print area). |
| `feed` | `lines` 1-20 |

`cut`: `partial` (default), `full`, `none`. `job_id` (optional) makes retries safe: a repeated id from the same client within 10 minutes returns `duplicate: true` and doesn't print again.

Responses: `{"success":true,...}` or `{"success":false,"error":{"code","message"}}` with status 400 bad JSON, 401 auth, 403 network/IP, 405, 413 too large, 415, 422 invalid job (message names the field), 429 rate limited (`Retry-After`), 502 printer unreachable, 503 printer busy.

Text is wrapped by the printer itself: with a 512-dot print area a line holds 42 characters in font A (56 in font B), divided by `width` for enlarged text.

## Security model
- Bearer token per client, stored only as SHA-256 hash, compared in constant time. Optional per-client IP allowlist.
- Peers must be in `allowed_networks` (default loopback and private ranges). `REMOTE_ADDR` is used as-is; `X-Forwarded-For` is ignored.
- Failed-auth throttle per IP, job rate limit per client, body size cap, strict JSON schema (unknown fields rejected), caps on blocks/text/images/paper length.
- Clients cannot send printer commands. Control characters are stripped from text and output is transcoded to CP858, so ESC/POS injection is not possible. The printer address comes only from server config.
- Jobs are serialized with a file lock; logs (`storage/logs/api.log`) hold metadata only, never job content or tokens.
- No CORS headers are sent, so browsers on other origins can't call it.
