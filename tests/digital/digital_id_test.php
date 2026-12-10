<?php
declare(strict_types=1);
// Digital ID tests — run against a real MariaDB with the project schema + sql/digital_id_migration.sql:
//   php tests/digital/gen_payloads.php && python3 tests/digital/make_fixtures.py && php tests/digital/digital_id_test.php
putenv('SAFETRADE_DB_NAME=safetrade'); putenv('SAFETRADE_ID_SALT=unit-test-salt');
putenv('SAFETRADE_DIGID_ISSUERS_FILE=' . __DIR__ . '/fixtures/issuers.json');
putenv('SAFETRADE_QR_DECODER=' . __DIR__ . '/qr_decoder_cv2.sh');
require __DIR__ . '/../../config/config.php';
require __DIR__ . '/../../includes/id_screening.php';
$F = __DIR__ . '/fixtures/'; $P = json_decode(file_get_contents($F . 'payloads.json'), true);
$ok = 0; $bad = 0; $log = [];
function t(string $n, bool $c, string $x = ''): void { global $ok, $bad, $log; if ($c) { $ok++; $log[] = "PASS  $n"; } else { $bad++; $log[] = "FAIL  $n  $x"; } }
$conn = db(); foreach (['digital_id_verifications', 'id_screenings', 'government_ids', 'users', 'audit_logs', 'face_verifications', 'inbox_messages'] as $tb) $conn->query("DELETE FROM $tb");
$future = date('Y-m-d', strtotime('+3 years')); $past = date('Y-m-d', strtotime('-1 year'));

/* ---------- formats ---------- */
$fm = id_formats();
foreach (['digital_app' => 'Digital ID (Official Government Application)', 'digital_ephilid' => 'Digital ID (ePhilID)', 'digital_portal' => 'Digital ID (Official Government Website or Portal)'] as $k => $lbl) {
    t("format $k", ($fm[$k]['label'] ?? '') === $lbl && $fm[$k]['strength'] === 'medium' && $fm[$k]['always_admin'] === true && $fm[$k]['has_expiry'] === true && id_format_key_for_label($lbl) === $k);
}
t('physical formats untouched', $fm['passport']['strength'] === 'strong' && $fm['philsys']['always_admin'] === false);

/* ---------- 12. quality gate: tall phone screenshot ---------- */
$dig = $fm['digital_ephilid']; $phy = $fm['drivers_license'];
$g = id_quality_gate($F . 'ephilid_signed_ok.png', $dig); t('S12 1080x2400 (2.22) screenshot accepted as Digital ID', $g['ok'], json_encode($g));
$g = id_quality_gate($F . 'ephilid_signed_ok.png', $phy); t('same file still rejected as a PHYSICAL id (ratio rule unchanged)', !$g['ok'] && str_contains(implode(' ', $g['issues']), 'cropped'), json_encode($g));
$g = id_quality_gate($F . 'ephilid_dark_mode.png', $dig); t('dark-mode screenshot accepted', $g['ok'], json_encode($g));
$g = id_quality_gate($F . 'ephilid_iphone_small_qr.png', $dig); t('iPhone 1170x2532 accepted', $g['ok'], json_encode($g));
$g = id_quality_gate($F . 'ephilid_card_download.jpg', $dig); t('card-shaped download accepted', $g['ok'], json_encode($g));
$g = id_quality_gate($F . 'blurry_whole.png', $dig); t('blurry digital ID still rejected', !$g['ok'] && str_contains(implode(' ', $g['issues']), 'blur'), json_encode($g));
$g = id_quality_gate($F . 'blank.png', $dig); t('blank/white image rejected', !$g['ok'], json_encode($g));
$g = id_quality_gate($F . 'strip_3_3.png', $dig); t('3.3:1 stitched strip rejected as cropped', !$g['ok'] && str_contains(implode(' ', $g['issues']), 'cropped'), json_encode($g));
$g = id_quality_gate($F . 'physical_card.jpg', $phy); t('S10 physical card photo still passes the physical gate', $g['ok'], json_encode($g));

/* ---------- forensics ---------- */
$fz = id_file_forensics($F . 'ephilid_signed_ok.png', $dig); t('digital PNG screenshot: score 0, no screenshot flag', $fz['score'] === 0 && !in_array('screenshot', $fz['flags'], true), json_encode($fz));
$fz = id_file_forensics($F . 'screen_for_physical.png', $phy); t('same PNG as physical ID still penalised (+5 +10 +25)', $fz['score'] >= 40 && in_array('screenshot', $fz['flags'], true), json_encode($fz));
$fz = id_file_forensics($F . 'ephilid_edited_png.png', $dig); t('S7 digital PNG with Photoshop text chunk -> edited flag', in_array('edited', $fz['flags'], true) && $fz['score'] >= 35, json_encode($fz));
$fz = id_file_forensics($F . 'ephilid_edited.jpg', $dig); t('S7 digital JPEG with Photoshop EXIF -> edited flag', in_array('edited', $fz['flags'], true), json_encode($fz));
$c = check_capture_type(['score' => 25, 'reasons' => [], 'flags' => ['screenshot']], ['screen_photo' => true, 'photocopy' => false], $dig); t('capture: screenshot/screen photo not a warning for digital', $c['result'] === 'pass', json_encode($c));
$c = check_capture_type(['score' => 25, 'reasons' => [], 'flags' => ['screenshot']], null, $phy); t('capture: physical still warns', $c['result'] === 'warn');
$a = check_authenticity(['score' => 35, 'reasons' => ['x'], 'flags' => ['edited']], null, $dig); t('authenticity: edited digital -> warn HIGH', $a['check']['result'] === 'warn' && $a['check']['risk'] === 'high', json_encode($a));

/* ---------- QR parsing, signatures ---------- */
$typed = ['name' => 'Juan Dela Cruz', 'number' => '1234567890123456', 'expiry' => ''];
$vq = fn(string $payload, array $typed2 = null, array $vis = [], string $state = 'decoded') => digid_verify_qr(['state' => $state, 'payload' => $payload, 'source' => 'test', 'typed' => $typed2 ?? $typed, 'visible' => $vis]);
$q = $vq($P['signed_ok']); t('S3 valid signed QR + matching data -> VERIFIED', $q['result'] === DIGID_VERIFIED && $q['authenticated'] && $q['method'] === 'jws_signature', json_encode($q['reasons']));
$q = $vq($P['signed_forged']); t('forged signature -> INVALID(signature)', $q['result'] === DIGID_INVALID && $q['invalid_kind'] === 'signature', json_encode($q['reasons']));
$q = $vq($P['signed_tampered']); t('tampered payload -> INVALID', $q['result'] === DIGID_INVALID);
$q = $vq($P['signed_mismatch']); t('S6 authentic QR of someone else -> MISMATCH', $q['result'] === DIGID_MISMATCH && $q['authenticated'] && in_array('id_number', $q['comparison']['mismatches'], true), json_encode($q['comparison']));
$q = $vq($P['plain_url']); t('S5 plain URL never VERIFIED', $q['result'] !== DIGID_VERIFIED && !$q['authenticated'], $q['result']);
$q = $vq($P['plain_text']); t('plain text matching typed data is still UNVERIFIED', $q['result'] === DIGID_UNVERIFIED && !$q['authenticated'], $q['result']);
$q = $vq('https://verify.test-issuer.example/doc?id=1', null, [], 'decoded');
t('trusted-domain link, endpoint unreachable -> UNVERIFIED (not VERIFIED)', $q['result'] === DIGID_UNVERIFIED && $q['domain_trust'] === 'trusted', json_encode($q));
$ep = fn(array $json, int $code = 200) => fn(string $u) => [$code, json_encode($json)];
$q = digid_verify_qr(['state' => 'decoded', 'payload' => 'https://verify.test-issuer.example/doc?id=1', 'typed' => $typed, 'visible' => [], 'http' => $ep(['data' => ['valid' => true, 'name' => 'JUAN DELA CRUZ', 'id' => '1234567890123456']])]);
t('official endpoint says valid + data matches -> VERIFIED', $q['result'] === DIGID_VERIFIED && $q['method'] === 'official_endpoint', json_encode($q['reasons']));
$q = digid_verify_qr(['state' => 'decoded', 'payload' => 'https://verify.test-issuer.example/doc?id=1', 'typed' => $typed, 'visible' => [], 'http' => $ep(['data' => ['valid' => false]])]);
t('official endpoint says invalid -> INVALID(endpoint)', $q['result'] === DIGID_INVALID && $q['invalid_kind'] === 'endpoint');
$q = digid_verify_qr(['state' => 'decoded', 'payload' => 'https://verify.test-issuer.example/doc?id=1', 'typed' => $typed, 'visible' => [], 'http' => $ep([], 503)]);
t('endpoint 503 -> UNVERIFIED (failure never becomes success)', $q['result'] === DIGID_UNVERIFIED);
$q = $vq('https://evil.example/verify.test-issuer.example?id=1'); t('look-alike domain is not trusted', $q['domain_trust'] === 'untrusted' && $q['result'] === DIGID_UNVERIFIED);
$q = $vq('http://verify.test-issuer.example/x'); t('http:// (not https) never trusted', $q['domain_trust'] === 'untrusted');
$q = $vq(''); t('empty payload -> INVALID(malformed)', $q['result'] === DIGID_INVALID && $q['invalid_kind'] === 'malformed');
$q = $vq('', null, [], 'absent'); t('S: QR missing -> UNVERIFIED/absent', $q['result'] === DIGID_UNVERIFIED && $q['state'] === 'absent');
$q = $vq('', null, [], 'unreadable'); t('S4 unreadable QR -> UNVERIFIED/unreadable', $q['result'] === DIGID_UNVERIFIED && $q['state'] === 'unreadable');
$none = base64_encode(json_encode(['alg' => 'none'])); $fake = rtrim(strtr($none, '+/', '-_'), '=') . '.' . rtrim(strtr(base64_encode('{"name":"JUAN DELA CRUZ","id_number":"1234567890123456"}'), '+/', '-_'), '=') . '.';
$q = $vq($fake); t('alg=none token never accepted', !$q['authenticated'] && $q['result'] !== DIGID_VERIFIED);
$q = $vq($P['signed_ok'], ['name' => 'Juan Dela Cruz', 'number' => '1234567890123456', 'expiry' => ''], ['vision' => ['id_number' => '6543210987654321']]);
t('authentic QR contradicts what the image shows (vision) -> MISMATCH', $q['result'] === DIGID_MISMATCH);
$q = $vq($P['signed_ok'], ['name' => 'Juan Dela Cruz', 'number' => '1234567890123456', 'expiry' => ''], ['ocr_text' => 'garbled ocr nothing useful']);
t('noisy OCR (value not found) is inconclusive, not a mismatch', $q['result'] === DIGID_VERIFIED, json_encode($q['comparison']));
$q = $vq($P['signed_ok'], ['name' => 'Pedro Penduko', 'number' => '1234567890123456', 'expiry' => '']); t('authentic QR, typed NAME differs -> MISMATCH', $q['result'] === DIGID_MISMATCH);
t('payload never stored raw: hash only', strlen((string) $vq($P['signed_ok'])['payload_hash']) === 64);
$r = digid_resolve_qr_input([['state' => 'unavailable', 'where' => 'front']], ['status' => 'found', 'payload' => "abc\x00def", 'where' => 'front']);
t('client-only QR is flagged as an unverified claim + control chars stripped', $r['state'] === 'decoded' && $r['payload'] === 'abcdef' && $r['source'] === 'client' && $r['notes'], json_encode($r));
$r = digid_resolve_qr_input([['state' => 'decoded', 'payload' => 'SERVER', 'where' => 'front']], ['status' => 'found', 'payload' => 'CLIENT']);
t('server decode wins over browser payload and the difference is noted', $r['payload'] === 'SERVER' && $r['notes'] !== []);
t('payload is length-capped', strlen(digid_sanitize_payload(str_repeat('A', 99999))) === DIGID_MAX_PAYLOAD);
t('SSRF guard: private/loopback IPs refused', !digid_ip_is_public('127.0.0.1') && !digid_ip_is_public('10.0.0.5') && !digid_ip_is_public('169.254.169.254') && digid_ip_is_public('8.8.8.8'));
t('digid_http_get refuses http://', digid_http_get('http://example.com/') === null && digid_http_get('https://127.0.0.1/') === null);
t('unconfirmed key is not loaded', (function () { $x = digid_normalize_issuers(['a' => ['trusted_domains' => ['a.example'], 'keys' => [['alg' => 'ES256', 'public_key_pem' => 'x']]]]); return !isset($x['a']) || $x['a']['keys'] === []; })());

/* ---------- real image -> server decode (opencv wrapper stands in for zbarimg) and jsQR (node) ---------- */
foreach (['ephilid_signed_ok.png' => 'signed_ok', 'ephilid_plain_url.png' => 'plain_url'] as $img => $key) {
    $d = did_qr_decode_file($F . $img); t("server decode $img", $d['state'] === 'decoded' && $d['payload'] === $P[$key], json_encode($d));
}
$d = did_qr_decode_file($F . 'ephilid_no_qr.png'); t('server decode: no QR -> none', $d['state'] === 'none');
$d = did_qr_decode_file($F . 'ephilid_blurry_qr.png'); t('S4 server decode: blurred QR -> none (unreadable)', $d['state'] === 'none');
putenv('SAFETRADE_QR_DECODER='); $z = did_qr_decode_file($F . 'ephilid_signed_ok.png');
t('zbarimg engine decodes the same image', ($z['engine'] ?? '') === 'zbarimg' && $z['state'] === 'decoded' && $z['payload'] === $P['signed_ok'], json_encode($z));
foreach (['ephilid_dark_mode.png', 'ephilid_iphone_small_qr.png', 'ephilid_signed_ok.png'] as $img) { $z = did_qr_decode_file($F . $img); t("zbarimg decodes $img", $z['state'] === 'decoded' && $z['payload'] === $P['signed_ok'], json_encode($z)); }
putenv('SAFETRADE_QR_DECODER=' . __DIR__ . '/qr_decoder_cv2.sh');

/* ---------- secure upload intake ---------- */
function fake_upload(string $path, string $name = 'x.jpg'): array { $tmp = tempnam(sys_get_temp_dir(), 'up'); copy($path, $tmp); return ['name' => $name, 'type' => 'image/jpeg', 'tmp_name' => $tmp, 'error' => 0, 'size' => filesize($tmp)]; }
$u = fake_upload($F . 'ephilid_signed_ok.png', 'id.jpg'); $p = did_prepare_upload($u, true); t('PNG named .jpg accepted by CONTENT type', $p['ok'] && $p['sniffed'] === 'image/png'); did_cleanup($p);
$tmp = tempnam(sys_get_temp_dir(), 'up'); file_put_contents($tmp, "<?php system(\$_GET['c']); ?>"); $p = did_prepare_upload(['name' => 'evil.jpg', 'type' => 'image/jpeg', 'tmp_name' => $tmp, 'error' => 0, 'size' => 30], true);
t('PHP code renamed .jpg rejected', !$p['ok'], json_encode($p['error']));
$gif = tempnam(sys_get_temp_dir(), 'up'); file_put_contents($gif, "GIF89a" . str_repeat("\0", 50)); $p = did_prepare_upload(['name' => 'a.png', 'type' => 'image/png', 'tmp_name' => $gif, 'error' => 0, 'size' => 56], true); t('GIF renamed .png rejected', !$p['ok']);
$mk = function (string $body): string { $f = tempnam(sys_get_temp_dir(), 'pdf'); file_put_contents($f, $body); return $f; };
$pdfPy = escapeshellarg(__DIR__ . '/make_pdf.py');
$good = $mk(''); shell_exec("python3 $pdfPy " . escapeshellarg($F . 'ephilid_signed_ok.png') . " $good 1");
$p = did_prepare_upload(['name' => 'e.pdf', 'type' => 'application/pdf', 'tmp_name' => $good, 'error' => 0, 'size' => filesize($good)], true);
t('PDF supported on this server (poppler)', did_pdf_supported());
t('S2 valid 1-page PDF accepted and rasterised', $p['ok'] && $p['kind'] === 'pdf' && $p['pages'] === 1 && is_file((string) $p['work_path']), json_encode($p['error']));
if ($p['ok']) { $d = did_qr_decode_file($p['work_path']); t('QR decoded from the rasterised PDF page', $d['state'] === 'decoded' && $d['payload'] === $P['signed_ok'], json_encode($d)); $gq = id_quality_gate($p['work_path'], $dig); t('PDF page passes digital quality gate', $gq['ok'], json_encode($gq)); }
did_cleanup($p);
$p = did_prepare_upload(['name' => 'e.pdf', 'type' => 'application/pdf', 'tmp_name' => $good, 'error' => 0, 'size' => filesize($good)], false); t('PDF refused for NON-digital ID types', !$p['ok']);
$many = $mk(''); shell_exec("python3 $pdfPy " . escapeshellarg($F . 'ephilid_signed_ok.png') . " $many 5"); $p = did_prepare_upload(['name' => 'e.pdf', 'type' => 'application/pdf', 'tmp_name' => $many, 'error' => 0, 'size' => filesize($many)], true); t('5-page PDF rejected (limit ' . DID_PDF_MAX_PAGES . ')', !$p['ok'] && str_contains((string) $p['error'], 'pages'), (string) $p['error']);
$js = $mk(file_get_contents($good) . "\n% /JavaScript (app.alert(1))\n"); $p = did_prepare_upload(['name' => 'e.pdf', 'type' => 'application/pdf', 'tmp_name' => $js, 'error' => 0, 'size' => filesize($js)], true); t('PDF with /JavaScript rejected', !$p['ok']);
$fake = $mk("%PDF-1.4\nnot really a pdf"); $p = did_prepare_upload(['name' => 'e.pdf', 'type' => 'application/pdf', 'tmp_name' => $fake, 'error' => 0, 'size' => filesize($fake)], true); t('corrupt "PDF" rejected', !$p['ok']);
$big = $mk(file_get_contents($good) . str_repeat('A', (DID_PDF_MAX_MB + 1) * 1024 * 1024)); $p = did_prepare_upload(['name' => 'e.pdf', 'type' => 'application/pdf', 'tmp_name' => $big, 'error' => 0, 'size' => filesize($big)], true); t('oversized PDF rejected', !$p['ok']);

/* ---------- end-to-end through the REAL screen_government_id() + DB ---------- */
function mk_user(mysqli $c, string $email, string $first = 'Juan', string $last = 'Dela Cruz', string $role = 'user', string $status = 'pending_verification'): int { $u = uuid_v4(); $h = 'x';
    $s = $c->prepare("INSERT INTO users (uuid,first_name,last_name,email,phone,password_hash,role,status,verification_status) VALUES (?,?,?,?,'0917',?,?,?,'pending')"); $s->bind_param('sssssss', $u, $first, $last, $email, $h, $role, $status); $s->execute(); return (int) $c->insert_id; }
function mk_gov(mysqli $c, int $uid, string $type, string $sha): int { $z = ''; $ph = substr(md5($sha), 0, 16); $s = $c->prepare('INSERT INTO government_ids (user_id,id_type,front_path,back_path,image_hash,image_phash) VALUES (?,?,?,?,?,?)'); $s->bind_param('isssss', $uid, $type, $z, $z, $sha, $ph); $s->execute(); return (int) $c->insert_id; }
$mkAdmin = mk_user($conn, 'adm@t.test', 'Ad', 'Min', 'admin', 'active');
$N = 0;
function scenario(mysqli $c, array $o): array {
    global $N, $future; $N++;
    if (empty($o['keep'])) { $c->query('DELETE FROM digital_id_verifications'); $c->query('UPDATE government_ids SET id_number_hash=NULL, image_hash=NULL, image_phash=NULL'); }
    $uid = mk_user($c, "u$N@t.test");
    $regFace = []; for ($i = 0; $i < 128; $i++) $regFace[] = (mt_rand() / mt_getrandmax() - 0.5) * 0.6; if (!isset($o['noface'])) save_face_embedding($c, $uid, $regFace);
    $idFace = isset($o['noface']) ? ['status' => 'missing', 'descriptor' => null, 'score' => null, 'box_w' => null, 'faces' => 0] : ['status' => 'ok', 'descriptor' => array_map(fn($x) => $x + 0.03, $regFace), 'score' => 0.9, 'box_w' => 160, 'faces' => 1]; $gid = mk_gov($c, $uid, $o['type'] ?? 'Digital ID (ePhilID)', 'sha' . $N . bin2hex(random_bytes(3)));
    $qrIn = $o['qr'] ?? ['state' => 'absent', 'payload' => '', 'source' => 'none', 'notes' => []];
    $vision = ['id_type' => 'philsys', 'surname' => 'DELA CRUZ', 'given_names' => 'JUAN', 'full_name' => null, 'id_number' => $o['vision_no'] ?? '1234567890123456', 'date_of_birth' => '1990-01-01', 'expiry_date' => $o['vision_exp'] ?? $future,
               'mrz_lines' => [], 'screen_photo' => false, 'photocopy' => false, 'tampering' => $o['tampering'] ?? [], 'risk' => $o['risk'] ?? 5, 'notes' => null];
    $ctx = ['declared' => ['id_number' => $o['number'] ?? '1234-5678-9012-3456', 'expiry' => $o['expiry'] ?? ''], 'attempt_no' => 1, 'registered_name' => $o['name'] ?? 'Juan Dela Cruz',
            'forensics' => $o['forensics'] ?? ['score' => 0, 'reasons' => [], 'flags' => []], 'qr' => $qrIn, 'live' => $o['live'] ?? ['present' => false], 'file' => ['source_format' => 'image', 'pages' => 1],
            'id_face' => $idFace, 'phase2' => ['provider' => 'vision', 'text' => $o['ocr_text'] ?? null, 'errors' => [], 'vision' => $vision], 'audit_roll' => 0.99];
    $r = screen_government_id($c, $uid, $gid, $ctx);
    $row = $c->query("SELECT extracted_json, checks_json FROM id_screenings WHERE id=" . (int) $r['screening_id'])->fetch_assoc();
    $r['ex'] = json_decode((string) $row['extracted_json'], true); $r['checks'] = json_decode((string) $row['checks_json'], true); $r['uid'] = $uid;
    $r['status'] = $c->query("SELECT status, verification_status FROM users WHERE id=$uid")->fetch_assoc();
    return $r;
}
$dec = fn(string $p) => ['state' => 'decoded', 'payload' => $p, 'source' => 'server:front', 'notes' => []];
$by = fn(array $r, string $n) => (function () use ($r, $n) { foreach ($r['checks'] as $c) if ($c['name'] === $n) return $c; return null; })();

$r = scenario($conn, ['qr' => $dec($P['signed_ok']), 'vision_exp' => json_decode(base64_decode(strtr(explode('.', $P['signed_ok'])[1], '-_', '+/')), true)['expiry']]);
t('S1/S3 verified QR + all checks: outcome ADMIN (always_admin) but status VERIFIED with reasons', $r['outcome'] === 'admin' && $r['ex']['digital']['status'] === 'verified' && str_contains(implode(' ', $r['reasons']), 'always reviewed'), json_encode([$r['outcome'], $r['reasons'], $r['ex']['digital']['status'] ?? null]));
t('...user is NOT auto-approved', $r['status']['verification_status'] !== 'approved');
t('...extracted_json holds no raw payload / full name', !str_contains(json_encode($r['ex']['digital']), 'JUAN DELA CRUZ') && !str_contains(json_encode($r['ex']['digital']), '1234567890123456') && !str_contains(json_encode($r['ex']), $P['signed_ok']), '');
t('...audit row written with hash only', (int) $conn->query("SELECT COUNT(*) FROM digital_id_verifications WHERE user_id={$r['uid']} AND qr_result='VERIFIED' AND LENGTH(payload_hash)=64")->fetch_row()[0] === 1);
$r = scenario($conn, ['qr' => $dec($P['signed_ok']), 'keep' => true]);
t('S: same signed QR on a 2nd account -> hard reject (QR reuse)', $r['outcome'] === 'reject' && $by($r, 'qr_duplicate')['result'] === 'fail', json_encode($r['reasons']));
$r = scenario($conn, ['qr' => $dec($P['plain_url'])]); t('S5 unverifiable QR -> admin, status UNVERIFIED', $r['outcome'] === 'admin' && $r['ex']['digital']['status'] === 'unverified', json_encode($r['ex']['digital'] ?? null));
$r = scenario($conn, []); t('QR missing -> admin, status UNVERIFIED', $r['outcome'] === 'admin' && $r['ex']['digital']['status'] === 'unverified' && $by($r, 'qr_detection')['result'] === 'warn');
$r = scenario($conn, ['qr' => ['state' => 'unreadable', 'payload' => '', 'source' => 'none', 'notes' => []]]); t('S4 unreadable QR -> admin', $r['outcome'] === 'admin');
$r = scenario($conn, ['qr' => $dec($P['signed_mismatch'])]); t('S6 authentic QR with someone else\'s data -> REJECT', $r['outcome'] === 'reject' && $by($r, 'qr_match')['result'] === 'fail', json_encode($r['reasons']));
$r = scenario($conn, ['qr' => $dec('name=JUAN DELA CRUZ|id_number=1234567890123456'), 'number' => '1111-2222-3333-4444', 'vision_no' => '1111222233334444']); t('S6b unsigned QR disagrees with typed data -> admin HIGH (not reject)', $r['outcome'] === 'admin' && $r['risk_level'] === 'high' && $r['ex']['digital']['status'] === 'suspicious', json_encode([$r['outcome'], $r['risk_level']]));
$r = scenario($conn, ['qr' => $dec($P['signed_forged'])]); t('forged signature -> REJECT, status INVALID', $r['outcome'] === 'reject' && $r['ex']['digital']['status'] === 'invalid', json_encode($r['reasons']));
$r = scenario($conn, ['qr' => $dec($P['signed_expired'])]); t('S8 authenticated QR says expired -> REJECT', $r['outcome'] === 'reject' && $by($r, 'expiry')['result'] === 'fail', json_encode($r['reasons']));
$r = scenario($conn, ['expiry' => $past]); t('S8b typed expiry in the past -> REJECT', $r['outcome'] === 'reject');
$r = scenario($conn, ['qr' => $dec($P['signed_ok']), 'forensics' => ['score' => 35, 'reasons' => ['editing program'], 'flags' => ['edited']]]);
t('S7 edited digital ID (Photoshop metadata) -> admin HIGH, status SUSPICIOUS, never VERIFIED', $r['outcome'] === 'admin' && $r['risk_level'] === 'high' && $r['ex']['digital']['status'] === 'suspicious', json_encode([$r['outcome'], $r['risk_level'], $r['ex']['digital']['status'] ?? null]));
$r = scenario($conn, ['tampering' => ['name font differs from other text', 'pasted box over number'], 'risk' => 80]); t('S7b vision sees tampering -> admin HIGH / suspicious', $r['outcome'] === 'admin' && $r['risk_level'] === 'high' && $r['ex']['digital']['status'] === 'suspicious');
$r = scenario($conn, ['forensics' => ['score' => 0, 'reasons' => [], 'flags' => []]]); t('S1 ePhilID screenshot w/o QR: NOT flagged as fake for being a screenshot (authenticity pass)', $by($r, 'authenticity')['result'] === 'pass' && $by($r, 'capture_type')['result'] === 'pass', json_encode($r['checks']));
// S9 duplicates
$a = scenario($conn, ['number' => '5555-6666-7777-8888', 'vision_no' => '5555666677778888']); $b = scenario($conn, ['number' => '5555-6666-7777-8888', 'vision_no' => '5555666677778888', 'keep' => true]);
t('S9 duplicate Digital ID number -> REJECT', $b['outcome'] === 'reject' && $by($b, 'duplicate_number')['result'] === 'fail', json_encode($b['reasons']));
$uPhys = mk_user($conn, 'phys@t.test'); $gPhys = mk_gov($conn, $uPhys, 'PhilSys ID', 'physsha'); $hk = id_number_hash('philsys', '5555666677778888'); $conn->query("UPDATE government_ids SET id_number_hash='$hk' WHERE id=$gPhys");
$c3 = scenario($conn, ['number' => '5555-6666-7777-8888', 'vision_no' => '5555666677778888', 'keep' => true]); t('S9b ePhilID number already used by a PHYSICAL PhilSys ID -> REJECT', $c3['outcome'] === 'reject');
// ID type consistency
$r = scenario($conn, ['type' => 'Digital ID (Official Government Application)', 'number' => 'N01-12-345678', 'vision_no' => 'N0112345678']); t('generic digital app type works (no fixed number format)', in_array($r['outcome'], ['admin'], true), json_encode($r['reasons']));
// auto-pass only when everything is configured: simulate with face match + autopass on
$r = scenario($conn, ['qr' => $dec($P['signed_ok']), 'ocr_text' => 'JUAN DELA CRUZ 1234 5678 9012 3456']); // fresh QR hash? signed_ok already used above -> reuse expected
t('autopass impossible by default (reuse or always_admin)', $r['outcome'] !== 'pass');
$fmtOpen = $fm['digital_ephilid']; $fmtOpen['always_admin'] = false;
$ck = [id_check('qr_authenticity', 'pass', ''), id_check('qr_match', 'pass', ''), id_check('face_match', 'pass', ''), id_check('authenticity', 'pass', ''), id_check('name_match', 'pass', ''), id_check('ocr_number', 'pass', ''), id_check('duplicate_number', 'pass', ''), id_check('duplicate_image', 'pass', ''), id_check('expiry', 'na', ''), id_check('ocr_expiry', 'na', '')];
t('id_decide_digital: all checks pass but always_admin -> admin', id_decide($ck, $fm['digital_ephilid'])['outcome'] === 'admin');
t('id_decide_digital: all pass, always_admin lifted, official verification configured -> pass (eligible)', id_decide($ck, $fmtOpen)['outcome'] === 'pass');
$ck2 = $ck; $ck2[0] = id_check('qr_authenticity', 'skip', 'unverified'); t('id_decide_digital: QR only decoded (unverified) can never pass', id_decide($ck2, $fmtOpen)['outcome'] === 'admin');
$ck3 = $ck; $ck3[5] = id_check('ocr_number', 'skip', ''); t('id_decide_digital: OCR missing -> admin', id_decide($ck3, $fmtOpen)['outcome'] === 'admin');
digid_issuers([], true); t('no issuers configured -> official verification unavailable -> never autopass', !digid_official_verification_available() && id_decide($ck, $fmtOpen)['outcome'] === 'admin');
digid_issuers(json_decode(file_get_contents($F . 'issuers.json'), true)['issuers']);
$q = $vq($P['signed_ok']); t('(sanity) config restored', $q['result'] === DIGID_VERIFIED);

/* ---------- regression: physical + passport paths ---------- */
$uP = mk_user($conn, 'pp@t.test'); $gP = mk_gov($conn, $uP, 'Passport', 'ppsha');
function mrz(string $doc): array { $exp = date('ymd', strtotime('+4 years')); $dob = '900101'; $d = str_pad($doc, 9, '<'); $l1 = str_pad('P<PHLDELACRUZ<<JUAN', 44, '<');
  $l2 = $d . id_mrz_check_digit($d) . 'PHL' . $dob . id_mrz_check_digit($dob) . 'M' . $exp . id_mrz_check_digit($exp) . str_repeat('<', 14) . '<'; $l2 .= id_mrz_check_digit(substr($l2, 0, 10) . substr($l2, 13, 7) . substr($l2, 21, 22)); return [$l1, $l2]; }
$r = screen_government_id($conn, $uP, $gP, ['declared' => ['id_number' => 'P1234567A', 'expiry' => date('Y-m-d', strtotime('+4 years')), 'mrz' => mrz('P1234567A')], 'attempt_no' => 1, 'registered_name' => 'Juan Dela Cruz', 'forensics' => ['score' => 5, 'reasons' => [], 'flags' => []], 'audit_roll' => 0.99]);
t('S11 passport with valid MRZ unaffected (not rejected; format/MRZ checks run)', $r['outcome'] !== 'reject', json_encode($r['reasons']));
$checkNames = array_column(json_decode((string) $conn->query("SELECT checks_json FROM id_screenings WHERE id=" . (int) $r['screening_id'])->fetch_row()[0], true), 'name');
t('S11 passport: mrz check still runs, no digital checks added', in_array('passport_mrz', $checkNames, true) && !in_array('qr_detection', $checkNames, true), json_encode($checkNames));
$uL = mk_user($conn, 'dl@t.test'); $gL = mk_gov($conn, $uL, "Driver's License", 'dlsha');
$r = screen_government_id($conn, $uL, $gL, ['declared' => ['id_number' => 'N01-12-345678', 'expiry' => date('Y-m-d', strtotime('+3 years'))], 'attempt_no' => 1, 'registered_name' => 'Juan Dela Cruz', 'forensics' => id_file_forensics($F . 'physical_card.jpg', $fm['drivers_license']), 'audit_roll' => 0.99]);
t('S10 physical license: decision pipeline unchanged (admin/pass, never digital rules)', in_array($r['outcome'], ['pass', 'admin'], true));
t('S10 physical forensics for a camera JPEG: no penalty', id_file_forensics($F . 'physical_card.jpg', $fm['drivers_license'])['score'] === 0);

echo implode("\n", $log), "\n\nPASS: $ok   FAIL: $bad\n";
exit($bad ? 1 : 0);
