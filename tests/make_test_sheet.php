<?php
declare(strict_types=1);

// Generates tests/samples/test-sheet.json: a print-format test sheet for the API.
// Usage: php tests/make_test_sheet.php
require dirname(__DIR__) . '/src/bootstrap.php';

use Thermprint\Api\{Config, JobBuilder};

const W = 512;

/** Ordered (Bayer 8x8) dither of the whole image to pure black/white, so gradients survive the API's threshold. */
function dither(\GdImage $im): string
{
    static $m = null;
    if ($m === null) {
        $m = [[0]];
        for ($n = 1; $n < 8; $n *= 2) {
            $next = [];
            foreach ($m as $y => $row) {
                foreach ($row as $x => $v) {
                    $next[$y][$x] = 4 * $v;
                    $next[$y][$x + $n] = 4 * $v + 2;
                    $next[$y + $n][$x] = 4 * $v + 3;
                    $next[$y + $n][$x + $n] = 4 * $v + 1;
                }
            }
            $m = $next;
        }
    }
    $w = imagesx($im);
    $h = imagesy($im);
    $out = imagecreatetruecolor($w, $h);
    $black = imagecolorallocate($out, 0, 0, 0);
    $white = imagecolorallocate($out, 255, 255, 255);
    for ($y = 0; $y < $h; $y++) {
        for ($x = 0; $x < $w; $x++) {
            $g = imagecolorat($im, $x, $y) & 0xFF;
            imagesetpixel($out, $x, $y, $g < (($m[$y % 8][$x % 8] + 0.5) / 64 * 255) ? $black : $white);
        }
    }
    ob_start();
    imagepng($out);
    return base64_encode((string)ob_get_clean());
}

function canvas(int $h): \GdImage
{
    $im = imagecreatetruecolor(W, $h);
    imagefill($im, 0, 0, imagecolorallocate($im, 255, 255, 255));
    return $im;
}

function grey(\GdImage $im, int $v): int
{
    return imagecolorallocate($im, $v, $v, $v);
}

// ---- image 1: gradients -----------------------------------------------------
$g = canvas(250);
for ($x = 0; $x < W; $x++) {                 // left (black) -> right (white)
    imageline($g, $x, 0, $x, 59, grey($g, (int)($x / (W - 1) * 255)));
}
for ($x = 0; $x < W; $x++) {                 // right (black) -> left (white)
    imageline($g, $x, 70, $x, 109, grey($g, 255 - (int)($x / (W - 1) * 255)));
}
for ($y = 120; $y < 250; $y++) {             // top (black) -> bottom (white), two panels
    $v = (int)(($y - 120) / 129 * 255);
    imageline($g, 0, $y, 250, $y, grey($g, $v));
    imageline($g, 261, $y, W - 1, $y, grey($g, 255 - $v));
}
imagerectangle($g, 0, 0, W - 1, 249, grey($g, 0));

// ---- image 2: bars and checkerboards -----------------------------------------
$b = canvas(470);
$y = 6;
foreach ([1, 2, 4, 8] as $t) {               // horizontal bars of thickness t
    for ($yy = 0; $yy < 56; $yy++) {
        if ((int)($yy / $t) % 2 === 0) {
            imageline($b, 6, $y + $yy, 250, $y + $yy, grey($b, 0));
        }
    }
    for ($xx = 0; $xx < 245; $xx++) {        // vertical bars of thickness t, right half
        if ((int)($xx / $t) % 2 === 0) {
            imageline($b, 261 + $xx, $y, 261 + $xx, $y + 55, grey($b, 0));
        }
    }
    $y += 62;
}
$y = 262;
$x0 = 6;
foreach ([1, 2, 4, 8, 16] as $s) {           // checkerboards, cell size s, 90x90 each
    for ($yy = 0; $yy < 90; $yy++) {
        for ($xx = 0; $xx < 90; $xx++) {
            if (((int)($xx / $s) + (int)($yy / $s)) % 2 === 0) {
                imagesetpixel($b, $x0 + $xx, $y + $yy, grey($b, 0));
            }
        }
    }
    imagerectangle($b, $x0 - 1, $y - 1, $x0 + 90, $y + 90, grey($b, 0));
    $x0 += 100;
}
for ($i = 0; $i < 16; $i++) {                // solid black / white / 50% grey strips
    imagefilledrectangle($b, 6 + $i * 32, 370, 6 + $i * 32 + 31, 390, grey($b, (int)($i / 15 * 255)));
}
imagefilledrectangle($b, 6, 400, 505, 460, grey($b, 0));      // big solid black block
imagefilledrectangle($b, 40, 420, 470, 440, grey($b, 255));   // white bar inside it

// ---- image 3: shapes (tall, crosses the 256-row band boundary) -----------------
$s = canvas(330);
$k = grey($s, 0);
imagefilledellipse($s, 70, 70, 100, 100, $k);
imageellipse($s, 190, 70, 100, 100, $k);
imagefilledrectangle($s, 260, 20, 340, 120, $k);
imagerectangle($s, 360, 20, 440, 120, $k);
imagefilledpolygon($s, [60, 230, 10, 140, 110, 140], $k);                   // triangle
imagefilledpolygon($s, [190, 135, 240, 185, 190, 235, 140, 185], $k);       // diamond
$star = [];
for ($i = 0; $i < 10; $i++) {
    $r = $i % 2 === 0 ? 55 : 22;
    $a = -M_PI / 2 + $i * M_PI / 5;
    $star[] = (int)(320 + $r * cos($a));
    $star[] = (int)(185 + $r * sin($a));
}
imagefilledpolygon($s, $star, $k);
for ($r = 50; $r > 0; $r -= 10) {                                           // concentric circles
    imageellipse($s, 440, 185, $r * 2, $r * 2, $k);
}
for ($i = 0; $i < 500; $i += 12) {                                          // diagonal hatch
    imageline($s, $i, 250, $i + 70, 320, $k);
}
imagesetthickness($s, 5);
imageline($s, 0, 325, W - 1, 325, $k);

// ---- text helpers -------------------------------------------------------------
$t = fn(string $text, array $o = []) => ['type' => 'text', 'text' => $text] + $o;
$box = fn(string $l, string $m, string $r, int $n = 40) => $l . str_repeat($m, $n) . $r;
$ruler = '1234567890';

$blocks = [
    $t(' PRINT FORMAT TEST SHEET ', ['align' => 'center', 'bold' => true, 'invert' => true, 'width' => 2]),
    ['type' => 'divider', 'char' => '='],

    $t('1. COLUMN RULER (font A 42, font B 56)', ['bold' => true]),
    $t(str_repeat($ruler, 4) . '12'),
    $t(str_repeat($ruler, 5) . '123456', ['font' => 'b']),
    ['type' => 'divider', 'char' => '-'],

    $t('2. ALIGNMENT', ['bold' => true]),
    $t('Left aligned'),
    $t('Center aligned', ['align' => 'center']),
    $t('Right aligned', ['align' => 'right']),
    $t('Font B left', ['font' => 'b']),
    $t('Font B center', ['font' => 'b', 'align' => 'center']),
    $t('Font B right', ['font' => 'b', 'align' => 'right']),
    ['type' => 'divider', 'char' => '-'],

    $t('3. STYLES', ['bold' => true]),
    $t('Normal'),
    $t('Bold', ['bold' => true]),
    $t('Underline 1 dot', ['underline' => 1]),
    $t('Underline 2 dot', ['underline' => 2]),
    $t('Inverted', ['invert' => true]),
    $t('Bold + underline + inverted', ['bold' => true, 'underline' => true, 'invert' => true]),
    $t('Font B normal', ['font' => 'b']),
    $t('Font B bold underlined', ['font' => 'b', 'bold' => true, 'underline' => true]),
    $t('Two blocks, ', ['newline' => false]),
    $t('one line (bold)', ['bold' => true]),
    ['type' => 'divider', 'char' => '-'],

    $t('4. SIZES (width x height)', ['bold' => true]),
    $t('1x1 normal'),
    $t('2x1 wide', ['width' => 2]),
    $t('1x2 tall', ['height' => 2]),
    $t('2x2 double', ['width' => 2, 'height' => 2]),
    $t('3x3', ['width' => 3, 'height' => 3]),
    $t('4x4', ['width' => 4, 'height' => 4]),
    $t('Big centered', ['width' => 2, 'height' => 3, 'align' => 'center', 'bold' => true]),
    $t('Big right inverted', ['width' => 2, 'height' => 2, 'align' => 'right', 'invert' => true]),
    ['type' => 'divider', 'char' => '-'],

    $t('5. LETTERS, DIGITS, ASCII SYMBOLS', ['bold' => true]),
    $t('ABCDEFGHIJKLMNOPQRSTUVWXYZ'),
    $t('abcdefghijklmnopqrstuvwxyz'),
    $t('0123456789  !"#$%&\'()*+,-./'),
    $t(':;<=>?@[\\]^_`{|}~'),
    $t('The quick brown fox jumps over the lazy dog.', ['font' => 'b']),
    ['type' => 'divider', 'char' => '-'],

    $t('6. ACCENTS / LATIN', ['bold' => true]),
    $t('àáâãäå èéêë ìíîï òóôõö ùúûü ýÿ ñ ç'),
    $t('ÀÁÂÃÄÅ ÈÉÊË ÌÍÎÏ ÒÓÔÕÖ ÙÚÛÜ Ý Ñ Ç'),
    $t('æ Æ ø Ø ß ð Ð þ Þ'),
    $t('Zoë Müller, São Paulo, Québec, Zürich'),
    ['type' => 'divider', 'char' => '-'],

    $t('7. CURRENCY / MATH / MARKS', ['bold' => true]),
    $t('€ £ ¥ ¢ $   5€  £9.99  ¥1000'),
    $t('± × ÷ ¼ ½ ¾ ¹ ² ³ ° µ ¬ ¿ ¡'),
    $t('© ® § ¶ · « » ª º'),
    $t('Smart quotes: “double” ‘single’ – – — …', []),
    ['type' => 'divider', 'char' => '-'],

    $t('8. BOX DRAWING', ['bold' => true]),
    $t($box('┌', '─', '┐')),
    $t('│' . str_pad(' Single line box', 40) . '│'),
    $t($box('├', '─', '┤')),
    $t('│' . str_pad(' Item          Qty        Price', 40) . '│'),
    $t('│' . str_pad(' Widget          2       $10.00', 40) . '│'),
    $t($box('└', '─', '┘')),
    $t($box('╔', '═', '╗')),
    $t('║' . str_pad(' Double line box', 40) . '║'),
    $t($box('╚', '═', '╝')),
    $t('┬ ┴ ┼ ╦ ╩ ╬ ╠ ╣ ╒ ╓ ╕ ╖ ╘ ╙ ╛ ╜'),
    ['type' => 'divider', 'char' => '-'],

    $t('9. BLOCKS / SHADES', ['bold' => true]),
    $t(str_repeat('░', 14) . str_repeat('▒', 14) . str_repeat('▓', 14)),
    $t(str_repeat('█', 21) . str_repeat('▀▄', 10) . '▌'),
    $t('■ ƒ ¦ ¨ ´ ¸ ¯ ¤ ­'),
    ['type' => 'divider', 'char' => '-'],

    $t('10. UNSUPPORTED (expect ?)', ['bold' => true]),
    $t('日本語 ✓ ★ → ← Привет'),
    $t('Card suits/smileys (control-code glyphs): ♥ ♦ ♣ ♠ ☺ ♪ ▲ ► ▼ ◄ ● ○', ['font' => 'b']),
    $t('Control chars stripped: A' . "\x1b@" . "\x1dV" . "\x00B"),
    ['type' => 'divider', 'char' => '*'],
    ['type' => 'divider', 'char' => '_'],
    ['type' => 'divider', 'char' => '.'],

    $t('11. IMAGE: GRADIENTS', ['bold' => true]),
    $t('L-R, R-L, then T-B and B-T panels', ['font' => 'b']),
    ['type' => 'image', 'data' => dither($g), 'align' => 'left'],
    $t('Gradients above (512 wide)', ['font' => 'b', 'align' => 'center']),
    ['type' => 'divider', 'char' => '-'],

    $t('12. IMAGE: BARS + CHECKERBOARDS', ['bold' => true]),
    $t('Bars 1/2/4/8px; checks 1/2/4/8/16px; strips; solid', ['font' => 'b']),
    ['type' => 'image', 'data' => dither($b), 'align' => 'left'],
    ['type' => 'divider', 'char' => '-'],

    $t('13. IMAGE: SHAPES (330 tall, centered)', ['bold' => true]),
    ['type' => 'image', 'data' => dither($s), 'align' => 'center'],
    ['type' => 'divider', 'char' => '-'],

    $t('14. IMAGE ALIGNMENT (small)', ['bold' => true]),
];
// Small image to test left/center/right alignment of images narrower than the paper.
$sm = canvas(60);
imagefilledrectangle($sm, 0, 0, 119, 59, grey($sm, 0));
imagefilledellipse($sm, 60, 30, 40, 40, grey($sm, 255));
$small = imagecreatetruecolor(120, 60);
imagecopy($small, $sm, 0, 0, 0, 0, 120, 60);
ob_start();
imagepng($small);
$smallB64 = base64_encode((string)ob_get_clean());
foreach (['left', 'center', 'right'] as $a) {
    $blocks[] = ['type' => 'image', 'data' => $smallB64, 'align' => $a];
}
$blocks[] = ['type' => 'feed', 'lines' => 1];
$blocks[] = $t(' END OF TEST SHEET ', ['align' => 'center', 'bold' => true, 'invert' => true, 'width' => 2]);

$job = ['blocks' => $blocks, 'cut' => 'partial'];

// Validate with the real builder so a broken sheet can't be written.
$bytes = (new JobBuilder(new Config([])))->build($job);

$file = __DIR__ . '/samples/test-sheet.json';
file_put_contents($file, json_encode($job, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
printf("Wrote %s (%d KB JSON, %d blocks, %d KB of printer data)\n", $file, filesize($file) / 1024, count($blocks), strlen($bytes) / 1024);
