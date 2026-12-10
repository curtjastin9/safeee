<?php
declare(strict_types=1);

/**
 * ---------------------------------------------------------------------
 * Digital ID uploads: safe handling of JPG / PNG / WEBP and (for Digital ID types only) PDF,
 * plus server-side QR decoding.
 *
 * Security model
 *  - The file EXTENSION and the browser-supplied MIME type are never trusted. The type is decided from the
 *    file CONTENT (finfo + magic bytes + a real decode attempt).
 *  - Nothing the user uploads is ever stored or served as-is. Images are re-encoded to JPEG (GD) and PDFs are
 *    RASTERISED to JPEG pages, so scripts / embedded files / polyglot payloads cannot survive.
 *  - PDF limits: size, page count, no encryption, no active-content tokens (/JavaScript /JS /Launch /EmbeddedFile
 *    /RichMedia /XFA /SubmitForm), bounded page dimensions, bounded render time.
 *  - PDF support needs Poppler (`pdfinfo` + `pdftoppm`; apt install poppler-utils). Without it PDFs are refused
 *    with a clear message and users can upload a screenshot instead. No other library is needed.
 *  - External programs are run with proc_open() and an ARGUMENT ARRAY (no shell), a timeout, and temp files.
 * ---------------------------------------------------------------------
 */

if (!defined('DID_PDF_MAX_MB'))    define('DID_PDF_MAX_MB', 6);
if (!defined('DID_PDF_MAX_PAGES')) define('DID_PDF_MAX_PAGES', 3);
if (!defined('DID_PDF_RENDER_PX')) define('DID_PDF_RENDER_PX', 2000);   // longest side of a rendered page
if (!defined('DID_PROC_TIMEOUT'))  define('DID_PROC_TIMEOUT', 20);      // seconds per external program

/** Run a program (no shell). @return array{code:int, out:string, err:string, timeout:bool}|null null = cannot start */
function did_run(array $argv, int $timeout = DID_PROC_TIMEOUT, int $maxOut = 1048576): ?array
{
    $proc = @proc_open($argv, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) return null;
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $out = $err = '';
    $start = time();
    $timedOut = false;
    while (true) {
        $out .= (string) fread($pipes[1], 65536);
        $err .= (string) fread($pipes[2], 65536);
        if (strlen($out) > $maxOut) { proc_terminate($proc); $out = substr($out, 0, $maxOut); break; }
        $st = proc_get_status($proc);
        if (!$st['running']) break;
        if (time() - $start > $timeout) { proc_terminate($proc, 9); $timedOut = true; break; }
        usleep(50000);
    }
    $out .= (string) stream_get_contents($pipes[1]);
    $err .= (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    $code = proc_close($proc);
    return ['code' => $timedOut ? -1 : $code, 'out' => $out, 'err' => $err, 'timeout' => $timedOut];
}

function did_binary(string $name, string $envVar): ?string
{
    $env = (string) getenv($envVar);
    if ($env !== '' && is_file($env) && is_executable($env)) return $env;
    foreach (['/usr/bin/', '/usr/local/bin/', '/opt/homebrew/bin/'] as $dir) {
        if (is_file($dir . $name) && is_executable($dir . $name)) return $dir . $name;
    }
    return null;
}

function did_pdf_supported(): bool
{
    return did_binary('pdfinfo', 'SAFETRADE_PDFINFO_PATH') !== null && did_binary('pdftoppm', 'SAFETRADE_PDFTOPPM_PATH') !== null;
}

/** MIME decided from the file's CONTENT. */
function did_sniff_mime(string $path): string
{
    if (!function_exists('finfo_open')) return '';
    $f = finfo_open(FILEINFO_MIME_TYPE);
    $m = $f ? (string) finfo_file($f, $path) : '';
    return $m;
}

/** Remove the temp files of a prepared upload. */
function did_cleanup(array $prep): void
{
    foreach ((array) ($prep['temp_files'] ?? []) as $f) @unlink((string) $f);
    if (!empty($prep['temp_dir']) && is_dir((string) $prep['temp_dir'])) @rmdir((string) $prep['temp_dir']);
}

/**
 * Validate an upload by CONTENT and produce one or more raster images for the rest of the pipeline.
 *
 * @param array $file  one $_FILES entry
 * @return array{ok:bool, error:?string, kind:?string, sniffed:?string, work_path:?string, extra_paths:string[],
 *               pages:int, original_sha256:?string, temp_files:string[], temp_dir:?string}
 */
function did_prepare_upload(array $file, bool $allowPdf): array
{
    $r = ['ok' => false, 'error' => null, 'kind' => null, 'sniffed' => null, 'work_path' => null, 'extra_paths' => [],
          'pages' => 1, 'original_sha256' => null, 'temp_files' => [], 'temp_dir' => null];
    $fail = static function (array $r, string $m): array { $r['error'] = $m; did_cleanup($r); $r['temp_files'] = []; return $r; };

    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) return $fail($r, 'upload failed');
    $path = (string) ($file['tmp_name'] ?? '');
    if ($path === '' || !is_file($path)) return $fail($r, 'upload failed');
    $size = (int) filesize($path);
    if ($size <= 0) return $fail($r, 'the file is empty');

    $head = (string) file_get_contents($path, false, null, 0, 1024);
    $sniff = did_sniff_mime($path);
    $r['sniffed'] = $sniff;
    $r['original_sha256'] = (string) hash_file('sha256', $path);

    // ---------- images ----------
    if (in_array($sniff, ['image/jpeg', 'image/png', 'image/webp'], true)) {
        if ($size > MAX_UPLOAD_MB * 1024 * 1024) return $fail($r, 'file is over the ' . MAX_UPLOAD_MB . 'MB limit');
        $info = @getimagesize($path);
        if ($info === false || $info['mime'] !== $sniff) return $fail($r, 'the file content is not a valid ' . strtoupper(substr($sniff, 6)) . ' image');
        if ($info[0] * $info[1] > (defined('ID_Q_MAX_PIXELS') ? ID_Q_MAX_PIXELS : 40000000)) return $fail($r, 'the image is too large (over 40 megapixels)');
        $r['ok'] = true; $r['kind'] = 'image'; $r['work_path'] = $path;
        return $r;
    }

    // ---------- PDF ----------
    if ($sniff === 'application/pdf' || str_starts_with(ltrim($head, "\x00\t\r\n "), '%PDF-')) {
        if (!$allowPdf) return $fail($r, 'PDF files are only accepted for Digital ID types — please upload a JPG, PNG or WEBP photo');
        if ($sniff !== 'application/pdf' || !str_contains(substr($head, 0, 1024), '%PDF-')) return $fail($r, 'the file content is not a valid PDF');
        if ($size > DID_PDF_MAX_MB * 1024 * 1024) return $fail($r, 'the PDF is over the ' . DID_PDF_MAX_MB . 'MB limit');
        $pdfinfo = did_binary('pdfinfo', 'SAFETRADE_PDFINFO_PATH');
        $pdftoppm = did_binary('pdftoppm', 'SAFETRADE_PDFTOPPM_PATH');
        if ($pdfinfo === null || $pdftoppm === null) return $fail($r, 'PDF upload is not available on this server (poppler-utils is not installed) — please upload a screenshot (PNG/JPG) of your Digital ID instead');

        // active / embedded content
        $raw = (string) file_get_contents($path);
        if (preg_match('#/(JavaScript|JS|Launch|EmbeddedFile|EmbeddedFiles|RichMedia|XFA|SubmitForm)\b#', $raw)) {
            return $fail($r, 'the PDF contains scripts, actions or embedded files, which are not allowed');
        }
        unset($raw);

        $info = did_run([$pdfinfo, '-box', $path], 10);
        if ($info === null || $info['code'] !== 0) return $fail($r, 'the PDF could not be read (damaged or not a real PDF)');
        if (preg_match('/^Encrypted:\s+yes/mi', $info['out'])) return $fail($r, 'encrypted / password-protected PDFs are not accepted');
        if (!preg_match('/^Pages:\s+(\d+)/mi', $info['out'], $m)) return $fail($r, 'the PDF page count could not be read');
        $pages = (int) $m[1];
        if ($pages < 1) return $fail($r, 'the PDF has no pages');
        if ($pages > DID_PDF_MAX_PAGES) return $fail($r, 'the PDF has ' . $pages . ' pages — at most ' . DID_PDF_MAX_PAGES . ' are accepted');
        if (preg_match('/^Page size:\s+([\d.]+)\s+x\s+([\d.]+)/mi', $info['out'], $m) && (max((float) $m[1], (float) $m[2]) > 3000 || min((float) $m[1], (float) $m[2]) < 20)) {
            return $fail($r, 'the PDF page size is not reasonable for an ID document');
        }

        $dir = sys_get_temp_dir() . '/didpdf_' . bin2hex(random_bytes(8));
        if (!@mkdir($dir, 0700)) return $fail($r, 'could not create a temporary folder');
        $r['temp_dir'] = $dir;
        $run = did_run([$pdftoppm, '-jpeg', '-r', '150', '-scale-to', (string) DID_PDF_RENDER_PX, '-f', '1', '-l', (string) $pages, $path, $dir . '/p'], DID_PROC_TIMEOUT);
        $files = glob($dir . '/p-*.jpg') ?: [];
        sort($files, SORT_NATURAL);
        $r['temp_files'] = $files;
        if ($run === null || $run['code'] !== 0 || !$files) return $fail($r, $run['timeout'] ?? false ? 'the PDF took too long to process' : 'the PDF could not be converted to an image');
        foreach ($files as $f) {
            $gi = @getimagesize($f);
            if ($gi === false || $gi[0] * $gi[1] > 12000000) return $fail($r, 'the PDF page could not be converted safely');
        }
        $r['ok'] = true; $r['kind'] = 'pdf'; $r['pages'] = count($files);
        $r['work_path'] = $files[0];
        $r['extra_paths'] = array_slice($files, 1);
        return $r;
    }

    return $fail($r, $allowPdf ? 'not a recognised JPG, PNG, WEBP or PDF file' : 'not a recognized JPG/PNG/WEBP image');
}

/* ===================================================================
 * Server-side QR decoding (optional external decoder; the browser's jsQR result is only a fallback hint)
 * =================================================================== */

/**
 * Decode QR codes in an image on the server.
 *   env SAFETRADE_QR_DECODER=/path/to/program   -> called as `program <image.png>`; prints the payload; exit 0 = found, 1 = none
 *   otherwise `zbarimg` (apt install zbar-tools) is used when present.
 * @return array{state:string, payload:?string, engine:?string}  state: decoded | none | unavailable
 */
function did_qr_decode_file(string $imagePath): array
{
    $custom = (string) getenv('SAFETRADE_QR_DECODER');
    $zbar = did_binary('zbarimg', 'SAFETRADE_ZBARIMG_PATH');
    if ($custom !== '' && is_file($custom) && is_executable($custom)) { $engine = 'custom'; }
    elseif ($zbar !== null) { $engine = 'zbarimg'; }
    else return ['state' => 'unavailable', 'payload' => null, 'engine' => null];

    // Work on a PNG copy no wider than 1800px (decoders are fastest and most reliable on crisp, moderate images).
    $tmp = tempnam(sys_get_temp_dir(), 'didqr_');
    if ($tmp === false) return ['state' => 'unavailable', 'payload' => null, 'engine' => null];
    $png = $tmp . '.png';
    @rename($tmp, $png);
    try {
        $img = function_exists('id_load_gd') ? id_load_gd($imagePath) : null;
        if ($img === null) return ['state' => 'none', 'payload' => null, 'engine' => $engine];
        $w = imagesx($img); $h = imagesy($img);
        $scale = min(1.0, 1800 / max($w, $h));
        if ($scale < 1.0) { $s = imagescale($img, max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale))); if ($s) { $img = $s; } }
        imagepng($img, $png);
        unset($img);
        $res = $engine === 'custom'
            ? did_run([$custom, $png], 20)
            : did_run([$zbar, '--quiet', '--raw', '-Sdisable', '-Sqrcode.enable', $png], 20);
        if ($res === null || $res['timeout']) return ['state' => 'unavailable', 'payload' => null, 'engine' => $engine];
        $out = trim(str_replace("\r", '', $res['out']));
        if ($res['code'] === 0 && $out !== '') {
            $first = trim(explode("\n", $out)[0]);
            // zbar prints one code per line; a QR with embedded newlines is rare for IDs — take the whole output if it is JSON-like
            if ($engine === 'custom' || ($out !== '' && $out[0] === '{')) $first = $out;
            return ['state' => 'decoded', 'payload' => substr($first, 0, DIGID_MAX_PAYLOAD * 2), 'engine' => $engine];
        }
        return ['state' => 'none', 'payload' => null, 'engine' => $engine];
    } finally {
        @unlink($png);
        @unlink($tmp);
    }
}
