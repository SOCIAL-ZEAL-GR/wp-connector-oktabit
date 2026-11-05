<?php
define('ABSPATH', __DIR__ . '/');
require __DIR__ . '/../src/sz-oktabit-xml/license.php';
$count = 0;
function verify_case($condition, $label) { global $count; ++$count; if (!$condition) throw new RuntimeException('FAILED: ' . $label); }
$file = __DIR__ . '/../src/sz-oktabit-xml/license.json';
$base = SZ_Oktabit_License::validate($file, 'onething.gr');
verify_case($base['valid'], 'Licensed root domain');
verify_case(SZ_Oktabit_License::validate($file, 'www.onething.gr')['valid'], 'Licensed www');
verify_case(SZ_Oktabit_License::validate($file, 'ONETHING.GR.')['valid'], 'Host normalized');
foreach (array('other.gr', 'shop.onething.gr', 'onething.gr.evil.example', '127.0.0.1', null) as $host) verify_case(!SZ_Oktabit_License::validate($file, $host)['valid'], 'Unlicensed host rejected');
verify_case(!SZ_Oktabit_License::validate('/does-not-exist', 'onething.gr')['valid'], 'Missing license rejected');
$temp = tempnam(sys_get_temp_dir(), 'sz-license-');
try {
    $document = json_decode(file_get_contents($file), true);
    $payload = json_decode(base64_decode($document['payload']), true);
    $altered = $payload;
    $altered['domains'] = array('attacker.example');
    $document['payload'] = base64_encode(json_encode($altered));
    file_put_contents($temp, json_encode($document));
    verify_case(SZ_Oktabit_License::validate($temp, 'attacker.example')['code'] === 'signature_invalid', 'Payload cannot be changed without signing key');
    foreach (array('', '<php>invalid</php>', str_repeat('x', 16385), json_encode(array('format' => 'social-zeal-license-v1', 'algorithm' => 'none', 'payload' => 'x', 'signature' => 'x'))) as $bad) {
        file_put_contents($temp, $bad);
        verify_case(!SZ_Oktabit_License::validate($temp, 'onething.gr')['valid'], 'Malformed / excessive / unsigned document rejected');
    }
    if (!empty($argv[1])) {
        $private = openssl_pkey_get_private(file_get_contents($argv[1]));
        if (!$private) throw new RuntimeException('Owner signing key unavailable for extra signed cases.');
        $now = time();
        $cases = array(
            array(array('expires_at' => $now - 1), 'expired'),
            array(array('issued_at' => $now + 3600), 'clock'),
            array(array('product_id' => 'other-product'), 'license_scope'),
            array(array('format_version' => 99), 'license_scope'),
            array(array('domains' => array('*.onething.gr')), 'license_scope'),
            array(array('expires_at' => 'never'), 'license_scope'),
            array(array('expires_at' => $now + 3600), 'licensed'),
        );
        foreach ($cases as $case) {
            $raw = json_encode(array_merge($payload, $case[0]));
            openssl_sign($raw, $signature, $private, OPENSSL_ALGO_SHA256);
            file_put_contents($temp, json_encode(array('format' => 'social-zeal-license-v1', 'algorithm' => 'RSA-SHA256', 'payload' => base64_encode($raw), 'signature' => base64_encode($signature))));
            verify_case(SZ_Oktabit_License::validate($temp, 'onething.gr', $now)['code'] === $case[1], 'Signed scope/date case: ' . $case[1]);
        }
    }
} finally { unlink($temp); }
echo 'PASS: ' . $count . " license assertions.\n";
