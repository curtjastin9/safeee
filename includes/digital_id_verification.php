<?php
declare(strict_types=1);

/**
 * ---------------------------------------------------------------------
 * DIGITAL ID support — QR verification, information matching, and the explanation
 * ("why is this Digital ID valid / unverified / suspicious / invalid?").
 *
 * Plugs into the existing pipeline (includes/id_screening.php). Nothing here queries a
 * government system on its own: official verification only happens when an issuer has been
 * CONFIGURED (config/digital_id_issuers.json — see config/digital_id_issuers.example.json) with
 * a public key or verification endpoint that YOU have confirmed with the issuer.
 *
 * QR result vocabulary (digid_verify_qr()['result']):
 *   VERIFIED   payload authenticated by a trusted method (signature with a configured key, or an
 *              official endpoint on a trusted domain) AND its data matches this submission.
 *   UNVERIFIED a QR exists / was decoded, but its authenticity cannot be confirmed.
 *   INVALID    malformed, bad signature, or the official endpoint says it is not valid.
 *   MISMATCH   the QR data disagrees with what was typed or what is visible on the ID.
 *
 * Decoding a QR code NEVER makes anything VERIFIED. A URL or plain text is never VERIFIED.
 * Everything arriving from the browser (decoded payload, status flags) is untrusted input.
 * ---------------------------------------------------------------------
 */

const DIGID_VERIFIED   = 'VERIFIED';
const DIGID_UNVERIFIED = 'UNVERIFIED';
const DIGID_INVALID    = 'INVALID';
const DIGID_MISMATCH   = 'MISMATCH';

if (!defined('DIGID_MAX_PAYLOAD'))  define('DIGID_MAX_PAYLOAD', 4096);      // bytes of QR payload we will look at
if (!defined('DIGID_HTTP_TIMEOUT')) define('DIGID_HTTP_TIMEOUT', 8);        // seconds, official endpoint calls
if (!defined('DIGID_HTTP_MAX_BYTES')) define('DIGID_HTTP_MAX_BYTES', 65536);
// Auto-approval of Digital IDs stays OFF until an admin deliberately turns it on AND official verification exists.
if (!defined('ID_DIGITAL_AUTOPASS')) define('ID_DIGITAL_AUTOPASS', getenv('SAFETRADE_DIGITAL_ID_AUTOPASS') === '1');

/* ===================================================================
 * Issuer configuration (trusted keys / endpoints / domains)
 * =================================================================== */

/**
 * Loaded from config/digital_id_issuers.json (or env SAFETRADE_DIGID_ISSUERS_FILE). Missing file = no
 * issuer = no official verification (the safe default). A key or endpoint is only loaded if it has a
 * non-empty "confirmed_by" note: who at the issuer / which official document confirmed it. We never
 * ship guessed keys or URLs.
 *
 * @return array<string,array> issuer id => ['label','trusted_domains'=>[],'keys'=>[],'endpoint'=>?array,'iss_values'=>[]]
 */
function digid_issuers(?array $override = null, bool $reset = false): array
{
    static $cache = null;
    if ($override !== null) { $cache = digid_normalize_issuers($override); return $cache; }
    if ($reset) { $cache = null; }
    if ($cache !== null) return $cache;
    $file = (string) (getenv('SAFETRADE_DIGID_ISSUERS_FILE') ?: __DIR__ . '/../config/digital_id_issuers.json');
    $cache = [];
    if (is_file($file) && is_readable($file)) {
        $j = json_decode((string) file_get_contents($file), true);
        if (is_array($j)) $cache = digid_normalize_issuers($j['issuers'] ?? $j);
        else error_log('[SafeTrade] digital_id_issuers.json is not valid JSON — ignoring it');
    }
    return $cache;
}

function digid_normalize_issuers(array $raw): array
{
    $out = [];
    foreach ($raw as $id => $i) {
        if (!is_array($i) || empty($i['enabled'] ?? true)) continue;
        $id = is_string($id) ? $id : (string) ($i['id'] ?? '');
        if ($id === '') continue;
        $domains = [];
        foreach ((array) ($i['trusted_domains'] ?? []) as $d) {
            $d = strtolower(trim((string) $d));
            if ($d !== '' && preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/', $d)) $domains[] = $d;
        }
        $keys = [];
        foreach ((array) ($i['keys'] ?? []) as $k) {
            if (!is_array($k) || trim((string) ($k['confirmed_by'] ?? '')) === '') continue;     // unconfirmed key -> not loaded
            $alg = (string) ($k['alg'] ?? '');
            if (!in_array($alg, ['RS256', 'ES256', 'EdDSA'], true) || trim((string) ($k['public_key_pem'] ?? '')) === '') continue;
            $keys[] = ['kid' => (string) ($k['kid'] ?? ''), 'alg' => $alg, 'pem' => (string) $k['public_key_pem']];
        }
        $ep = null;
        $e = $i['endpoint'] ?? null;
        if (is_array($e) && trim((string) ($e['confirmed_by'] ?? '')) !== '' && $domains) {
            $ep = [
                'mode'           => in_array(($e['mode'] ?? 'qr_url'), ['qr_url', 'template'], true) ? $e['mode'] : 'qr_url',
                'url_template'   => (string) ($e['url_template'] ?? ''),      // https://host/path?token={token}   (mode=template)
                'valid_path'     => (string) ($e['valid_path'] ?? ''),         // dot path in the JSON reply, e.g. "data.valid"
                'valid_values'   => (array) ($e['valid_values'] ?? [true, 'valid', 'VALID']),
                'invalid_values' => (array) ($e['invalid_values'] ?? [false, 'invalid', 'INVALID', 'revoked', 'expired']),
                'fields'         => array_intersect_key((array) ($e['fields'] ?? []), array_flip(['name', 'id_number', 'dob', 'expiry'])),
            ];
            if ($ep['valid_path'] === '') $ep = null;
        }
        if (!$domains && !$keys) continue;
        $out[$id] = ['label' => (string) ($i['label'] ?? $id), 'trusted_domains' => $domains, 'keys' => $keys,
                     'endpoint' => $ep, 'iss_values' => array_map('strval', (array) ($i['iss_values'] ?? []))];
    }
    return $out;
}

/** True when at least one trusted key or official endpoint is configured. */
function digid_official_verification_available(): bool
{
    foreach (digid_issuers() as $i) {
        if ($i['keys'] || $i['endpoint']) return true;
    }
    return false;
}

/** Issuer id whose trusted_domains cover $host (exact or sub-domain), or null. */
function digid_issuer_for_host(string $host): ?string
{
    $host = strtolower(rtrim($host, '.'));
    foreach (digid_issuers() as $id => $i) {
        foreach ($i['trusted_domains'] as $d) {
            if ($host === $d || str_ends_with($host, '.' . $d)) return $id;
        }
    }
    return null;
}

/* ===================================================================
 * Payload handling
 * =================================================================== */

/** Binary-safe, length-capped, control characters removed. Output is for parsing/hashing, never echoed unescaped. */
function digid_sanitize_payload(string $raw): string
{
    $raw = substr($raw, 0, DIGID_MAX_PAYLOAD);
    if (!mb_check_encoding($raw, 'UTF-8')) $raw = mb_convert_encoding($raw, 'UTF-8', 'UTF-8');
    return trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $raw));
}

function digid_b64url_decode(string $s): ?string
{
    if ($s === '' || !preg_match('/^[A-Za-z0-9_-]+={0,2}$/', $s)) return null;
    $d = base64_decode(strtr(rtrim($s, '='), '-_', '+/'), true);
    return $d === false ? null : $d;
}

/** @return array{kind:string, url:?array, kv:array} kind: empty|jws|url|json|keyvalue|text */
function digid_classify_payload(string $p): array
{
    $out = ['kind' => 'text', 'url' => null, 'kv' => []];
    if ($p === '') return ['kind' => 'empty', 'url' => null, 'kv' => []];
    if (preg_match('/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]*$/', $p)) {
        $h = digid_b64url_decode(explode('.', $p)[0]);
        $hj = $h !== null ? json_decode($h, true) : null;
        if (is_array($hj) && isset($hj['alg'])) return ['kind' => 'jws', 'url' => null, 'kv' => []];
    }
    if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $p)) {
        $u = parse_url($p);
        $out['kind'] = 'url';
        $out['url'] = is_array($u) ? $u : [];
        $q = [];
        if (is_array($u) && !empty($u['query'])) parse_str((string) $u['query'], $q);
        $out['kv'] = digid_flatten($q);
        return $out;
    }
    if ($p[0] === '{' || $p[0] === '[') {
        $j = json_decode($p, true);
        if (is_array($j)) { $out['kind'] = 'json'; $out['kv'] = digid_flatten($j); return $out; }
    }
    if (preg_match_all('/([A-Za-z_][A-Za-z0-9_ .-]{0,40})\s*[:=]\s*([^\r\n|;&]{1,120})/', $p, $m, PREG_SET_ORDER) && count($m) >= 2) {
        $kv = [];
        foreach ($m as $x) $kv[strtolower(trim($x[1]))] = trim($x[2]);
        return ['kind' => 'keyvalue', 'url' => null, 'kv' => $kv];
    }
    return $out;
}

/** Flatten nested arrays into lower-case "a.b.c" => scalar string. */
function digid_flatten(array $a, string $prefix = '', int $depth = 0): array
{
    $out = [];
    if ($depth > 4) return $out;
    foreach ($a as $k => $v) {
        $key = strtolower($prefix . (string) $k);
        if (is_array($v)) $out += digid_flatten($v, $key . '.', $depth + 1);
        elseif (is_scalar($v)) $out[$key] = mb_substr(trim((string) $v), 0, 160);
    }
    return $out;
}

/**
 * Pick name / id number / dob / expiry out of a flattened payload. Every value is cleaned.
 * @return array{name:?string,id_number:?string,dob:?string,expiry:?string}
 */
function digid_extract_fields(array $kv): array
{
    $pick = static function (array $kv, array $names): ?string {
        foreach ($kv as $k => $v) {
            $leaf = substr(strrchr('.' . $k, '.'), 1);
            if (in_array($leaf, $names, true) && trim((string) $v) !== '') return (string) $v;
        }
        return null;
    };
    $date = static function (?string $v): ?string {
        if ($v === null) return null;
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $v, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) return "$m[1]-$m[2]-$m[3]";
        if (preg_match('/^\d{9,11}$/', $v) && (int) $v > 0) return gmdate('Y-m-d', (int) ($v > 99999999999 ? $v / 1000 : $v));   // epoch (exp/nbf style)
        $d = id_ocr_find_dates($v);
        return count($d) === 1 ? $d[0] : null;
    };
    $name = $pick($kv, ['name', 'full_name', 'fullname', 'fullnames']);
    if ($name === null) {
        $given = $pick($kv, ['given_name', 'given_names', 'givenname', 'first_name', 'firstname', 'fn']);
        $sur   = $pick($kv, ['surname', 'family_name', 'familyname', 'last_name', 'lastname', 'ln']);
        if ($given !== null || $sur !== null) $name = trim((string) $given . ' ' . (string) $sur);
    }
    $num = $pick($kv, ['id_number', 'idnumber', 'id_no', 'idno', 'pcn', 'psn', 'philsys_number', 'number', 'document_number', 'doc_number', 'crn', 'license_number', 'sub']);
    return [
        'name'      => $name !== null ? mb_substr(trim(preg_replace('/\s+/u', ' ', $name) ?? ''), 0, 120) : null,
        'id_number' => $num !== null ? id_normalize_number($num) : null,
        'dob'       => $date($pick($kv, ['dob', 'date_of_birth', 'birthdate', 'birth_date', 'birthday', 'bdate'])),
        'expiry'    => $date($pick($kv, ['expiry', 'expiry_date', 'expiration', 'expiration_date', 'valid_until', 'valid_thru', 'date_of_expiry', 'exp'])),
    ];
}

/* ===================================================================
 * Signature verification (JWS compact: RS256 / ES256 / EdDSA only)
 * =================================================================== */

function digid_ecdsa_raw_to_der(string $raw): ?string
{
    if (strlen($raw) !== 64) return null;
    $int = static function (string $b): string {
        $b = ltrim($b, "\x00");
        if ($b === '' || (ord($b[0]) & 0x80)) $b = "\x00" . $b;
        return "\x02" . chr(strlen($b)) . $b;
    };
    $body = $int(substr($raw, 0, 32)) . $int(substr($raw, 32));
    return "\x30" . chr(strlen($body)) . $body;
}

/** @return array{status:string, issuer:?string, claims:?array, detail:string} status: valid|invalid|unknown_key|unsupported|malformed */
function digid_jws_verify(string $token, ?array $issuers = null): array
{
    $issuers ??= digid_issuers();
    $fail = static fn(string $s, string $d, ?string $iss = null): array => ['status' => $s, 'issuer' => $iss, 'claims' => null, 'detail' => $d];
    $parts = explode('.', $token);
    if (count($parts) !== 3) return $fail('malformed', 'Not a three-part signed token.');
    $hdr = json_decode((string) digid_b64url_decode($parts[0]), true);
    $pay = json_decode((string) digid_b64url_decode($parts[1]), true);
    $sig = digid_b64url_decode($parts[2]);
    if (!is_array($hdr) || !is_array($pay)) return $fail('malformed', 'The signed token header or body is not valid JSON.');
    $alg = (string) ($hdr['alg'] ?? '');
    if (!in_array($alg, ['RS256', 'ES256', 'EdDSA'], true)) {
        return $fail('unsupported', 'Signature algorithm "' . mb_substr($alg, 0, 20) . '" is not supported (alg=none and HMAC are never accepted).');
    }
    if ($sig === null || $sig === '') return $fail('malformed', 'The token has no usable signature.');
    $kid = (string) ($hdr['kid'] ?? '');
    $cands = [];
    foreach ($issuers as $iid => $i) {
        foreach ($i['keys'] as $k) {
            if ($k['alg'] === $alg && ($kid === '' || $k['kid'] === '' || $k['kid'] === $kid)) $cands[] = [$iid, $k];
        }
    }
    if (!$cands) return $fail('unknown_key', 'The token is signed, but no trusted public key is configured for it (alg ' . $alg . ($kid !== '' ? ', kid ' . mb_substr($kid, 0, 40) : '') . ').');
    $data = $parts[0] . '.' . $parts[1];
    foreach ($cands as [$iid, $k]) {
        $ok = false;
        if ($alg === 'RS256') {
            $pk = @openssl_pkey_get_public($k['pem']);
            $ok = $pk !== false && @openssl_verify($data, $sig, $pk, OPENSSL_ALGO_SHA256) === 1;
        } elseif ($alg === 'ES256') {
            $pk = @openssl_pkey_get_public($k['pem']);
            $der = digid_ecdsa_raw_to_der($sig);
            $ok = $pk !== false && $der !== null && @openssl_verify($data, $der, $pk, OPENSSL_ALGO_SHA256) === 1;
        } else {   // EdDSA (Ed25519): SPKI PEM -> last 32 bytes are the raw key
            $der = base64_decode(preg_replace('/-----[^-]+-----|\s+/', '', $k['pem']) ?? '', true);
            if ($der !== false && strlen($der) >= 32 && function_exists('sodium_crypto_sign_verify_detached') && strlen($sig) === SODIUM_CRYPTO_SIGN_BYTES) {
                $ok = @sodium_crypto_sign_verify_detached($sig, $data, substr($der, -32));
            }
        }
        if ($ok) {
            $allowedIss = $issuers[$iid]['iss_values'] ?? [];
            if ($allowedIss && !in_array((string) ($pay['iss'] ?? ''), $allowedIss, true)) {
                return $fail('invalid', 'Signature is valid but the token issuer ("' . mb_substr((string) ($pay['iss'] ?? ''), 0, 60) . '") is not the configured issuer.', $iid);
            }
            return ['status' => 'valid', 'issuer' => $iid, 'claims' => $pay, 'detail' => 'Signature verified with the trusted ' . $alg . ' key of "' . $issuers[$iid]['label'] . '".'];
        }
    }
    return $fail('invalid', 'The digital signature does NOT verify against the trusted key(s) — the QR data was altered or was not issued by this issuer.', $cands[0][0]);
}

/* ===================================================================
 * Official endpoint verification (only when configured + confirmed)
 * =================================================================== */

function digid_json_path(array $j, string $path)
{
    foreach (explode('.', $path) as $seg) {
        if (!is_array($j) || !array_key_exists($seg, $j)) return null;
        $j = $j[$seg];
    }
    return $j;
}

/** Is this IP safe to call (public, routable)? SSRF guard. */
function digid_ip_is_public(string $ip): bool
{
    return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
}

/**
 * Default HTTP fetch: https only, port 443, host must resolve to PUBLIC IPs only (pinned with CURLOPT_RESOLVE),
 * no redirects, short timeout, response size capped. Returns [httpCode, body] or null.
 * @return array{0:int,1:string}|null
 */
function digid_http_get(string $url): ?array
{
    $u = parse_url($url);
    if (!$u || ($u['scheme'] ?? '') !== 'https' || empty($u['host']) || isset($u['user']) || isset($u['pass']) || (isset($u['port']) && (int) $u['port'] !== 443)) return null;
    if (!function_exists('curl_init')) return null;
    $host = (string) $u['host'];
    $resolved = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : @gethostbynamel($host);
    $ips = is_array($resolved) ? array_values(array_filter($resolved, 'is_string')) : [];
    if (!$ips) return null;   // unresolvable host (also what an offline server sees) -> 'unavailable', never 'valid'
    foreach ($ips as $ip) if (!digid_ip_is_public($ip)) return null;
    $ch = curl_init($url);
    $buf = '';
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_MAXREDIRS => 0,
        CURLOPT_TIMEOUT => DIGID_HTTP_TIMEOUT, CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_RESOLVE => [$host . ':443:' . $ips[0]],
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'User-Agent: SafeTrade-IDCheck/1'],
        CURLOPT_WRITEFUNCTION => static function ($c, string $chunk) use (&$buf): int {
            $buf .= $chunk;
            return strlen($buf) > DIGID_HTTP_MAX_BYTES ? 0 : strlen($chunk);
        },
    ]);
    $ok = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return $ok === false ? null : [$code, $buf];
}

/**
 * Ask the issuer's configured endpoint whether the document is valid.
 * @param callable|null $http injectable (tests): fn(string $url): ?array{0:int,1:string}
 * @return array{status:string, fields:array, detail:string}  status: valid|invalid|unavailable
 */
function digid_endpoint_verify(string $issuerId, string $qrUrl, string $payload, ?callable $http = null): array
{
    $iss = digid_issuers()[$issuerId] ?? null;
    $un = static fn(string $d): array => ['status' => 'unavailable', 'fields' => [], 'detail' => $d];
    if (!$iss || !$iss['endpoint']) return $un('No official verification endpoint is configured for this issuer.');
    $ep = $iss['endpoint'];
    $url = $qrUrl;
    if ($ep['mode'] === 'template') {
        if ($ep['url_template'] === '') return $un('Endpoint template is empty.');
        $url = str_replace(['{token}', '{payload_b64url}'], rawurlencode($payload), $ep['url_template']);
    }
    $host = (string) (parse_url($url, PHP_URL_HOST) ?: '');
    if ($host === '' || digid_issuer_for_host($host) !== $issuerId) return $un('Endpoint host is not on this issuer\'s trusted domain list.');
    $http ??= 'digid_http_get';
    $r = $http($url);
    if ($r === null) return $un('The official verification service could not be reached (offline, blocked or timed out).');
    [$code, $body] = $r;
    if ($code >= 500 || $code === 429 || $code === 0) return $un('The official verification service is unavailable (HTTP ' . $code . ').');
    $j = json_decode($body, true);
    if (!is_array($j)) return $un('The official verification service returned something that is not JSON (HTTP ' . $code . ').');
    $v = digid_json_path($j, $ep['valid_path']);
    $fields = [];
    foreach ($ep['fields'] as $k => $path) {
        $x = digid_json_path($j, (string) $path);
        if (is_scalar($x)) $fields[$k] = (string) $x;
    }
    $fx = digid_extract_fields($fields);
    $inList = static function ($v, array $list): bool {
        foreach ($list as $x) if ($v === $x || (is_string($v) && is_string($x) && strcasecmp($v, $x) === 0)) return true;
        return false;
    };
    if ($v !== null && $inList($v, $ep['invalid_values'])) return ['status' => 'invalid', 'fields' => $fx, 'detail' => 'The official service says this document is NOT valid.'];
    if ($v !== null && $inList($v, $ep['valid_values']))   return ['status' => 'valid', 'fields' => $fx, 'detail' => 'The official service confirmed this document is valid.'];
    return $un('The official service answered, but not with a recognised valid/invalid value.');
}

/* ===================================================================
 * Adapters for issuer-specific QR formats (optional extension point)
 * =================================================================== */

/** @var array<string,callable> name => fn(string $payload, array $classified): ?array{status:string, issuer:?string, fields:array, detail:string} */
function digid_adapters(?string $name = null, ?callable $fn = null): array
{
    static $reg = [];
    if ($name !== null && $fn !== null) $reg[$name] = $fn;
    return $reg;
}

/* ===================================================================
 * Comparison: QR data vs typed data vs what is visible on the ID
 * =================================================================== */

/**
 * @param array $f  fields from the QR (name,id_number,dob,expiry)
 * @param array $typed  ['name'=>string,'number'=>normalised,'expiry'=>Y-m-d|'']
 * @param array $visible ['vision'=>?array,'ocr_text'=>?string]
 * @return array{rows:array[], mismatches:string[], compared:int}
 */
function digid_compare(array $f, array $typed, array $visible): array
{
    $rows = [];
    $mism = [];
    $compared = 0;
    $vision = $visible['vision'] ?? null;
    $ocr = $visible['ocr_text'] ?? null;
    $hay = ($ocr !== null && trim($ocr) !== '') ? id_alnum_upper($ocr) : '';
    $dates = ($ocr !== null && trim($ocr) !== '') ? id_ocr_find_dates($ocr) : [];

    // ---- name ----
    if (($f['name'] ?? null) !== null && $f['name'] !== '') {
        $row = ['field' => 'name', 'label' => 'Full name', 'qr' => $f['name'], 'typed' => 'n/a', 'visible' => 'n/a', 'note' => ''];
        if (trim((string) $typed['name']) !== '') {
            $s = id_name_similarity((string) $typed['name'], $f['name'])['score'];
            $row['typed'] = $s >= ID_NAME_PASS_MIN ? 'match' : ($s >= ID_NAME_ADMIN_MIN ? 'close' : 'mismatch');
            $row['note'] = 'typed-name similarity ' . number_format($s * 100) . '%';
        }
        $vn = $vision ? ($vision['full_name'] ?? trim((string) ($vision['given_names'] ?? '') . ' ' . (string) ($vision['surname'] ?? ''))) : '';
        if (trim((string) $vn) !== '') {
            $s = id_name_similarity($f['name'], (string) $vn)['score'];
            $row['visible'] = $s >= ID_NAME_PASS_MIN ? 'match' : ($s >= ID_NAME_ADMIN_MIN ? 'close' : 'mismatch');
        } elseif ($hay !== '') {
            $r = id_name_in_text($f['name'], (string) $ocr);
            $row['visible'] = $r['score'] >= ID_NAME_PASS_MIN ? 'match' : ($r['score'] >= ID_NAME_ADMIN_MIN ? 'close' : 'n/a');   // OCR text is noisy: absence is inconclusive
        }
        $rows[] = $row; $compared++;
        if ($row['typed'] === 'mismatch' || $row['visible'] === 'mismatch') $mism[] = 'name';
    }
    // ---- id number ----
    if (($f['id_number'] ?? null) !== null && $f['id_number'] !== '') {
        $row = ['field' => 'id_number', 'label' => 'ID number', 'qr' => id_mask_number($f['id_number']), 'typed' => 'n/a', 'visible' => 'n/a', 'note' => ''];
        if ($typed['number'] !== '') $row['typed'] = $f['id_number'] === $typed['number'] ? 'match' : 'mismatch';
        $vNum = $vision && !empty($vision['id_number']) ? id_normalize_number((string) $vision['id_number']) : null;
        if ($vNum !== null) $row['visible'] = $vNum === $f['id_number'] ? 'match' : 'mismatch';
        elseif ($hay !== '') { $fz = id_find_fuzzy($f['id_number'], $hay); $row['visible'] = $fz === 0 ? 'match' : ($fz === 1 ? 'close' : 'n/a'); }
        $rows[] = $row; $compared++;
        if ($row['typed'] === 'mismatch' || $row['visible'] === 'mismatch') $mism[] = 'id_number';
    }
    // ---- date of birth (not typed on the form; compared with what is visible) ----
    if (($f['dob'] ?? null) !== null) {
        $row = ['field' => 'dob', 'label' => 'Date of birth', 'qr' => $f['dob'], 'typed' => 'n/a', 'visible' => 'n/a', 'note' => 'date of birth is not collected on the form'];
        $vd = $vision['date_of_birth'] ?? null;
        if ($vd !== null) $row['visible'] = $vd === $f['dob'] ? 'match' : 'mismatch';
        elseif ($dates) $row['visible'] = in_array($f['dob'], $dates, true) ? 'match' : 'n/a';
        $rows[] = $row; $compared++;
        if ($row['visible'] === 'mismatch') $mism[] = 'dob';
    }
    // ---- expiry ----
    if (($f['expiry'] ?? null) !== null) {
        $row = ['field' => 'expiry', 'label' => 'Expiry date', 'qr' => $f['expiry'], 'typed' => 'n/a', 'visible' => 'n/a', 'note' => ''];
        if ($typed['expiry'] !== '') $row['typed'] = $f['expiry'] === $typed['expiry'] ? 'match' : 'mismatch';
        $ve = $vision['expiry_date'] ?? null;
        if ($ve !== null) $row['visible'] = $ve === $f['expiry'] ? 'match' : 'mismatch';
        elseif ($dates) $row['visible'] = in_array($f['expiry'], $dates, true) ? 'match' : 'n/a';
        $rows[] = $row; $compared++;
        if ($row['typed'] === 'mismatch' || $row['visible'] === 'mismatch') $mism[] = 'expiry';
    }
    return ['rows' => $rows, 'mismatches' => array_values(array_unique($mism)), 'compared' => $compared];
}

/* ===================================================================
 * QR input resolution (server decode is authoritative; browser decode is a fallback hint)
 * =================================================================== */

/**
 * Combine what the SERVER decoded from the stored image(s) with what the BROWSER claims.
 *
 * @param array $server  list of ['where'=>'front|page2|live','state'=>'decoded|none|unavailable','payload'=>?string]
 * @param array $client  ['status'=>found|none|error|'', 'payload'=>string, 'where'=>string]   (untrusted)
 * @return array{state:string, payload:string, source:string, notes:string[]}  state: decoded | absent | unreadable
 */
function digid_resolve_qr_input(array $server, array $client): array
{
    $notes = [];
    $serverRan = false;
    foreach ($server as $s) {
        if (($s['state'] ?? '') !== 'unavailable') $serverRan = true;
        if (($s['state'] ?? '') === 'decoded' && ($s['payload'] ?? '') !== '') {
            $p = digid_sanitize_payload((string) $s['payload']);
            $cp = digid_sanitize_payload((string) ($client['payload'] ?? ''));
            if (($client['status'] ?? '') === 'found' && $cp !== '' && $cp !== $p) {
                $notes[] = 'The QR decoded in the browser differs from the one decoded by the server — the server\'s reading was used.';
            }
            return ['state' => 'decoded', 'payload' => $p, 'source' => 'server:' . ($s['where'] ?? 'front'), 'notes' => $notes];
        }
    }
    $cs = (string) ($client['status'] ?? '');
    $cp = digid_sanitize_payload((string) ($client['payload'] ?? ''));
    if ($cs === 'found' && $cp !== '') {
        $notes[] = $serverRan
            ? 'Only the user\'s browser reported a QR (the server decoder found none) — treated as an unverified claim.'
            : 'QR was decoded in the browser only (no server-side QR decoder installed) — treated as an unverified claim.';
        return ['state' => 'decoded', 'payload' => $cp, 'source' => 'client', 'notes' => $notes];
    }
    if ($cs === 'error') {
        $notes[] = 'The browser could not scan this file for a QR code.';
        return ['state' => 'unreadable', 'payload' => '', 'source' => 'none', 'notes' => $notes];
    }
    if (!$serverRan && $cs === '') $notes[] = 'No QR scan was performed (JavaScript blocked and no server decoder installed).';
    return ['state' => 'absent', 'payload' => '', 'source' => 'none', 'notes' => $notes];
}

/* ===================================================================
 * Core: verify one QR payload
 * =================================================================== */

/**
 * @param array $in  state (decoded|absent|unreadable), payload, source, notes,
 *                   typed{name,number,expiry}, visible{vision,ocr_text}, http? (test hook), now? (test hook)
 * @return array  see the header comment; always has result, auth_status, authenticated, reasons
 */
function digid_verify_qr(array $in): array
{
    $state = (string) ($in['state'] ?? 'absent');
    $typed = $in['typed'] + ['name' => '', 'number' => '', 'expiry' => ''];
    $visible = $in['visible'] ?? [];
    $res = [
        'result' => DIGID_UNVERIFIED, 'auth_status' => 'unverified', 'authenticated' => false, 'state' => $state,
        'method' => 'none', 'issuer' => null, 'issuer_label' => null, 'payload_kind' => null, 'payload_hash' => null,
        'invalid_kind' => null, 'domain_trust' => 'n/a', 'fields' => ['name' => null, 'id_number' => null, 'dob' => null, 'expiry' => null],
        'comparison' => ['rows' => [], 'mismatches' => [], 'compared' => 0], 'qr_expiry' => null,
        'source' => (string) ($in['source'] ?? 'none'), 'reasons' => [], 'notes' => (array) ($in['notes'] ?? []),
    ];
    if ($state === 'absent') {
        $res['reasons'][] = 'No readable QR code was found on the uploaded Digital ID (it may be missing, cropped, or too blurry/damaged to read).';
        return $res;
    }
    if ($state === 'unreadable') {
        $res['reasons'][] = 'A QR code scan was attempted but failed — the code is unreadable or damaged.';
        return $res;
    }

    $payload = digid_sanitize_payload((string) ($in['payload'] ?? ''));
    $cls = digid_classify_payload($payload);
    $res['payload_kind'] = $cls['kind'];
    if ($payload !== '') $res['payload_hash'] = hash_hmac('sha256', 'qr|' . $payload, id_number_salt());
    $fields = ['name' => null, 'id_number' => null, 'dob' => null, 'expiry' => null];
    $authFields = null;   // fields that came from an AUTHENTICATED source

    if ($cls['kind'] === 'empty') {
        $res['result'] = DIGID_INVALID; $res['auth_status'] = 'invalid'; $res['invalid_kind'] = 'malformed';
        $res['reasons'][] = 'The QR code decoded to an empty payload — malformed or damaged.';
        return $res;
    }

    // ---- 1) adapters for issuer-specific formats (if any were registered) ----
    $adapted = null;
    foreach (digid_adapters() as $nm => $fn) {
        try { $adapted = $fn($payload, $cls); } catch (Throwable $e) { error_log('[SafeTrade] digid adapter ' . $nm . ' failed: ' . $e->getMessage()); $adapted = null; }
        if (is_array($adapted)) { $res['method'] = 'adapter:' . $nm; break; }
    }
    if (is_array($adapted)) {
        $res['issuer'] = $adapted['issuer'] ?? null;
        $fields = $adapted['fields'] + $fields;
        if ($adapted['status'] === 'valid') { $res['authenticated'] = true; $res['auth_status'] = 'verified'; $authFields = $fields; }
        elseif ($adapted['status'] === 'invalid') { $res['auth_status'] = 'invalid'; $res['invalid_kind'] = 'signature'; }
        $res['reasons'][] = (string) $adapted['detail'];
    }
    // ---- 2) signed token ----
    elseif ($cls['kind'] === 'jws') {
        $v = digid_jws_verify($payload);
        $res['method'] = 'jws_signature';
        $res['reasons'][] = $v['detail'];
        if ($v['status'] === 'valid') {
            $res['authenticated'] = true; $res['auth_status'] = 'verified'; $res['issuer'] = $v['issuer'];
            $fields = digid_extract_fields(digid_flatten((array) $v['claims']));
            $authFields = $fields;
        } elseif ($v['status'] === 'invalid') {
            $res['auth_status'] = 'invalid'; $res['invalid_kind'] = 'signature'; $res['issuer'] = $v['issuer'];
        } elseif ($v['status'] === 'malformed') {
            $res['auth_status'] = 'invalid'; $res['invalid_kind'] = 'malformed';
        } else {   // unknown_key / unsupported: cannot authenticate; claims are untrusted (and unverifiable) so only used for a mismatch hint
            $res['method'] = 'none';
            $hj = json_decode((string) digid_b64url_decode(explode('.', $payload)[1] ?? ''), true);
            if (is_array($hj)) $fields = digid_extract_fields(digid_flatten($hj));
        }
    }
    // ---- 3) URL ----
    elseif ($cls['kind'] === 'url') {
        $u = $cls['url'];
        $host = strtolower((string) ($u['host'] ?? ''));
        $scheme = strtolower((string) ($u['scheme'] ?? ''));
        $fields = digid_extract_fields($cls['kv']);
        if ($host === '' || $scheme !== 'https' || isset($u['user']) || isset($u['pass'])) {
            $res['domain_trust'] = 'untrusted';
            $res['reasons'][] = 'The QR holds a link that is not a plain https:// address (' . ($scheme !== '' ? $scheme . '://' : 'unparseable') . ') — it is not a verifiable issuer link.';
        } else {
            $iid = digid_issuer_for_host($host);
            if ($iid === null) {
                $res['domain_trust'] = digid_issuers() ? 'untrusted' : 'unknown';
                $res['reasons'][] = 'The QR is just a link to "' . mb_substr($host, 0, 80) . '", which is ' . (digid_issuers()
                    ? 'NOT on the trusted government verification domain list'
                    : 'not checkable (no trusted issuer domains are configured on this server)') . '. A link alone proves nothing.';
            } else {
                $res['domain_trust'] = 'trusted'; $res['issuer'] = $iid;
                $ev = digid_endpoint_verify($iid, $payload, $payload, $in['http'] ?? null);
                $res['method'] = 'official_endpoint';
                $res['reasons'][] = 'Link is on the trusted domain of "' . digid_issuers()[$iid]['label'] . '". ' . $ev['detail'];
                if ($ev['status'] === 'valid') {
                    $res['authenticated'] = true; $res['auth_status'] = 'verified';
                    $fields = $ev['fields'] + $fields; $authFields = $ev['fields'] + ['name' => null, 'id_number' => null, 'dob' => null, 'expiry' => null];
                } elseif ($ev['status'] === 'invalid') {
                    $res['auth_status'] = 'invalid'; $res['invalid_kind'] = 'endpoint';
                } else {
                    $res['method'] = 'none';   // official check was NOT performed
                }
            }
        }
    }
    // ---- 4) plain JSON / key=value / text: unsigned data is never authentic ----
    else {
        $fields = digid_extract_fields($cls['kv']);
        $res['reasons'][] = 'The QR contains ' . ($cls['kind'] === 'text' ? 'plain text' : 'unsigned ' . $cls['kind'] . ' data') . ' with no digital signature, so it could have been generated by anyone.';
    }

    $res['fields'] = $fields;
    if ($authFields !== null && !empty($authFields['expiry'])) $res['qr_expiry'] = $authFields['expiry'];

    // ---- information matching (runs for every payload that yielded fields) ----
    $cmp = digid_compare($fields, $typed, $visible);
    $res['comparison'] = $cmp;

    // ---- overall result (precedence: INVALID > MISMATCH > VERIFIED > UNVERIFIED) ----
    if ($res['auth_status'] === 'invalid') {
        $res['result'] = DIGID_INVALID;
    } elseif ($cmp['mismatches']) {
        $res['result'] = DIGID_MISMATCH;
        $res['reasons'][] = 'QR data does not match: ' . implode(', ', array_map(static fn($m) => str_replace('_', ' ', $m), $cmp['mismatches'])) . '.';
    } elseif ($res['authenticated']) {
        // Authentic data must also be tied to THIS person: the ID number must have been compared and matched.
        $numRow = null;
        foreach ($cmp['rows'] as $r) if ($r['field'] === 'id_number') $numRow = $r;
        $nameRow = null;
        foreach ($cmp['rows'] as $r) if ($r['field'] === 'name') $nameRow = $r;
        $tied   = $numRow !== null && $numRow['typed'] === 'match';
        $nameOk = $nameRow === null || ($nameRow['typed'] === 'match' && $nameRow['visible'] !== 'close');
        if ($tied && $nameOk) {
            $res['result'] = DIGID_VERIFIED;
            $res['reasons'][] = 'The QR is authentic and its ID number' . ($nameRow ? ' and name' : '') . ' match this submission.';
        } else {
            $res['auth_status'] = 'verified';
            $res['reasons'][] = 'The QR is authentic, but it does not contain enough comparable data (ID number and name) to tie it to this person, so it is not treated as VERIFIED.';
        }
    }
    return $res;
}

/* ===================================================================
 * Checks for the existing id_decide() pipeline
 * =================================================================== */

/** @return array[] id_check() rows: qr_detection, qr_authenticity, qr_match */
function digid_checks_from_qr(array $q): array
{
    $c = [];
    $why = implode(' ', $q['reasons']);
    // detection
    if ($q['state'] === 'decoded') {
        $c[] = id_check('qr_detection', 'pass', 'A QR code was found and decoded (' . $q['payload_kind'] . ' payload, source: ' . $q['source'] . '). ' . implode(' ', $q['notes']));
    } elseif ($q['state'] === 'unreadable') {
        $c[] = id_check('qr_detection', 'warn', 'QR code unreadable. ' . $why, 'soft', '', 'medium');
    } else {
        $c[] = id_check('qr_detection', 'warn', 'QR code missing or unreadable. ' . $why . ' ' . implode(' ', $q['notes']), 'soft', '', 'medium');
    }
    if ($q['state'] !== 'decoded') {
        $c[] = id_check('qr_authenticity', 'skip', 'No QR to authenticate — official verification was not possible.');
        $c[] = id_check('qr_match', 'na', 'No QR data to compare with the typed or visible details.');
        return $c;
    }
    // authenticity
    if ($q['auth_status'] === 'verified' && $q['authenticated']) {
        $c[] = id_check('qr_authenticity', 'pass', 'AUTHENTICATED via ' . str_replace('_', ' ', $q['method']) . ($q['issuer'] ? ' (' . (digid_issuers()[$q['issuer']]['label'] ?? $q['issuer']) . ')' : '') . '. ' . $why);
    } elseif ($q['auth_status'] === 'invalid') {
        if (in_array($q['invalid_kind'], ['signature', 'endpoint'], true)) {
            $c[] = id_check('qr_authenticity', 'fail', 'INVALID — ' . $why, 'hard',
                'The QR code on your Digital ID failed the issuer\'s authenticity check. Please upload an unedited Digital ID taken directly from the official app or website, or request a manual review below.', 'high');
        } else {
            $c[] = id_check('qr_authenticity', 'warn', 'INVALID (malformed) — ' . $why, 'soft', '', 'high');
        }
    } else {
        $c[] = id_check('qr_authenticity', 'skip', 'UNVERIFIED — the QR\'s authenticity cannot be confirmed. ' . $why);
    }
    // information matching
    $cmp = $q['comparison'];
    if ($cmp['compared'] === 0) {
        $c[] = id_check('qr_match', 'na', 'The QR payload contains no recognisable name / ID number / date fields to compare.');
    } elseif (!$cmp['mismatches']) {
        $c[] = id_check('qr_match', 'pass', 'QR data agrees with the typed and visible details (' . implode(', ', array_map(static fn($r) => $r['label'], $cmp['rows'])) . ').');
    } else {
        $detail = 'QR data does NOT match: ' . implode(', ', array_map(static fn($m) => str_replace('_', ' ', $m), $cmp['mismatches'])) . ' (QR is ' . ($q['authenticated'] ? 'AUTHENTICATED' : 'unauthenticated') . ').';
        $severe = $q['authenticated'] && (in_array('id_number', $cmp['mismatches'], true) || count($cmp['mismatches']) >= 2);
        if ($severe) {
            $c[] = id_check('qr_match', 'fail', $detail, 'hard',
                'The details inside your Digital ID\'s authenticated QR code do not match what you entered. Please re-check your ID number and name, or request a manual review below.', 'high');
        } else {
            $c[] = id_check('qr_match', 'warn', $detail, 'soft', '', ($q['authenticated'] || in_array('id_number', $cmp['mismatches'], true)) ? 'high' : 'medium');
        }
    }
    return $c;
}

/** Same QR payload already used on another account -> hard reject (same rule as duplicate ID number). */
function digid_check_duplicate_qr(mysqli $conn, int $userId, ?string $payloadHash): array
{
    if ($payloadHash === null) return id_check('qr_duplicate', 'na', 'No QR payload to check for reuse.');
    try {
        $stmt = $conn->prepare('SELECT user_id FROM digital_id_verifications WHERE payload_hash = ? AND user_id <> ? LIMIT 1');
        $stmt->bind_param('si', $payloadHash, $userId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (Throwable $e) {
        return id_check('qr_duplicate', 'skip', 'QR reuse could not be checked (run sql/digital_id_migration.sql).');
    }
    if ($row) {
        return id_check('qr_duplicate', 'fail', 'The same QR code is already attached to account #' . (int) $row['user_id'] . '.', 'hard',
            'This Digital ID (its QR code) is already registered to another SafeTrade account. If you believe this is a mistake, request a manual review below.', 'high');
    }
    return id_check('qr_duplicate', 'pass', 'This QR code is not used by another account.');
}

/** Live photo of the Digital ID inside the official app/site: evidence for the admin, never proof. */
function digid_check_live_presentation(array $live): array
{
    if (empty($live['present'])) {
        return id_check('live_presentation', 'na', 'No live photo of the Digital ID inside the official app/website was supplied.');
    }
    $bits = ['A live photo of the Digital ID shown in its official app/website was supplied.'];
    if (!empty($live['qr_state'])) $bits[] = 'QR in that photo: ' . $live['qr_state'] . '.';
    $bits[] = 'A photo of a screen is NOT proof — an admin should confirm it shows the official app/site UI and the same name, number and photo.';
    return id_check('live_presentation', 'na', implode(' ', $bits));
}

/* ===================================================================
 * Summary shown to admins: WHY is this Digital ID verified / unverified / suspicious / invalid?
 * =================================================================== */

/**
 * @param array[] $checks  every check of the screening
 * @return array{status:string, headline:string, why:string[], not_verified_notice:?string}
 */
function digid_summarize(array $checks, array $qr): array
{
    $by = [];
    foreach ($checks as $c) $by[$c['name']] = $c;
    $hard = [];
    $susp = [];
    $suspNames = ['qr_match', 'authenticity', 'face_match', 'face_duplicate', 'duplicate_image', 'duplicate_number', 'qr_duplicate', 'capture_type', 'name_match', 'ocr_number', 'ocr_expiry', 'expiry_consistency', 'ocr_id_type'];
    foreach ($checks as $c) {
        if ($c['result'] === 'fail' && $c['severity'] === 'hard') $hard[] = $c;
        elseif (in_array($c['result'], ['fail', 'warn'], true) && (in_array($c['name'], $suspNames, true) || ($c['risk'] ?? '') === 'high')) $susp[] = $c;
    }
    $why = [];
    $authPass = ($by['qr_authenticity']['result'] ?? '') === 'pass';
    $matchPass = ($by['qr_match']['result'] ?? '') === 'pass';

    if ($hard) {
        $invalidNames = ['qr_authenticity', 'expiry'];
        $isInvalid = false;
        foreach ($hard as $c) { $why[] = strtoupper(str_replace('_', ' ', $c['name'])) . ': ' . $c['detail']; if (in_array($c['name'], $invalidNames, true)) $isInvalid = true; }
        return ['status' => $isInvalid ? 'invalid' : 'suspicious',
                'headline' => $isInvalid ? 'Invalid Digital ID' : 'Suspicious Digital ID',
                'why' => $why, 'not_verified_notice' => 'This Digital ID is NOT verified.'];
    }
    if ($susp) {
        foreach ($susp as $c) $why[] = strtoupper(str_replace('_', ' ', $c['name'])) . ': ' . $c['detail'];
        return ['status' => 'suspicious', 'headline' => 'Suspicious Digital ID', 'why' => $why, 'not_verified_notice' => 'This Digital ID is NOT verified — resolve the flags above.'];
    }
    $blocking = [];
    foreach ($checks as $c) {
        if (in_array($c['result'], ['skip', 'warn', 'fail'], true) && !in_array($c['name'], ['id_type_policy', 'random_audit', 'qr_detection'], true)) $blocking[] = $c;
    }
    if ($authPass && $matchPass && !$blocking) {
        $why[] = 'The QR code was authenticated by an official method (' . str_replace('_', ' ', $qr['method']) . ') and its data matches the submission.';
        foreach (['face_match' => 'The face on the ID matches the registered face.', 'expiry' => 'The ID has not expired.', 'authenticity' => 'No signs of editing were detected.',
                  'duplicate_number' => 'The ID number is not used by another account.', 'duplicate_image' => 'The image is not reused.'] as $n => $txt) {
            if (($by[$n]['result'] ?? '') === 'pass') $why[] = $txt;
        }
        return ['status' => 'verified', 'headline' => 'Verified Digital ID (official QR check passed)', 'why' => $why, 'not_verified_notice' => null];
    }
    // unverified: say exactly what is missing
    if (($by['qr_detection']['result'] ?? '') !== 'pass') $why[] = 'QR: ' . ($by['qr_detection']['detail'] ?? 'not found');
    if (!$authPass) $why[] = 'QR AUTHENTICITY: ' . ($by['qr_authenticity']['detail'] ?? 'not checked');
    foreach ($blocking as $c) if ($c['name'] !== 'qr_authenticity') $why[] = strtoupper(str_replace('_', ' ', $c['name'])) . ': ' . $c['detail'];
    if (!digid_official_verification_available()) $why[] = 'No official verification method (trusted key / government endpoint) is configured on this server, so no Digital ID can be marked VERIFIED yet.';
    return ['status' => 'unverified', 'headline' => 'Unverified Digital ID', 'why' => $why,
            'not_verified_notice' => 'Passing the image checks does NOT make this Digital ID government-verified. Inspect it before approving.'];
}

/** Compact, PII-minimised record of the QR result for id_screenings.extracted_json (never the raw payload). */
function digid_extracted_record(array $q, array $summary, array $file, array $live, array $forensicNotes): array
{
    $mask = static fn(?string $s): ?string => $s === null || $s === '' ? null : (mb_strlen($s) <= 2 ? '**' : mb_substr($s, 0, 1) . str_repeat('*', max(1, min(8, mb_strlen($s) - 2))) . mb_substr($s, -1));
    return [
        'status'   => $summary['status'], 'headline' => $summary['headline'], 'why' => array_slice($summary['why'], 0, 12),
        'notice'   => $summary['not_verified_notice'],
        'qr' => [
            'state' => $q['state'], 'result' => $q['result'], 'method' => $q['method'], 'issuer' => $q['issuer'],
            'authenticated' => $q['authenticated'], 'payload_kind' => $q['payload_kind'], 'source' => $q['source'], 'domain_trust' => $q['domain_trust'],
            'invalid_kind' => $q['invalid_kind'], 'reasons' => array_slice($q['reasons'], 0, 6), 'notes' => $q['notes'],
            'qr_name_masked' => $mask($q['fields']['name'] ?? null),
            'qr_id_masked'   => $q['fields']['id_number'] ? id_mask_number((string) $q['fields']['id_number']) : null,
            'qr_expiry'      => $q['qr_expiry'], 'qr_dob_present' => !empty($q['fields']['dob']),
            'comparison'     => array_map(static fn(array $r): array => ['field' => $r['field'], 'label' => $r['label'], 'typed' => $r['typed'], 'visible' => $r['visible'], 'note' => $r['note']], $q['comparison']['rows']),
        ],
        'file' => $file, 'live_photo' => ['present' => !empty($live['present']), 'qr_state' => $live['qr_state'] ?? null],
        'forensic_notes' => $forensicNotes,
        'official_verification_configured' => digid_official_verification_available(),
    ];
}

/** Store the audit row (payload HASH only). Never throws. */
function digid_record(mysqli $conn, int $userId, int $govRowId, int $screeningId, string $typeKey, array $q, string $status): void
{
    try {
        $kind = (string) ($q['payload_kind'] ?? '');
        $stmt = $conn->prepare('INSERT INTO digital_id_verifications (user_id, government_id_id, screening_id, id_type, qr_state, qr_result, method, issuer, payload_kind, payload_hash, overall_status)
                                VALUES (?,?,?,?,?,?,?,?,?,?,?)');
        $issuer = (string) ($q['issuer'] ?? '');
        $hash = $q['payload_hash'];
        $stmt->bind_param('iiissssssss', $userId, $govRowId, $screeningId, $typeKey, $q['state'], $q['result'], $q['method'], $issuer, $kind, $hash, $status);
        $stmt->execute();
        $stmt->close();
    } catch (Throwable $e) {
        error_log('[SafeTrade] digital_id_verifications insert skipped: ' . $e->getMessage());
    }
}
