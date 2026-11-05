<?php
/** Focused integration harness: real plugin code; simulated WordPress HTTP/options/database adapters. */
define('ABSPATH', __DIR__ . '/');
define('ARRAY_A', 'ARRAY_A');
define('DAY_IN_SECONDS', 86400);
class WP_Error {
    private $code;
    private $message;
    public function __construct($code, $message) { $this->code = $code; $this->message = $message; }
    public function get_error_message() { return $this->message; }
    public function get_error_code() { return $this->code; }
}
function is_wp_error($v) { return $v instanceof WP_Error; }
function wp_json_encode($v, $flags = 0) { return json_encode($v, $flags); }
function home_url($path = '') { return ($GLOBALS['test_site'] ?? 'https://onething.gr') . $path; }
function wp_parse_url($url, $component = -1) { return parse_url($url, $component); }
function wp_parse_args($a, $b) { return array_merge($b, $a); }
function add_filter(...$args) {}
function add_action(...$args) {}
function register_activation_hook(...$args) {}
function register_deactivation_hook(...$args) {}
function plugin_basename($p) { return basename($p); }
function wp_cache_delete(...$args) {}
function wp_generate_uuid4() { return bin2hex(random_bytes(16)); }
function maybe_serialize($v) { return serialize($v); }
$test_uploads = sys_get_temp_dir() . '/sz-uploads-' . bin2hex(random_bytes(8));
mkdir($test_uploads, 0700);
register_shutdown_function(static function () use ($test_uploads) {
    if (!is_dir($test_uploads)) return;
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($test_uploads, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($iterator as $file) { if ($file->isDir()) rmdir($file->getPathname()); else unlink($file->getPathname()); }
    rmdir($test_uploads);
});
function wp_upload_dir($time = null, $create = true) { return array('basedir' => $GLOBALS['test_uploads'], 'baseurl' => 'https://onething.gr/wp-content/uploads', 'error' => !empty($GLOBALS['test_uploads_error']) ? 'simulated upload error' : false); }
function wp_mkdir_p($path) { return is_dir($path) || mkdir($path, 0755, true); }

$options = array();
function get_option($key, $default = false) { global $options; return isset($options[$key]) ? $options[$key] : $default; }
function add_option($key, $value, ...$unused) { global $options; if (isset($options[$key])) return false; $options[$key] = $value; return true; }
function update_option($key, $value, ...$unused) { global $options; $options[$key] = $value; return true; }
$temps = array();
function wp_tempnam($name) { global $temps; $p = tempnam(sys_get_temp_dir(), 'sz-test-'); $temps[] = $p; return $p; }
function wp_delete_file($path) { unlink($path); }
$http = array('status' => 200, 'body' => '');
$http_calls = 0;
function wp_safe_remote_get($url, $args) {
    global $http, $http_calls;
    ++$http_calls;
    check($url === SZ_Oktabit_XML::ENDPOINT, 'HTTP destination fixed to supplier');
    check($args['redirection'] === 0 && $args['sslverify'] === true, 'No redirects; TLS verification enabled');
    check($args['headers']['Authorization'] === 'Token test-key-1234567890', 'Token sent in header only');
    if (isset($http['error'])) return new WP_Error('network', 'simulated failure');
    file_put_contents($args['filename'], $http['body']);
    return array('response' => array('code' => $http['status']));
}
function wp_remote_retrieve_response_code($r) { return $r['response']['code']; }
class TestDB {
    public $prefix = 'wp_';
    public $options = 'wp_options';
    public $last_error = '';
    public $feed = null;
    public $logs = array();
    public $fail_save = false;
    private $prepared = array();
    public function prepare($sql, ...$args) { $id = count($this->prepared); $this->prepared[$id] = array($sql, $args); return '@prepared:' . $id; }
    public function get_row($sql, $format) {
        if (strpos($sql, 'SELECT COUNT(*) AS total') === 0) {
            $stats = array('total' => count($this->logs), 'successful' => 0, 'failed' => 0, 'skipped' => 0);
            foreach ($this->logs as $row) {
                if (in_array($row['status'], array('success', 'initial'), true)) ++$stats['successful'];
                if ($row['status'] === 'error') ++$stats['failed'];
                if ($row['status'] === 'skipped') ++$stats['skipped'];
            }
            return $stats;
        }
        if (strpos($sql, 'SELECT status, message') === 0) return $this->logs ? end($this->logs) : null;
        if (strpos($sql, 'SELECT product_count, created_at') === 0 && strpos($sql, 'OCTET_LENGTH') === false) return $this->feed;
        if (strpos($sql, 'OCTET_LENGTH') !== false) return $this->feed ? array_merge($this->feed, array('bytes' => strlen($this->feed['xml']))) : null;
        return $this->feed ? array('fingerprints' => $this->feed['fingerprints'], 'product_count' => $this->feed['product_count']) : null;
    }
    public function get_results($sql, $format) {
        list($query, $args) = $this->prepared[(int) substr($sql, 10)];
        return array_slice(array_reverse($this->logs), $args[1], $args[0]);
    }
    public function get_var($sql) { return null; }
    public function insert($table, $row) { $this->logs[] = $row; return 1; }
    public function query($sql) {
        global $options;
        list($query, $args) = $this->prepared[(int) substr($sql, 10)];
        if (strpos($query, 'INSERT INTO') === 0) {
            if ($this->fail_save) return false;
            $this->feed = array('xml' => $args[0], 'fingerprints' => $args[1], 'product_count' => $args[2], 'created_at' => $args[3], 'sha256' => $args[4]);
            return 1;
        }
        if (strpos($query, 'option_value =') !== false) {
            if (isset($options[$args[0]]) && serialize($options[$args[0]]) === $args[1]) unset($options[$args[0]]);
        }
        return 1;
    }
}
$wpdb = new TestDB();
$checks = 0;
function check($condition, $label) {
    global $checks;
    ++$checks;
    if (!$condition) throw new RuntimeException('FAILED: ' . $label);
}
require __DIR__ . '/../src/sz-oktabit-xml/sz-oktabit-xml.php';
function fixture($entries) {
    $xml = '<?xml version="1.0"?><root>';
    foreach ($entries as $code => $price) $xml .= '<item type="dict"><product_code>' . $code . '</product_code><timi_xontrikis>' . $price . '</timi_xontrikis><brand>ASUS</brand></item>';
    return $xml . '</root>';
}
$a = fixture(array('A' => 10, 'B' => 20));
$parsed = SZ_Oktabit_Catalog::parse($a);
check(!is_wp_error($parsed) && $parsed['count'] === 2, 'Valid XML parsed');
check(is_wp_error(SZ_Oktabit_Catalog::parse('<html>error</html>')), 'HTML response rejected');
check(is_wp_error(SZ_Oktabit_Catalog::parse('<root/>')), 'Empty feed rejected');
check(is_wp_error(SZ_Oktabit_Catalog::parse('<root><item><brand>A</brand></item></root>')), 'Missing product code rejected');
check(is_wp_error(SZ_Oktabit_Catalog::parse('<root><item><product_code>A</product_code></item><item><product_code>A</product_code></item></root>')), 'Duplicate product code rejected');
check(is_wp_error(SZ_Oktabit_Catalog::parse('<!DOCTYPE root [<!ENTITY x SYSTEM "file:///etc/passwd">]><root/>')), 'DTD/entity rejected');
$reordered = SZ_Oktabit_Catalog::parse(fixture(array('B' => 20, 'A' => 10)));
check($parsed['index'] === $reordered['index'], 'Product order does not affect fingerprints');
$field_order = SZ_Oktabit_Catalog::parse('<root><item type="dict"><brand>ASUS</brand><timi_xontrikis>10</timi_xontrikis><product_code>A</product_code></item><item type="dict"><brand>ASUS</brand><timi_xontrikis>20</timi_xontrikis><product_code>B</product_code></item></root>');
check($parsed['index'] === $field_order['index'], 'Field order does not affect fingerprints');
$changed = SZ_Oktabit_Catalog::parse(fixture(array('A' => 11, 'C' => 30)));
$diff = SZ_Oktabit_Catalog::diff($parsed['index'], $changed['index']);
check($diff['added'] === 1 && $diff['removed'] === 1 && $diff['changed'] === 1, 'Addition / removal / price change counted');
$initial = SZ_Oktabit_Catalog::diff(array(), $parsed['index'], true);
check($initial['added'] === null && $initial['initial'], 'First snapshot is baseline');
update_option(SZ_Oktabit_XML::OPTION, array('api_key' => 'test-key-1234567890'));
$http['body'] = $a;
$result = SZ_Oktabit_XML::refresh();
check(!is_wp_error($result) && $result['total'] === 2, 'Refresh stores baseline');
check(SZ_Oktabit_Files::current_xml() === $a, 'XML bytes stored without transformation');
check(end($wpdb->logs)['status'] === 'initial', 'Initial run logged');
check(!get_option(SZ_Oktabit_XML::LOCK), 'Run releases lock');
$http['body'] = fixture(array('A' => 11, 'C' => 30));
$result = SZ_Oktabit_XML::refresh();
check($result['diff']['changed'] === 1 && $result['diff']['removed'] === 1, 'Refresh computes differences against last success');
$saved = SZ_Oktabit_Files::current_xml();
$http['body'] = '<root><broken>';
check(is_wp_error(SZ_Oktabit_XML::refresh()), 'Malformed XML fails refresh');
check(SZ_Oktabit_Files::current_xml() === $saved, 'Malformed XML preserves previous snapshot');
$http = array('status' => 403, 'body' => 'Forbidden');
check(is_wp_error(SZ_Oktabit_XML::refresh()), 'HTTP 403 fails refresh');
check(SZ_Oktabit_Files::current_xml() === $saved, 'HTTP failure preserves previous snapshot');
$http = array('error' => true);
check(is_wp_error(SZ_Oktabit_XML::refresh()), 'Network error handled');
check(SZ_Oktabit_Files::current_xml() === $saved, 'Network error preserves previous snapshot');
$http = array('status' => 200, 'body' => fixture(array('A' => 99)));
$GLOBALS['test_uploads_error'] = true;
check(is_wp_error(SZ_Oktabit_XML::refresh()), 'Unavailable upload storage reported');
$GLOBALS['test_uploads_error'] = false;
check(SZ_Oktabit_Files::current_xml() === $saved, 'Storage failure preserves the published file');
$before = $http_calls;
$active_lock = array('id' => 'other-run', 'expires' => time() + 60);
update_option(SZ_Oktabit_XML::LOCK, $active_lock);
check(SZ_Oktabit_XML::refresh()->get_error_code() === 'busy', 'Overlapping refresh rejected');
check($before === $http_calls && get_option(SZ_Oktabit_XML::LOCK) === $active_lock, 'Busy run neither calls API nor releases other lock');
update_option(SZ_Oktabit_XML::LOCK, array('id' => 'expired', 'expires' => time() - 10));
check(!is_wp_error(SZ_Oktabit_XML::refresh()), 'Expired lock recovered');
check(!get_option(SZ_Oktabit_XML::LOCK), 'Recovered run releases its lock');
$settings = SZ_Oktabit_XML::settings();
$settings['api_key'] = '';
update_option(SZ_Oktabit_XML::OPTION, $settings);
$before = $http_calls;
check(SZ_Oktabit_XML::refresh()->get_error_code() === 'no_key' && $before === $http_calls, 'Missing key makes no external request');
$mask = new ReflectionMethod(SZ_Oktabit_XML::class, 'mask');
$mask->setAccessible(true);
check($mask->invoke(null, 'abcdefghij0123456789') === 'abcde********56789', 'Key mask shows only first/last five');
class TestDenied extends RuntimeException {}
function current_user_can($capability) { return !empty($GLOBALS['test_admin']); }
function wp_verify_nonce($nonce, $action) { return false; }
function wp_die($message, $title = '', $args = array()) { throw new TestDenied((string) ($args['response'] ?? 500)); }
function wp_unslash($value) { return stripslashes($value); }
$_GET = array('token' => 'wrong-token');
try { SZ_Oktabit_XML::serve_feed(); check(false, 'Invalid token must be denied'); }
catch (TestDenied $error) { check($error->getMessage() === '403', 'Invalid feed token rejected with HTTP 403'); }
try { SZ_Oktabit_XML::ajax_run(); check(false, 'Non-admin must be denied'); }
catch (TestDenied $error) { check($error->getMessage() === '403', 'Non-admin update denied before execution'); }
$release = new ReflectionMethod(SZ_Oktabit_XML::class, 'release_lock');
$release->setAccessible(true);
update_option(SZ_Oktabit_XML::LOCK, $active_lock);
$release->invoke(null, array('id' => 'obsolete', 'expires' => 0));
check(get_option(SZ_Oktabit_XML::LOCK) === $active_lock, 'Obsolete request cannot remove another run lock');
$release->invoke(null, $active_lock);
check(strpos(json_encode($wpdb->logs), 'test-key-1234567890') === false, 'Credentials absent from update logs');
check(SZ_Oktabit_XML::settings()['minutes'] === 720, 'Default frequency is twelve hours');
foreach ($temps as $temp) check(!file_exists($temp), 'Temporary download cleaned');
if (!empty($argv[1])) {
    $real = SZ_Oktabit_Catalog::parse(file_get_contents($argv[1]));
    check(!is_wp_error($real) && $real['count'] === 346, 'Previously downloaded supplier snapshot: 346 unique products');
}
echo 'PASS: ' . $checks . " assertions. Real plugin; simulated WordPress adapters.\n";
