<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/src/bootstrap.php';

use Thermprint\Api\Config;

// Show the live limits from this server's config (never anything sensitive like the printer address or tokens).
try {
    $cfg = Config::load();
} catch (Throwable) {
    $cfg = new Config([]);
}
$L = $cfg->get('limits');
$P = $cfg->get('paper');
$R = $cfg->get('rate_limit');
$cols = (int)$P['columns'];
$colsB = intdiv($cols * 4, 3); // font B is 9 dots wide vs 12
$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$host = preg_replace('/[^A-Za-z0-9.\-:\[\]]/', '', (string)($_SERVER['HTTP_HOST'] ?? 'your-server'));
$base = rtrim(dirname(dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/howto/index.php'))), '/');
$endpoint = "$scheme://$host$base/print.php";
$e = static fn(mixed $v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$kb = static fn(int $b): string => $b >= 1048576 ? round($b / 1048576, 1) . ' MB' : round($b / 1024) . ' KB';

header('Content-Type: text/html; charset=UTF-8');
header('X-Content-Type-Options: nosniff');
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>How to submit a print job</title>
<style>
  body{font-family:system-ui,sans-serif;background:#f4f4f4;margin:0;padding:20px;color:#222;line-height:1.5}
  .c{background:#fff;padding:1.5rem 2.2rem;border-radius:8px;box-shadow:0 2px 6px rgba(0,0,0,.1);max-width:900px;margin:0 auto}
  h1{margin-top:0} h2{margin-top:2.2rem;border-bottom:1px solid #ddd;padding-bottom:.3rem} h3{margin-top:1.5rem}
  code{background:#f0f0f0;padding:.1em .35em;border-radius:3px;font-size:.92em}
  pre{background:#1e1e1e;color:#e6e6e6;padding:1rem;border-radius:6px;overflow-x:auto;font-size:.85rem;line-height:1.4}
  pre code{background:none;padding:0;color:inherit}
  table{border-collapse:collapse;width:100%;margin:.8rem 0;font-size:.93rem}
  th,td{border:1px solid #ddd;padding:.4rem .6rem;text-align:left;vertical-align:top} th{background:#f7f7f7}
  .ok{color:#155724}.no{color:#721c24}
  nav a{margin-right:1rem} .note{background:#fff8e1;border-left:4px solid #f0ad4e;padding:.6rem 1rem;margin:1rem 0}
  .mono{font-family:ui-monospace,monospace}
</style>
</head>
<body>
<div class="c">
<h1>How to submit a print job</h1>
<nav><a href="#quick">Quick start</a><a href="#job">Job format</a><a href="#blocks">Blocks</a><a href="#chars">Characters</a><a href="#images">Images</a><a href="#limits">Limits</a><a href="#errors">Errors</a><a href="#examples">Examples</a><a href="../demo.html">Demo page</a></nav>

<h2 id="quick">Quick start</h2>
<p>Send an HTTP <code>POST</code> with a JSON body to:</p>
<pre><code><?= $e($endpoint) ?></code></pre>
<ul>
  <li>Header <code>Authorization: Bearer &lt;your token&gt;</code>. Ask the administrator for a token. Each application gets its own.</li>
  <li>Header <code>Content-Type: application/json</code>.</li>
  <li>The job is a list of <strong>blocks</strong> printed top to bottom, then the paper is cut.</li>
  <li>This API is only reachable from approved internal networks.</li>
</ul>
<pre><code>curl -X POST <?= $e($endpoint) ?> \
  -H "Authorization: Bearer YOUR_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"blocks":[
        {"type":"text","text":"Hello!","align":"center","bold":true,"width":2,"height":2},
        {"type":"text","text":"Printed via the API."}
      ]}'</code></pre>
<p>Success returns HTTP 200 with <code>{"success":true,"message":"Job sent to printer."}</code>.</p>

<h2 id="job">Job format</h2>
<table>
<tr><th>Field</th><th>Type</th><th>Description</th></tr>
<tr><td><code>blocks</code></td><td>array, required</td><td>1 to <?= $e($L['max_blocks']) ?> blocks, printed in order.</td></tr>
<tr><td><code>cut</code></td><td>string</td><td><code>"partial"</code> (default), <code>"full"</code> or <code>"none"</code>. The printer feeds a few lines before cutting.</td></tr>
<tr><td><code>job_id</code></td><td>string</td><td>Optional, 1-64 characters of <code>A-Z a-z 0-9 _ . -</code>. If you retry a request with the same <code>job_id</code> within <?= $e(intdiv((int)$cfg->get('duplicate_window'), 60)) ?> minutes it is <strong>not printed again</strong> (the response has <code>"duplicate": true</code>). Use a unique id per real job, and reuse it only when retrying after a timeout or error.</td></tr>
</table>
<p>Unknown fields are rejected with a 422 error naming the field. Nothing is silently ignored. Clients cannot send raw printer commands.</p>

<h2 id="blocks">Blocks</h2>

<h3><code>text</code></h3>
<table>
<tr><th>Field</th><th>Values</th><th>Default</th></tr>
<tr><td><code>text</code> (required)</td><td>UTF-8 string, up to <?= $e($L['max_text_block_chars']) ?> characters (<?= $e($L['max_total_text_chars']) ?> per job). <code>\n</code> starts a new line.</td><td></td></tr>
<tr><td><code>align</code></td><td><code>left</code> <code>center</code> <code>right</code></td><td>left</td></tr>
<tr><td><code>bold</code></td><td>true / false</td><td>false</td></tr>
<tr><td><code>underline</code></td><td>true / false, or <code>0</code> none, <code>1</code> thin, <code>2</code> thick</td><td>0</td></tr>
<tr><td><code>invert</code></td><td>white text on a black background</td><td>false</td></tr>
<tr><td><code>font</code></td><td><code>a</code> (normal) or <code>b</code> (smaller)</td><td>a</td></tr>
<tr><td><code>width</code>, <code>height</code></td><td>integer 1-4, a multiplier of the character size (<a href="#sizes">details</a>)</td><td>1</td></tr>
<tr><td><code>newline</code></td><td>false to keep the next block on the same line</td><td>true</td></tr>
</table>
<p>Each block sets its own style. Nothing carries over from the previous block.</p>
<ul>
  <li><strong>Line width</strong> is <strong><?= $e($cols) ?> characters</strong> in font A and <strong><?= $e($colsB) ?></strong> in font B. Divide by <code>width</code> for enlarged text (width 2 gives <?= $e(intdiv($cols, 2)) ?> characters in font A). Longer lines wrap automatically at the edge and are not trimmed.</li>
  <li>There is no automatic word wrap: a long line breaks mid-word at the edge. Wrap or pad text yourself if layout matters. Spaces and a monospace layout let you build columns and tables.</li>
  <li>Tabs become 4 spaces. <code>\r\n</code> and <code>\r</code> become new lines.</li>
  <li><code>newline: false</code> is useful for mixing styles on one line, e.g. a normal block followed by a bold block. Alignment applies to the whole line, so keep both blocks on the same <code>align</code>.</li>
</ul>

<h4 id="sizes">Text sizes (<code>width</code> and <code>height</code>)</h4>
<p><code>width</code> and <code>height</code> each take a whole number from 1 to 4 and multiply the character size. They are independent, so any combination works (for example width 3, height 1). The multiplier is applied to the whole block, and a block's size does not affect the blocks after it.</p>
<table>
<tr><th>Name</th><th><code>width</code></th><th><code>height</code></th><th>Result</th><th>Characters per line<br>(font A / font B)</th></tr>
<?php foreach ([['Normal', 1, 1, 'Default size.'], ['Wide', 2, 1, 'Twice as wide, normal height.'], ['Tall', 1, 2, 'Normal width, twice as tall.'], ['Double', 2, 2, 'Twice as wide and twice as tall. Good for headings and totals.'], ['Triple', 3, 3, 'Three times as large in both directions.'], ['4x4 (maximum)', 4, 4, 'Largest size. Four times as wide and tall.']] as [$name, $w, $h, $desc]): ?>
<tr><td><?= $e($name) ?></td><td><?= $w ?></td><td><?= $h ?></td><td><?= $e($desc) ?></td><td><?= intdiv($cols, $w) ?> / <?= intdiv($colsB, $w) ?></td></tr>
<?php endforeach; ?>
</table>
<ul>
  <li>The characters-per-line column is the line width divided by <code>width</code> (rounded down). Text beyond that wraps to the next line, and each wrapped line is also <code>height</code> times as tall. At 4x4 only <?= intdiv($cols, 4) ?> characters fit per line in font A, so keep enlarged text short.</li>
  <li><code>height</code> makes the printed line taller by the same factor: a height 4 line is as tall as four normal lines.</li>
  <li>Sizes work with every other option (<code>bold</code>, <code>invert</code>, <code>underline</code>, <code>align</code>, <code>font</code>). Font B is a smaller font, so the same multiplier gives a smaller result than font A, with more characters per line.</li>
  <li>With <code>newline: false</code>, blocks of different sizes can share one line. They sit on a common bottom edge, and the line is as tall as the tallest block.</li>
  <li>Values outside 1-4, or non-integers such as <code>2.5</code> or <code>"2"</code>, are rejected with a 422 error.</li>
</ul>
<p>Examples (the <code>//</code> comments are for illustration only; JSON itself has no comments):</p>
<pre><code>{"type": "text", "text": "TOTAL", "width": 2, "height": 2, "bold": true}          // double
{"type": "text", "text": "WIDE", "width": 2}                                        // wide only
{"type": "text", "text": "TALL", "height": 2}                                       // tall only
{"type": "text", "text": "BIG", "width": 4, "height": 4, "align": "center"}         // 4x4, <?= intdiv($cols, 4) ?> chars max per line
{"type": "text", "text": " SALE ", "width": 3, "height": 3, "invert": true}         // large, white on black</code></pre>

<h3><code>image</code></h3>
<table>
<tr><th>Field</th><th>Values</th><th>Default</th></tr>
<tr><td><code>data</code> (required)</td><td>base64 of a PNG, JPEG or GIF file (a <code>data:image/png;base64,...</code> URL also works)</td><td></td></tr>
<tr><td><code>align</code></td><td><code>left</code> <code>center</code> <code>right</code> (matters for images narrower than <?= $e($P['max_image_width']) ?> dots)</td><td>left</td></tr>
<tr><td><code>threshold</code></td><td>1-254. Pixels darker than this print black</td><td>128</td></tr>
</table>
<p>See <a href="#images">Images</a> below for how to prepare them.</p>

<h3><code>divider</code></h3>
<p>A full-width line of one character. <code>{"type":"divider","char":"-"}</code>, where <code>char</code> is one of <code>- = * _ .</code> (default <code>-</code>).</p>

<h3><code>feed</code></h3>
<p>Blank lines: <code>{"type":"feed","lines":2}</code>, from 1 to <?= $e($L['max_feed_lines']) ?>.</p>

<h2 id="chars">Characters</h2>
<p>Text is converted from UTF-8 to the printer's <strong>PC858</strong> character set (Western European + euro).</p>
<table>
<tr><th class="ok">Supported</th><th class="no">Not supported</th></tr>
<tr><td>
  Letters, digits and all ASCII punctuation<br>
  Western European accents: <span class="mono">àáâãäå èéêë ìíîï òóôõö ùúûü ý ÿ ñ ç ß æ ø ð þ</span> and capitals<br>
  <span class="mono">€ £ ¥ ¢ ¤</span> currency<br>
  <span class="mono">± × ÷ ¼ ½ ¾ ¹ ² ³ ° µ ¬ ¿ ¡ © ® § ¶ · « » ª º</span><br>
  Box drawing <span class="mono">┌─┐│└┘├┤┬┴┼ ╔═╗║╚╝</span> and blocks/shades <span class="mono">█ ▀ ▄ ▌ ▐ ░ ▒ ▓ ■</span><br>
  Smart quotes, en/em dashes, <code>…</code>, <code>•</code> and <code>™</code> are converted to plain ASCII look-alikes
</td><td>
  Anything outside the set above prints as <code class="no">?</code> (one <code>?</code> per character; the rest of the line is fine):<br>
  Emoji, CJK (Chinese/Japanese/Korean), Cyrillic, Greek, Arabic, Hebrew, Thai<br>
  Card suits, smileys, ♪ ★ ✓ ✔ ✗, arrows like → ←, ▲ ► ▼ ◄ ● ○<br>
  Combining accents (send precomposed characters)<br>
  Control characters: they are removed, which is how raw printer commands are prevented
</td></tr>
</table>
<div class="note">Need a symbol or non-Latin script? Render it into an image block instead.</div>

<h2 id="images">Images</h2>
<p><strong>The server does not resize or dither images.</strong> Send an image that is ready to print. It is only checked and converted to pure black and white with the threshold.</p>
<ul>
  <li>Formats: PNG, JPEG, GIF (first frame). Transparency is flattened onto <strong>white</strong>.</li>
  <li>Maximum <strong><?= $e($P['max_image_width']) ?> × <?= $e($P['max_image_height']) ?> pixels</strong>, and <?= $e($kb((int)$L['max_image_bytes'])) ?> decoded size. Images wider than the limit are rejected, not shrunk. 1 pixel = 1 printer dot (about 8 dots per mm), so <?= $e($P['max_image_width']) ?> dots is roughly <?= $e(round((int)$P['max_image_width'] / 8)) ?> mm wide.</li>
  <li>Up to <?= $e($L['max_images']) ?> images and <?= $e($L['max_total_image_height']) ?> pixels of total image height per job.</li>
  <li>The printer is <strong>black and white only</strong>. Greys, photos and gradients must be <strong>dithered</strong> by you first. Otherwise they turn into hard black/white regions at the threshold. Solid line art and text already render well.</li>
  <li>Small images can be placed left, center or right with <code>align</code>.</li>
</ul>
<p>Preparing an image in Python (Pillow):</p>
<pre><code>from PIL import Image
import base64, io

im = Image.open("logo.png").convert("RGBA")
bg = Image.new("RGBA", im.size, "white"); bg.alpha_composite(im)   # flatten transparency
im = bg.convert("L")
im.thumbnail((<?= $e($P['max_image_width']) ?>, <?= $e($P['max_image_height']) ?>))                     # resize, keep aspect ratio
im = im.convert("1")                                       # 1-bit with Floyd-Steinberg dithering
buf = io.BytesIO(); im.save(buf, "PNG")
block = {"type": "image", "data": base64.b64encode(buf.getvalue()).decode(), "align": "center"}</code></pre>
<p>Or with ImageMagick: <code>magick in.png -background white -flatten -resize <?= $e($P['max_image_width']) ?>x -colorspace Gray -dither FloydSteinberg -monochrome out.png</code></p>

<h2 id="limits">Limits</h2>
<table>
<tr><th>Limit</th><th>Value</th></tr>
<tr><td>Request body</td><td><?= $e($kb((int)$L['max_body_bytes'])) ?></td></tr>
<tr><td>Blocks per job</td><td><?= $e($L['max_blocks']) ?></td></tr>
<tr><td>Characters per text block / per job</td><td><?= $e($L['max_text_block_chars']) ?> / <?= $e($L['max_total_text_chars']) ?></td></tr>
<tr><td>Image size</td><td><?= $e($P['max_image_width']) ?> × <?= $e($P['max_image_height']) ?> px, <?= $e($kb((int)$L['max_image_bytes'])) ?> each, <?= $e($L['max_images']) ?> per job, <?= $e($L['max_total_image_height']) ?> px total height</td></tr>
<tr><td>Characters per line</td><td><?= $e($cols) ?> (font A), <?= $e($colsB) ?> (font B), divided by <code>width</code></td></tr>
<tr><td>Request rate</td><td><?= $e($R['jobs_per_minute']) ?> jobs per minute per application (HTTP 429 with <code>Retry-After</code> beyond that)</td></tr>
</table>
<h3>What it can't do</h3>
<ul>
  <li>Colour or grey levels, italics, custom fonts, rotation, or text sizes beyond 4×.</li>
  <li>Barcodes, QR codes, tables or columns as a feature. Build them with spaces/box characters, or send them as an image.</li>
  <li>Printer status, paper-out detection, or a delivery receipt. <code>success</code> means the data was sent to the printer, not that paper came out.</li>
  <li>Multiple cuts in one job, or choosing a different printer.</li>
  <li>Queueing: jobs print one at a time. If the printer is busy you may get 503 <code>printer_busy</code>; retry shortly (with the same <code>job_id</code>).</li>
</ul>

<h2 id="errors">Responses and errors</h2>
<p>Errors have the shape <code>{"success":false,"error":{"code":"...","message":"..."}}</code>. For <code>invalid_job</code> the message names the offending field, e.g. <code>blocks[3].width: must be an integer from 1 to 4</code>.</p>
<table>
<tr><th>HTTP</th><th><code>error.code</code></th><th>Meaning / what to do</th></tr>
<tr><td>400</td><td><code>invalid_json</code></td><td>Body isn't a JSON object.</td></tr>
<tr><td>401</td><td><code>unauthorized</code></td><td>Missing or wrong bearer token.</td></tr>
<tr><td>403</td><td><code>forbidden</code></td><td>Your network or IP isn't allowed.</td></tr>
<tr><td>405</td><td><code>method_not_allowed</code></td><td>Use POST.</td></tr>
<tr><td>413</td><td><code>payload_too_large</code></td><td>Body over <?= $e($kb((int)$L['max_body_bytes'])) ?>.</td></tr>
<tr><td>415</td><td><code>unsupported_media_type</code></td><td>Send <code>Content-Type: application/json</code>.</td></tr>
<tr><td>422</td><td><code>invalid_job</code></td><td>A field is wrong or over a limit. Fix it, don't retry as-is.</td></tr>
<tr><td>429</td><td><code>rate_limited</code>, <code>too_many_failures</code></td><td>Wait for <code>Retry-After</code> seconds.</td></tr>
<tr><td>502</td><td><code>printer_unreachable</code>, <code>printer_write_failed</code></td><td>Printer off, offline or the connection dropped. Retry with the same <code>job_id</code>. If it dropped mid-print, part of the job may already have printed.</td></tr>
<tr><td>503</td><td><code>printer_busy</code></td><td>Another job is printing. Retry shortly.</td></tr>
<tr><td>500</td><td><code>server_error</code> and others</td><td>Server-side problem. Tell the administrator.</td></tr>
</table>

<h2 id="examples">Examples</h2>
<h3>A receipt</h3>
<pre><code>{
  "job_id": "order-1042",
  "blocks": [
    {"type": "text", "text": " ACME CAFE ", "align": "center", "bold": true, "invert": true, "width": 2, "height": 2},
    {"type": "text", "text": "Order #1042", "align": "center"},
    {"type": "divider", "char": "="},
    {"type": "text", "text": "2x Flat white               $9.00"},
    {"type": "text", "text": "1x Croissant                $4.50"},
    {"type": "divider", "char": "-"},
    {"type": "text", "text": "TOTAL  $13.50", "bold": true, "align": "right", "width": 2},
    {"type": "feed", "lines": 1},
    {"type": "text", "text": "Thank you!", "align": "center", "underline": true}
  ],
  "cut": "partial"
}</code></pre>
<h3>Python</h3>
<pre><code>import requests
r = requests.post("<?= $e($endpoint) ?>",
                  headers={"Authorization": "Bearer YOUR_TOKEN"},
                  json={"job_id": "order-1042", "blocks": [{"type": "text", "text": "Hello"}]},
                  timeout=30)
r.raise_for_status()   # raises on 4xx/5xx. Read r.json()["error"] for details</code></pre>
<h3>JavaScript</h3>
<pre><code>const r = await fetch("<?= $e($endpoint) ?>", {
  method: "POST",
  headers: {"Authorization": "Bearer YOUR_TOKEN", "Content-Type": "application/json"},
  body: JSON.stringify({blocks: [{type: "text", text: "Hello"}]})
});
const body = await r.json();   // {success: true, ...} or {success: false, error: {code, message}}</code></pre>
<p>Call this API from a server or backend job, not directly from a browser page: browsers on other origins are blocked, and the token must stay secret.</p>
<p>Want to experiment? Use the <a href="../demo.html">demo page</a> to edit and send a job by hand.</p>
</div>
</body>
</html>
