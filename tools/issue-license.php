<?php
/** Owner-only CLI. Never include private keys or this tool in a customer package. */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
$options = getopt('', array('private-key:', 'public-key:', 'output:', 'domains:', 'expires:', 'init'));
foreach (array('private-key', 'public-key', 'output', 'domains') as $required) {
    if (empty($options[$required])) { fwrite(STDERR, "Required: --private-key --public-key --output --domains; optional --init --expires=UNIX_TIMESTAMP\n"); exit(1); }
}
try {
    $private_path = $options['private-key'];
    if (!file_exists($private_path)) {
        if (!array_key_exists('init', $options)) throw new RuntimeException('Private key not found. Use --init only for first issuance.');
        $key = openssl_pkey_new(array('private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 3072));
        if (!$key || !openssl_pkey_export($key, $private)) throw new RuntimeException('RSA key generation failed.');
        $details = openssl_pkey_get_details($key);
        if (file_put_contents($private_path, $private, LOCK_EX) === false) throw new RuntimeException('Private key write failed.');
        chmod($private_path, 0600);
        if (file_put_contents($options['public-key'], $details['key'], LOCK_EX) === false) throw new RuntimeException('Public key write failed.');
    }
    $private = openssl_pkey_get_private(file_get_contents($private_path));
    if (!$private) throw new RuntimeException('Invalid private key.');
    $details = openssl_pkey_get_details($private);
    if (file_put_contents($options['public-key'], $details['key'], LOCK_EX) === false) throw new RuntimeException('Public key write failed.');
    $domains = array_unique(array_map('strtolower', array_map('trim', explode(',', $options['domains']))));
    foreach ($domains as $domain) {
        if (!preg_match('/\A[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?\z/', $domain) || strpos($domain, '.') === false) throw new RuntimeException('Invalid exact domain. Wildcards and URLs are not accepted.');
    }
    $expires = null;
    if (isset($options['expires'])) {
        if (!ctype_digit($options['expires']) || (int) $options['expires'] <= time()) throw new RuntimeException('Expiry must be a future UNIX timestamp.');
        $expires = (int) $options['expires'];
    }
    $payload = array('format_version' => 1, 'issuer' => 'SOCIAL-ZEAL.GR', 'product_id' => 'sz-oktabit-xml', 'license_id' => 'SZ-OKT-' . strtoupper(bin2hex(random_bytes(8))), 'domains' => array_values($domains), 'issued_at' => time(), 'expires_at' => $expires);
    $raw = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if (!openssl_sign($raw, $signature, $private, OPENSSL_ALGO_SHA256)) throw new RuntimeException('Signature failed.');
    $document = array('format' => 'social-zeal-license-v1', 'algorithm' => 'RSA-SHA256', 'payload' => base64_encode($raw), 'signature' => base64_encode($signature));
    if (file_put_contents($options['output'], json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n", LOCK_EX) === false) throw new RuntimeException('License write failed.');
    echo json_encode(array('license_id' => $payload['license_id'], 'domains' => $payload['domains'], 'expires_at' => $expires, 'signature' => 'RSA-3072 / SHA-256', 'private_key_printed' => false), JSON_UNESCAPED_SLASHES) . "\n";
} catch (Throwable $error) { fwrite(STDERR, $error->getMessage() . "\n"); exit(1); }
