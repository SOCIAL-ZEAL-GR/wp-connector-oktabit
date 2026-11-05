<?php
/** Private master verifier. Encode together with the critical runtime for customer distribution. */
defined('ABSPATH') || exit;

final class SZ_Oktabit_License {
    const PUBLIC_KEY = <<<'PEM'
-----BEGIN PUBLIC KEY-----
MIIBojANBgkqhkiG9w0BAQEFAAOCAY8AMIIBigKCAYEAnyTcSSqthNZOscvEXFEx
bkiZaRyufnTKXPJYZbkJK5vFH272A00Wcedm6whlis2Tp39c051Bu4anqTBq37Z6
AlKPnv4kahpP+VHiCTQlNZBRIU0+60pcnQqDeU1EJgB4Fclgw6EADaKkWQXjgeYE
LtFMSvJHUjTXMH5A39OK05JL38DT+IE5YUiM9BAGcoprElNQuqpcmxnm1veUGywr
y5BvCdlq1r34b1GNhROV0vF69tpYXy3Pv8yKWNlaVQr3HnZY1qo9LvTQCJ304V4Q
SSAqakf0lwy+pxKCmnWjS6g9fhrpCJPwc4/VYjLhyZydpr56dZxZ0I/UvClSGQ97
50DxvpuZ9IeOrGOOEMHDOkqsSV08ZkXUcPg1546ggq/ilwB+op3AIaTYys9LAlLQ
l40CEwFPB+ioyKtCcpqxOudQNg2LWu6iXrk8Wgq/EMMezESVAYkftMZi0JNAaSdb
f5xPv1t2qoGUabzgXALVICwkaU6Y9MoTXoK8t8lsDJcdAgMBAAE=
-----END PUBLIC KEY-----
PEM;

    private static function fail($code, $message) {
        return array('valid' => false, 'code' => $code, 'message' => $message, 'license' => null);
    }

    public static function validate($path, $host, $now = null) {
        if (!function_exists('openssl_verify')) return self::fail('openssl_missing', 'Απαιτείται η επέκταση PHP OpenSSL για τον έλεγχο άδειας.');
        if (!is_readable($path) || !is_file($path)) return self::fail('license_missing', 'Λείπει το αρχείο άδειας license.json. Επικοινωνήστε με τη Social-Zeal.');
        $bytes = file_get_contents($path, false, null, 0, 16385);
        if ($bytes === false || strlen($bytes) > 16384) return self::fail('license_invalid', 'Το αρχείο άδειας δεν έχει έγκυρη μορφή.');
        $document = json_decode($bytes, true);
        if (!is_array($document) || ($document['format'] ?? '') !== 'social-zeal-license-v1' || ($document['algorithm'] ?? '') !== 'RSA-SHA256'
            || !isset($document['payload'], $document['signature']) || !is_string($document['payload']) || !is_string($document['signature'])) {
            return self::fail('license_invalid', 'Το αρχείο άδειας δεν έχει έγκυρη μορφή.');
        }
        $payload_raw = base64_decode($document['payload'], true);
        $signature = base64_decode($document['signature'], true);
        if ($payload_raw === false || $signature === false || openssl_verify($payload_raw, $signature, self::PUBLIC_KEY, OPENSSL_ALGO_SHA256) !== 1) {
            return self::fail('signature_invalid', 'Η ψηφιακή υπογραφή της άδειας δεν είναι έγκυρη.');
        }
        $payload = json_decode($payload_raw, true);
        if (!is_array($payload) || ($payload['format_version'] ?? null) !== 1 || ($payload['product_id'] ?? '') !== 'sz-oktabit-xml'
            || ($payload['issuer'] ?? '') !== 'SOCIAL-ZEAL.GR' || !isset($payload['license_id'], $payload['domains'], $payload['issued_at'])
            || !is_string($payload['license_id']) || !is_array($payload['domains']) || !$payload['domains'] || !is_int($payload['issued_at'])
            || !array_key_exists('expires_at', $payload) || ($payload['expires_at'] !== null && !is_int($payload['expires_at']))) {
            return self::fail('license_scope', 'Η άδεια δεν αντιστοιχεί σε αυτό το προϊόν ή έχει μη έγκυρα στοιχεία.');
        }
        $now = $now === null ? time() : (int) $now;
        if ($payload['issued_at'] > $now + 300) return self::fail('clock', 'Η ημερομηνία του server προηγείται της έκδοσης της άδειας. Ελέγξτε το ρολόι του server.');
        if ($payload['expires_at'] !== null && $payload['expires_at'] <= $now) return self::fail('expired', 'Η άδεια της γέφυρας έχει λήξει.');
        if (!is_string($host)) return self::fail('domain_mismatch', 'Δεν αναγνωρίστηκε έγκυρο domain εγκατάστασης.');
        $host = strtolower(rtrim(trim($host), '.'));
        $allowed = array();
        foreach ($payload['domains'] as $domain) {
            if (!is_string($domain) || !preg_match('/\A[a-z0-9][a-z0-9.-]*[a-z0-9]\z/', $domain)) return self::fail('license_scope', 'Η άδεια περιέχει μη έγκυρο domain.');
            $allowed[] = $domain;
        }
        if (!in_array($host, $allowed, true)) return self::fail('domain_mismatch', 'Η άδεια της γέφυρας δεν ισχύει για αυτό το domain. Επικοινωνήστε με τη Social-Zeal.');
        return array('valid' => true, 'code' => 'licensed', 'message' => 'Έγκυρη υπογεγραμμένη άδεια για ' . $host . '.', 'license' => $payload);
    }

    public static function current() {
        $host = wp_parse_url(home_url('/'), PHP_URL_HOST);
        $result = self::validate(__DIR__ . '/license.json', $host);
        if (!$result['valid']) return $result;
        if (PHP_SAPI !== 'cli' && !empty($_SERVER['HTTP_HOST']) && is_string($_SERVER['HTTP_HOST'])) {
            $request_host = wp_parse_url('https://' . $_SERVER['HTTP_HOST'], PHP_URL_HOST);
            $request_result = self::validate(__DIR__ . '/license.json', $request_host);
            if (!$request_result['valid']) return $request_result;
        }
        return $result;
    }

    public static function notice($message) {
        add_action('admin_notices', static function () use ($message) {
            if (current_user_can('manage_options')) echo '<div class="notice notice-error"><p><strong>Social-Zeal Oktabit XML:</strong> ' . esc_html($message) . '</p></div>';
        });
    }
}
