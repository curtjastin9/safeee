<?php
// Generates test-only keys, signed QR payloads and an issuer config into fixtures/. NOTHING here is a real government key.
declare(strict_types=1);
$dir = __DIR__ . '/fixtures'; @mkdir($dir, 0777, true);
$b = fn(string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
$k = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
$pem = openssl_pkey_get_details($k)['key'];
$sign = function (array $claims, $key, string $kid = 'test-key-1') use ($b): string {
    $h = $b(json_encode(['alg' => 'ES256', 'kid' => $kid])); $p = $b(json_encode($claims));
    openssl_sign("$h.$p", $der, $key, OPENSSL_ALGO_SHA256);
    // DER -> raw r||s
    $off = 4; $rl = ord($der[3]); $r = ltrim(substr($der, $off, $rl), "\x00"); $off += $rl + 2; $sl = ord($der[$off - 1]); $s = ltrim(substr($der, $off, $sl), "\x00");
    return "$h.$p." . $b(str_pad($r, 32, "\x00", STR_PAD_LEFT) . str_pad($s, 32, "\x00", STR_PAD_LEFT));
};
$good = ['iss' => 'test-issuer', 'name' => 'JUAN DELA CRUZ', 'id_number' => '1234567890123456', 'dob' => '1990-01-01', 'expiry' => date('Y-m-d', strtotime('+3 years'))];
$tok = $sign($good, $k);
$other = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
$payloads = [
  'signed_ok'       => $tok,
  'signed_mismatch' => $sign(['name' => 'MARIA SANTOS', 'id_number' => '9999888877776666', 'dob' => '1985-05-05'] + $good, $k),
  'signed_forged'   => $sign($good, $other),
  'signed_tampered' => (function () use ($tok, $b) { [$h, $p, $s] = explode('.', $tok); $c = json_decode(base64_decode(strtr($p, '-_', '+/')), true); $c['name'] = 'JUAN DELA CRUZ JR'; return "$h." . $b(json_encode($c)) . ".$s"; })(),
  'signed_expired'  => $sign(['expiry' => date('Y-m-d', strtotime('-1 year'))] + $good, $k),
  'plain_url'       => 'https://example.com/verify?id=1234567890123456',
  'plain_text'      => 'JUAN DELA CRUZ 1234567890123456',
];
file_put_contents("$dir/payloads.json", json_encode($payloads, JSON_PRETTY_PRINT));
file_put_contents("$dir/issuers.json", json_encode(['issuers' => ['test-issuer' => [
  'label' => 'TEST ISSUER (unit tests only)', 'trusted_domains' => ['verify.test-issuer.example'],
  'iss_values' => ['test-issuer'],
  'keys' => [['kid' => 'test-key-1', 'alg' => 'ES256', 'public_key_pem' => $pem, 'confirmed_by' => 'unit-test fixture']],
  'endpoint' => ['mode' => 'qr_url', 'valid_path' => 'data.valid', 'valid_values' => [true], 'invalid_values' => [false],
                 'fields' => ['name' => 'data.name', 'id_number' => 'data.id', 'expiry' => 'data.expiry'], 'confirmed_by' => 'unit-test fixture'],
]]], JSON_PRETTY_PRINT));
echo "ok\n";
