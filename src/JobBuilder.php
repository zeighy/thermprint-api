<?php
declare(strict_types=1);

namespace Thermprint\Api;

/**
 * Validates a decoded JSON job and renders it to ESC/POS bytes.
 *
 * Clients never send raw printer commands: every byte that reaches the printer is generated here
 * from validated fields. Text is stripped of control characters and transcoded to the printer code page.
 */
final class JobBuilder
{
    private const ALIGN = ['left' => 0, 'center' => 1, 'right' => 2];
    private const CUT = ['partial' => 1, 'full' => 0, 'none' => null];

    private int $textChars = 0;
    private int $images = 0;
    private int $imageRows = 0;

    public function __construct(private readonly Config $config)
    {
    }

    /** @param array<string,mixed> $job */
    public function build(array $job): string
    {
        $this->reset();
        $this->onlyKeys($job, ['job_id', 'blocks', 'cut'], 'job');

        $blocks = $job['blocks'] ?? null;
        if (!is_array($blocks) || !array_is_list($blocks) || $blocks === []) {
            throw $this->invalid('blocks: must be a non-empty array');
        }
        if (count($blocks) > $this->limit('max_blocks')) {
            throw $this->invalid('blocks: too many blocks (max ' . $this->limit('max_blocks') . ')');
        }

        $cut = $job['cut'] ?? 'partial';
        if (!is_string($cut) || !array_key_exists($cut, self::CUT)) {
            throw $this->invalid('cut: must be one of partial, full, none');
        }

        // ESC @ (reset), ESC t n (code page)
        $out = "\x1b@" . "\x1bt" . chr((int)$this->config->get('paper', 'code_page'));

        foreach ($blocks as $i => $block) {
            $path = "blocks[$i]";
            if (!is_array($block) || array_is_list($block) || !isset($block['type']) || !is_string($block['type'])) {
                throw $this->invalid("$path: must be an object with a string \"type\"");
            }
            $out .= match ($block['type']) {
                'text' => $this->text($block, $path),
                'image' => $this->image($block, $path),
                'feed' => $this->feed($block, $path),
                'divider' => $this->divider($block, $path),
                default => throw $this->invalid("$path.type: unknown block type"),
            };
        }

        // Back to defaults, then feed and cut.
        $out .= "\x1b@" . "\x1bt" . chr((int)$this->config->get('paper', 'code_page'));
        if (self::CUT[$cut] !== null) {
            $out .= str_repeat("\n", (int)$this->config->get('paper', 'feed_before_cut'));
            $out .= "\x1dV" . chr(self::CUT[$cut] === 1 ? 1 : 0);
        } else {
            $out .= "\n";
        }
        return $out;
    }

    // ---------------------------------------------------------------- blocks

    /** @param array<string,mixed> $b */
    private function text(array $b, string $p): string
    {
        $this->onlyKeys($b, ['type', 'text', 'align', 'bold', 'underline', 'invert', 'font', 'width', 'height', 'newline'], $p);
        if (!isset($b['text']) || !is_string($b['text'])) {
            throw $this->invalid("$p.text: required string");
        }
        $text = $this->cleanText($b['text'], "$p.text");
        $len = mb_strlen($text, 'UTF-8');
        $this->textChars += $len;
        if ($len > $this->limit('max_text_block_chars') || $this->textChars > $this->limit('max_total_text_chars')) {
            throw $this->invalid("$p.text: too long");
        }

        $align = $this->enum($b, 'align', array_keys(self::ALIGN), 'left', $p);
        $bold = $this->bool($b, 'bold', false, $p);
        $invert = $this->bool($b, 'invert', false, $p);
        $newline = $this->bool($b, 'newline', true, $p);
        $font = $this->enum($b, 'font', ['a', 'b'], 'a', $p);
        $width = $this->int($b, 'width', 1, 1, 4, $p);
        $height = $this->int($b, 'height', 1, 1, 4, $p);
        $underline = $b['underline'] ?? 0;
        if ($underline === true) {
            $underline = 1;
        } elseif ($underline === false) {
            $underline = 0;
        }
        if (!is_int($underline) || $underline < 0 || $underline > 2) {
            throw $this->invalid("$p.underline: must be boolean or 0-2");
        }

        return "\x1ba" . chr(self::ALIGN[$align])
            . "\x1bE" . chr($bold ? 1 : 0)
            . "\x1b-" . chr($underline)
            . "\x1dB" . chr($invert ? 1 : 0)
            . "\x1bM" . chr($font === 'b' ? 1 : 0)
            . "\x1d!" . chr((($width - 1) << 4) | ($height - 1))
            . $text . ($newline ? "\n" : '');
    }

    /** @param array<string,mixed> $b */
    private function feed(array $b, string $p): string
    {
        $this->onlyKeys($b, ['type', 'lines'], $p);
        $lines = $this->int($b, 'lines', 1, 1, $this->limit('max_feed_lines'), $p);
        return "\x1b@" . "\x1bt" . chr((int)$this->config->get('paper', 'code_page')) . str_repeat("\n", $lines);
    }

    /** @param array<string,mixed> $b */
    private function divider(array $b, string $p): string
    {
        $this->onlyKeys($b, ['type', 'char'], $p);
        $char = $b['char'] ?? '-';
        if (!is_string($char) || !in_array($char, ['-', '=', '*', '_', '.'], true)) {
            throw $this->invalid("$p.char: must be one of - = * _ .");
        }
        // Exactly one full line in font A, so it never wraps.
        return "\x1ba\x00\x1bE\x00\x1b-\x00\x1dB\x00\x1bM\x00\x1d!\x00"
            . str_repeat($char, (int)$this->config->get('paper', 'columns')) . "\n";
    }

    /** @param array<string,mixed> $b */
    private function image(array $b, string $p): string
    {
        $this->onlyKeys($b, ['type', 'data', 'align', 'threshold'], $p);
        $align = $this->enum($b, 'align', array_keys(self::ALIGN), 'left', $p);
        $threshold = $this->int($b, 'threshold', 128, 1, 254, $p);

        if (!isset($b['data']) || !is_string($b['data'])) {
            throw $this->invalid("$p.data: required base64 string");
        }
        if (++$this->images > $this->limit('max_images')) {
            throw $this->invalid("$p: too many images (max " . $this->limit('max_images') . ')');
        }

        $b64 = $b['data'];
        if (str_starts_with($b64, 'data:')) { // tolerate data: URLs
            $comma = strpos($b64, ',');
            $b64 = $comma === false ? '' : substr($b64, $comma + 1);
        }
        // Cap before decoding so we never allocate for something oversized.
        if (strlen($b64) > (int)ceil($this->limit('max_image_bytes') * 4 / 3) + 4) {
            throw $this->invalid("$p.data: image too large (max " . $this->limit('max_image_bytes') . ' bytes)');
        }
        $raw = base64_decode($b64, true);
        if ($raw === false || $raw === '') {
            throw $this->invalid("$p.data: invalid base64");
        }
        if (strlen($raw) > $this->limit('max_image_bytes')) {
            throw $this->invalid("$p.data: image too large (max " . $this->limit('max_image_bytes') . ' bytes)');
        }

        // Check type and dimensions from the header BEFORE decoding pixels.
        $info = @getimagesizefromstring($raw);
        if ($info === false || !in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_GIF], true)) {
            throw $this->invalid("$p.data: must be a PNG, JPEG or GIF image");
        }
        [$w, $h] = $info;
        $maxW = (int)$this->config->get('paper', 'max_image_width');
        $maxH = (int)$this->config->get('paper', 'max_image_height');
        if ($w < 1 || $h < 1 || $w > $maxW || $h > $maxH) {
            throw $this->invalid("$p.data: image is {$w}x{$h}; maximum is {$maxW}x{$maxH}");
        }
        $this->imageRows += $h;
        if ($this->imageRows > $this->limit('max_total_image_height')) {
            throw $this->invalid("$p: total image height exceeds " . $this->limit('max_total_image_height'));
        }

        $img = @imagecreatefromstring($raw);
        if ($img === false) {
            throw $this->invalid("$p.data: image could not be decoded");
        }
        try {
            $raster = self::rasterize($img, $w, $h, $threshold);
        } finally {
            imagedestroy($img);
        }

        $wb = ($w + 7) >> 3;
        $out = "\x1ba" . chr(self::ALIGN[$align]);
        // GS v 0, sent in bands so a tall image never overruns the printer's receive buffer.
        for ($y = 0; $y < $h; $y += 256) {
            $rows = min(256, $h - $y);
            $out .= "\x1dv0\x00" . pack('v', $wb) . pack('v', $rows) . substr($raster, $y * $wb, $rows * $wb);
        }
        return $out;
    }

    /** Threshold to 1 bit/pixel, MSB first, 1 = black. Transparency is flattened onto white. */
    public static function rasterize(\GdImage $img, int $w, int $h, int $threshold): string
    {
        imagepalettetotruecolor($img);
        $wb = ($w + 7) >> 3;
        $out = '';
        for ($y = 0; $y < $h; $y++) {
            $row = array_fill(0, $wb, 0);
            for ($x = 0; $x < $w; $x++) {
                $c = imagecolorat($img, $x, $y);
                $a = ($c >> 24) & 0x7F; // 0 opaque .. 127 transparent
                $lum = 0.299 * (($c >> 16) & 0xFF) + 0.587 * (($c >> 8) & 0xFF) + 0.114 * ($c & 0xFF);
                $lum = $lum + (255 - $lum) * ($a / 127);
                if ($lum < $threshold) {
                    $row[$x >> 3] |= 0x80 >> ($x & 7);
                }
            }
            $out .= pack('C*', ...$row);
        }
        return $out;
    }

    // --------------------------------------------------------------- helpers

    private function cleanText(string $s, string $path): string
    {
        if (!mb_check_encoding($s, 'UTF-8')) {
            throw $this->invalid("$path: must be valid UTF-8");
        }
        $s = str_replace(["\r\n", "\r", "\t"], ["\n", "\n", '    '], $s);
        // Drop control (Cc) and format (Cf) characters except newline: this removes ESC, GS, DLE, etc.
        $s = (string)preg_replace('/[^\P{Cc}\n]|\p{Cf}/u', '', $s);
        $conv = Cp858::encode($s);
        // Belt and braces: after transcoding, nothing but newline may be in the C0 range or DEL.
        return (string)preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/', '', $conv);
    }

    /** @param array<string,mixed> $o @param string[] $allowed */
    private function onlyKeys(array $o, array $allowed, string $path): void
    {
        foreach (array_keys($o) as $k) {
            if (!in_array($k, $allowed, true)) {
                throw $this->invalid("$path: unknown field \"" . substr((string)$k, 0, 40) . '"');
            }
        }
    }

    /** @param array<string,mixed> $o @param string[] $values */
    private function enum(array $o, string $k, array $values, string $default, string $p): string
    {
        $v = $o[$k] ?? $default;
        if (!is_string($v) || !in_array($v, $values, true)) {
            throw $this->invalid("$p.$k: must be one of " . implode(', ', $values));
        }
        return $v;
    }

    /** @param array<string,mixed> $o */
    private function bool(array $o, string $k, bool $default, string $p): bool
    {
        $v = $o[$k] ?? $default;
        if (!is_bool($v)) {
            throw $this->invalid("$p.$k: must be true or false");
        }
        return $v;
    }

    /** @param array<string,mixed> $o */
    private function int(array $o, string $k, int $default, int $min, int $max, string $p): int
    {
        $v = $o[$k] ?? $default;
        if (!is_int($v) || $v < $min || $v > $max) {
            throw $this->invalid("$p.$k: must be an integer from $min to $max");
        }
        return $v;
    }

    private function limit(string $k): int
    {
        return (int)$this->config->get('limits', $k);
    }

    private function invalid(string $msg): ApiException
    {
        return new ApiException(422, 'invalid_job', $msg);
    }

    private function reset(): void
    {
        $this->textChars = $this->images = $this->imageRows = 0;
    }
}
