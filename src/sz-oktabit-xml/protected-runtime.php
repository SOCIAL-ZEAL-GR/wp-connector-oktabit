<?php
/** Private master runtime. Production encoding pending a licensed Encoder. */
defined('ABSPATH') || exit;
// Mandatory gate inside the runtime, independent of the public WordPress bootstrap.
if (!is_readable(__DIR__ . '/license.php')) return;
require_once __DIR__ . '/license.php';
if (!class_exists('SZ_Oktabit_License', false)) return;
$sz_runtime_license = SZ_Oktabit_License::current();
if (!$sz_runtime_license['valid']) {
    SZ_Oktabit_License::notice($sz_runtime_license['message']);
    return;
}

require_once __DIR__ . '/includes-catalog.php';
require_once __DIR__ . '/includes-files.php';
require_once __DIR__ . '/includes-connection.php';

if (!class_exists('SZ_Oktabit_XML', false)) {
final class SZ_Oktabit_XML {
    const VERSION = '1.4.1';
    const PRODUCT = 'sz-oktabit-xml';
    const OPTION = 'sz_oktabit_settings';
    const IDENTITY = 'sz_oktabit_identity';
    const LOCK = 'sz_oktabit_run_lock';
    const CRON = 'sz_oktabit_refresh';
    const ENDPOINT = 'https://www.oktabit.gr/api/data/?format=xml';
    const MAX_BYTES = 20971520;

    public static function boot() {
        add_filter('cron_schedules', array(__CLASS__, 'schedules'));
        add_action(self::CRON, array(__CLASS__, 'scheduled_run'));
        add_action('admin_init', array(__CLASS__, 'ensure_initialized'));
        add_action('admin_enqueue_scripts', array(__CLASS__, 'assets'));
        add_action('admin_post_sz_oktabit_save', array(__CLASS__, 'save'));
        add_action('admin_post_sz_oktabit_rotate', array(__CLASS__, 'rotate'));
        add_action('admin_post_sz_oktabit_clear_logs', array(__CLASS__, 'clear_logs'));
        add_action('admin_post_sz_oktabit_inventory', array(__CLASS__, 'inventory_download'));
        add_action('admin_post_sz_oktabit_feed', array(__CLASS__, 'serve_feed'));
        add_action('admin_post_nopriv_sz_oktabit_feed', array(__CLASS__, 'serve_feed'));
        add_action('wp_ajax_sz_oktabit_run', array(__CLASS__, 'ajax_run'));
        add_action('wp_ajax_sz_oktabit_test', array(__CLASS__, 'ajax_test'));
        register_activation_hook(SZ_OKTABIT_PLUGIN_FILE, array(__CLASS__, 'activate'));
        register_deactivation_hook(SZ_OKTABIT_PLUGIN_FILE, array(__CLASS__, 'deactivate'));
    }

    public static function settings() {
        return wp_parse_args(get_option(self::OPTION, array()), array(
            'api_key' => '', 'enabled' => 0, 'minutes' => 720,
            'registry_enabled' => 0, 'license_key' => '',
            'feed_token' => '', 'retention_days' => 30, 'max_entries' => 10000, 'delete_on_uninstall' => 0,
        ));
    }

    private static function table($name) {
        global $wpdb;
        return $wpdb->prefix . 'sz_oktabit_' . $name;
    }

    public static function activate() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $collate = $wpdb->get_charset_collate();
        $feed = self::table('feed');
        $logs = self::table('logs');
        dbDelta("CREATE TABLE $feed (
            id tinyint unsigned NOT NULL,
            xml longblob NOT NULL,
            fingerprints longtext NOT NULL,
            product_count int unsigned NOT NULL DEFAULT 0,
            created_at bigint unsigned NOT NULL,
            sha256 varchar(64) NOT NULL,
            PRIMARY KEY  (id)
        ) $collate;");
        dbDelta("CREATE TABLE $logs (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            created_at bigint unsigned NOT NULL,
            status varchar(24) NOT NULL,
            message text NOT NULL,
            total int unsigned DEFAULT NULL,
            added int unsigned DEFAULT NULL,
            removed int unsigned DEFAULT NULL,
            changed int unsigned DEFAULT NULL,
            bytes bigint unsigned DEFAULT NULL,
            duration_ms int unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            KEY created_at (created_at)
        ) $collate;");
        $settings = self::settings();
        if (!$settings['feed_token']) {
            $settings['feed_token'] = bin2hex(random_bytes(32));
        }
        update_option(self::OPTION, $settings, false);
        if (!get_option(self::IDENTITY)) {
            add_option(self::IDENTITY, array(
                'installation_id' => wp_generate_uuid4(),
                'first_site_url' => home_url('/'),
                'installed_at' => time(),
            ), '', false);
        }
        self::reschedule();
        SZ_Oktabit_Connection::ensure_schedule();
    }

    public static function deactivate() {
        SZ_Oktabit_Connection::stop();
        wp_clear_scheduled_hook(self::CRON);
    }

    public static function schedules($schedules) {
        $settings = self::settings();
        $minutes = max(1, min(10080, (int) $settings['minutes']));
        $schedules['sz_oktabit_custom'] = array('interval' => $minutes * 60, 'display' => 'Oktabit: κάθε ' . $minutes . ' λεπτά');
        return $schedules;
    }

    private static function reschedule() {
        wp_clear_scheduled_hook(self::CRON);
        $settings = self::settings();
        if ($settings['enabled'] && $settings['api_key']) {
            $result = wp_schedule_event(time() + ((int) $settings['minutes'] * 60), 'sz_oktabit_custom', self::CRON, array(), true);
            if (is_wp_error($result)) {
                self::log('error', 'Αποτυχία προγραμματισμού. Ελέγξτε το WP-Cron.');
            }
        }
    }

    private static function acquire_lock() {
        $value = array('id' => wp_generate_uuid4(), 'expires' => time() + 240);
        if (add_option(self::LOCK, $value, '', false)) {
            return $value;
        }
        $old = get_option(self::LOCK);
        if (is_array($old) && isset($old['expires']) && (int) $old['expires'] < time()) {
            self::release_lock($old);
            if (add_option(self::LOCK, $value, '', false)) {
                return $value;
            }
        }
        return false;
    }

    private static function release_lock($value) {
        global $wpdb;
        // Conditional delete prevents an old request from releasing a newer lock.
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::LOCK, maybe_serialize($value)));
        wp_cache_delete(self::LOCK, 'options');
        wp_cache_delete('notoptions', 'options');
    }

    private static function fetch($key) {
        if (!$key) {
            return new WP_Error('no_key', 'Προσθέστε πρώτα το API Key στις Ρυθμίσεις.');
        }
        $temp = wp_tempnam('sz-oktabit.xml');
        if (!$temp) {
            return new WP_Error('temp_file', 'Δεν ήταν δυνατή η δημιουργία προσωρινού αρχείου στον server.');
        }
        try {
            $response = wp_safe_remote_get(self::ENDPOINT, array(
                'headers' => array('Authorization' => 'Token ' . $key, 'Accept' => 'application/xml'),
                'timeout' => 90, 'redirection' => 0, 'sslverify' => true,
                'stream' => true, 'filename' => $temp, 'limit_response_size' => self::MAX_BYTES + 1,
            ));
            if (is_wp_error($response)) {
                return new WP_Error('network', 'Αποτυχία σύνδεσης ή υπέρβαση χρόνου αναμονής του API. Το προηγούμενο XML διατηρήθηκε.');
            }
            $status = (int) wp_remote_retrieve_response_code($response);
            if ($status !== 200) {
                $messages = array(
                    401 => 'Το API Key απορρίφθηκε (HTTP 401).',
                    403 => 'Η πρόσβαση στο API απορρίφθηκε (HTTP 403).',
                    429 => 'Το API περιόρισε προσωρινά τις κλήσεις (HTTP 429). Αυξήστε το διάστημα ενημέρωσης.',
                );
                return new WP_Error('http_' . $status, isset($messages[$status]) ? $messages[$status] : 'Το API επέστρεψε HTTP ' . $status . '. Το προηγούμενο XML διατηρήθηκε.');
            }
            clearstatcache(true, $temp);
            $size = filesize($temp);
            if ($size === false || $size > self::MAX_BYTES) {
                return new WP_Error('too_large', 'Το XML υπερβαίνει το όριο των 20 MiB. Το προηγούμενο αρχείο διατηρήθηκε.');
            }
            $xml = file_get_contents($temp);
            $catalog = SZ_Oktabit_Catalog::parse($xml);
            if (is_wp_error($catalog)) {
                return $catalog;
            }
            return array('xml' => $xml, 'catalog' => $catalog);
        } finally {
            if (file_exists($temp)) {
                wp_delete_file($temp);
            }
        }
    }

    public static function refresh($source = 'manual') {
        $license = SZ_Oktabit_License::current();
        if (!$license['valid']) return new WP_Error('license_denied', $license['message']);
        global $wpdb;
        $lock = self::acquire_lock();
        if (!$lock) {
            self::log('skipped', 'Η ενημέρωση παραλείφθηκε: εκτελείται ήδη άλλη εργασία.');
            return new WP_Error('busy', 'Εκτελείται ήδη ενημέρωση. Δοκιμάστε ξανά όταν ολοκληρωθεί.');
        }
        $started = microtime(true);
        try {
            $settings = self::settings();
            $result = self::fetch($settings['api_key']);
            if (is_wp_error($result)) {
                self::log('error', $result->get_error_message(), array(), $started);
                return $result;
            }
            $previous_xml = SZ_Oktabit_Files::current_xml();
            if (is_wp_error($previous_xml)) {
                self::log('error', $previous_xml->get_error_message(), array(), $started);
                return $previous_xml;
            }
            if ($previous_xml !== null) {
                $previous = SZ_Oktabit_Catalog::parse($previous_xml);
                if (is_wp_error($previous)) {
                    self::log('error', 'Το τρέχον αρχείο XML έχει αλλοιωθεί. Ελέγξτε τον φάκελο πριν την ενημέρωση.', array(), $started);
                    return new WP_Error('corrupt_previous_file', 'Το τρέχον XML δεν είναι έγκυρο. Δεν αντικαταστάθηκε.');
                }
                $old_index = $previous['index'];
                $initial = false;
            } else {
                // Upgrade from <=1.2: compare with the legacy database snapshot on the first file publication.
                $old = $wpdb->get_row('SELECT fingerprints, product_count FROM ' . self::table('feed') . ' WHERE id = 1', ARRAY_A);
                if ($wpdb->last_error) return new WP_Error('database', 'Αποτυχία ανάγνωσης του προηγούμενου καταλόγου.');
                $old_index = $old ? json_decode($old['fingerprints'], true) : array();
                if (!is_array($old_index)) return new WP_Error('corrupt_index', 'Το προηγούμενο ευρετήριο δεν είναι έγκυρο.');
                $initial = !$old;
            }
            $catalog = $result['catalog'];
            $diff = SZ_Oktabit_Catalog::diff($old_index, $catalog['index'], $initial);
            $publication = SZ_Oktabit_Files::publish($result['xml']);
            if (is_wp_error($publication)) {
                self::log('error', $publication->get_error_message(), array(), $started);
                return $publication;
            }
            $initial = $diff['initial'];
            $message = $initial ? 'Αρχική καταγραφή καταλόγου.' : 'Το XML ενημερώθηκε επιτυχώς.';
            if ($publication['warnings']) $message .= ' ' . implode(' ', $publication['warnings']);
            $message .= $source === 'cron' ? ' Αυτόματη εκτέλεση.' : ' Χειροκίνητη εκτέλεση.';
            $stats = array_merge($diff, array('total' => $catalog['count'], 'bytes' => strlen($result['xml'])));
            self::log($initial ? 'initial' : 'success', $message, $stats, $started);
            return array('message' => $message, 'total' => $catalog['count'], 'diff' => $diff, 'direct_url' => $publication['url']);
        } catch (Throwable $error) {
            self::log('error', 'Η εργασία διακόπηκε από σφάλμα του server. Ελέγξτε την κατάσταση PHP και βάσης.', array(), $started);
            return new WP_Error('server', 'Η εργασία δεν ολοκληρώθηκε. Ελέγξτε τον server.');
        } finally {
            self::release_lock($lock);
        }
    }

    public static function scheduled_run() {
        $settings = self::settings();
        if ($settings['enabled']) {
            self::refresh('cron');
        }
    }

    private static function log($status, $message, $stats = array(), $started = null) {
        global $wpdb;
        $row = array(
            'created_at' => time(), 'status' => $status, 'message' => $message,
            'total' => isset($stats['total']) ? $stats['total'] : null,
            'added' => isset($stats['added']) ? $stats['added'] : null,
            'removed' => isset($stats['removed']) ? $stats['removed'] : null,
            'changed' => isset($stats['changed']) ? $stats['changed'] : null,
            'bytes' => isset($stats['bytes']) ? $stats['bytes'] : null,
            'duration_ms' => $started ? (int) round((microtime(true) - $started) * 1000) : 0,
        );
        $table = self::table('logs');
        $wpdb->insert($table, $row);
        $settings = self::settings();
        $wpdb->query($wpdb->prepare("DELETE FROM $table WHERE created_at < %d", time() - ((int) $settings['retention_days'] * DAY_IN_SECONDS)));
        $limit = max(100, min(100000, (int) $settings['max_entries']));
        $cutoff = $wpdb->get_var($wpdb->prepare("SELECT id FROM $table ORDER BY id DESC LIMIT 1 OFFSET %d", $limit - 1));
        if ($cutoff) {
            $wpdb->query($wpdb->prepare("DELETE FROM $table WHERE id < %d", $cutoff));
        }
    }

    private static function authorize() {
        if (!current_user_can('manage_options')) {
            wp_die('Δεν έχετε δικαίωμα πρόσβασης.', '', array('response' => 403));
        }
    }

    private static function valid_key($key) {
        return (bool) preg_match('/\A[A-Za-z0-9._~+\/=\-]{10,256}\z/', $key);
    }

    public static function ajax_run() {
        self::authorize();
        check_ajax_referer('sz_oktabit_ajax', 'nonce');
        $result = self::refresh();
        if (is_wp_error($result)) {
            wp_send_json_error(array('message' => $result->get_error_message()));
        }
        wp_send_json_success($result);
    }

    public static function ajax_test() {
        self::authorize();
        check_ajax_referer('sz_oktabit_ajax', 'nonce');
        $settings = self::settings();
        $key = isset($_POST['key']) && is_string($_POST['key']) ? trim(wp_unslash($_POST['key'])) : '';
        if ($key === '') {
            $key = $settings['api_key'];
        }
        if (!self::valid_key($key)) {
            wp_send_json_error(array('message' => 'Συμπληρώστε έγκυρο API Key.'));
        }
        $lock = self::acquire_lock();
        if (!$lock) {
            wp_send_json_error(array('message' => 'Εκτελείται ήδη άλλη εργασία.'));
        }
        try {
            $result = self::fetch($key);
        } finally {
            self::release_lock($lock);
        }
        if (is_wp_error($result)) {
            wp_send_json_error(array('message' => $result->get_error_message()));
        }
        wp_send_json_success(array('message' => 'Επιτυχής σύνδεση: έγκυρο XML με ' . $result['catalog']['count'] . ' προϊόντα. Η δοκιμή δεν αποθηκεύει το κλειδί ή το XML.'));
    }

    public static function save() {
        self::authorize();
        check_admin_referer('sz_oktabit_save');
        $settings = self::settings();
        $key = isset($_POST['api_key']) && is_string($_POST['api_key']) ? trim(wp_unslash($_POST['api_key'])) : '';
        $minutes = isset($_POST['minutes']) && is_string($_POST['minutes']) ? trim(wp_unslash($_POST['minutes'])) : '';
        $enabled = !empty($_POST['enabled']);
        if ($key !== '' && !self::valid_key($key)) {
            self::redirect('invalid_key');
        }
        if ($key !== '') {
            $settings['api_key'] = $key;
        }
        if ($minutes !== '' && (!ctype_digit($minutes) || (int) $minutes < 1 || (int) $minutes > 10080)) {
            self::redirect('invalid_minutes');
        }
        if ($enabled && ($minutes === '' || !$settings['api_key'])) {
            self::redirect('required');
        }
        $settings['minutes'] = $minutes === '' ? 720 : (int) $minutes;
        $settings['enabled'] = $enabled ? 1 : 0;
        $settings['retention_days'] = max(1, min(365, isset($_POST['retention_days']) ? absint($_POST['retention_days']) : 30));
        $settings['max_entries'] = max(100, min(100000, isset($_POST['max_entries']) ? absint($_POST['max_entries']) : 10000));
        $settings['delete_on_uninstall'] = !empty($_POST['delete_on_uninstall']) ? 1 : 0;
        $license = isset($_POST['license_key']) && is_string($_POST['license_key']) ? trim(wp_unslash($_POST['license_key'])) : '';
        if ($license !== '' && !self::valid_key($license)) {
            self::redirect('invalid_license');
        }
        if (!empty($_POST['clear_license_key'])) {
            $settings['license_key'] = '';
        } elseif ($license !== '') {
            $settings['license_key'] = $license;
        }
        $settings['registry_enabled'] = !empty($_POST['registry_enabled']) ? 1 : 0;
        update_option(self::OPTION, $settings, false);
        if ($license !== '' || !empty($_POST['clear_license_key'])) {
            delete_option(SZ_Oktabit_Connection::STATE);
        }
        self::reschedule();
        SZ_Oktabit_Connection::ensure_schedule();
        self::redirect('saved');
    }

    private static function redirect($notice) {
        wp_safe_redirect(add_query_arg(array('page' => 'sz-oktabit-settings', 'sz_notice' => $notice), admin_url('admin.php')));
        exit;
    }

    public static function rotate() {
        self::authorize();
        check_admin_referer('sz_oktabit_rotate');
        $settings = self::settings();
        $settings['feed_token'] = bin2hex(random_bytes(32));
        update_option(self::OPTION, $settings, false);
        self::redirect('rotated');
    }

    public static function serve_feed() {
        $license = SZ_Oktabit_License::current();
        if (!$license['valid']) wp_die($license['message'], '', array('response' => 403));
        $settings = self::settings();
        $token = isset($_GET['token']) && is_string($_GET['token']) ? wp_unslash($_GET['token']) : '';
        $nonce = isset($_GET['_wpnonce']) && is_string($_GET['_wpnonce']) ? wp_unslash($_GET['_wpnonce']) : '';
        $admin = current_user_can('manage_options') && wp_verify_nonce($nonce, 'sz_oktabit_feed');
        if (!$admin && (!$settings['feed_token'] || !hash_equals($settings['feed_token'], $token))) {
            wp_die('Δεν επιτρέπεται η πρόσβαση στο XML.', '', array('response' => 403));
        }
        global $wpdb;
        $xml = SZ_Oktabit_Files::current_xml();
        if (!is_string($xml) || $xml === '') {
            wp_die('Δεν υπάρχει αποθηκευμένο XML. Εκτελέστε πρώτα μία ενημέρωση.', '', array('response' => 404));
        }
        nocache_headers();
        header('Cache-Control: no-store, private, max-age=0');
        header('Content-Type: application/xml; charset=UTF-8');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');
        header('X-Robots-Tag: noindex, nofollow, noarchive');
        header('Content-Disposition: attachment; filename="oktabit.xml"');
        echo $xml; // Exact validated supplier XML, intentionally not HTML escaped.
        exit;
    }

    private static function feed_meta() {
        return SZ_Oktabit_Files::meta();
    }

    private static function mask($key) {
        return strlen($key) >= 12 ? substr($key, 0, 5) . '********' . substr($key, -5) : ($key === '' ? 'Δεν έχει οριστεί' : str_repeat('*', strlen($key)));
    }

    private static function date($timestamp) {
        return $timestamp ? wp_date('d/m/Y H:i:s', (int) $timestamp, wp_timezone()) : '—';
    }

    public static function ensure_initialized() {
        $settings = self::settings();
        if (!get_option(self::IDENTITY) || !$settings['feed_token']) self::activate();
    }

    public static function assets($hook) {
        if (!in_array($hook, array('toplevel_page_sz-oktabit', 'oktabit-xml_page_sz-oktabit-settings'), true) && strpos($hook, 'sz-oktabit') === false) {
            return;
        }
        wp_enqueue_style('sz-oktabit', plugins_url('assets/admin.css', SZ_OKTABIT_PLUGIN_FILE), array(), self::VERSION);
        wp_enqueue_script('sz-oktabit', plugins_url('assets/admin.js', SZ_OKTABIT_PLUGIN_FILE), array(), self::VERSION, true);
        wp_localize_script('sz-oktabit', 'szOktabit', array('url' => admin_url('admin-ajax.php'), 'nonce' => wp_create_nonce('sz_oktabit_ajax')));
    }

    public static function plugin_links($links) {
        array_unshift($links, '<a href="' . esc_url(admin_url('admin.php?page=sz-oktabit-settings')) . '">Ρυθμίσεις</a>');
        return $links;
    }

    private static function header($title) {
        echo '<div class="wrap sz-oktabit"><div class="sz-heading"><div><span class="sz-brand">SOCIAL-ZEAL.GR</span><h1>' . esc_html($title) . '</h1><p>Oktabit XML Bridge <span class="sz-version">v' . esc_html(self::VERSION) . '</span></p></div><a href="https://social-zeal.gr" target="_blank" rel="noopener noreferrer">Υποστήριξη ↗</a></div>';
        if (class_exists('SZ_Oktabit_Bootstrap', false)) SZ_Oktabit_Bootstrap::navigation();
    }

    private static function footer() {
        echo '<p class="sz-footer">Developed by <a href="https://social-zeal.gr" target="_blank" rel="noopener noreferrer">SOCIAL-ZEAL.GR</a></p></div>';
    }

    private static function inventory() {
        $identity = get_option(self::IDENTITY, array());
        return array(
            'schema_version' => 1, 'product_id' => self::PRODUCT, 'plugin_version' => self::VERSION,
            'installation_id' => isset($identity['installation_id']) ? $identity['installation_id'] : null,
            'first_site_url' => isset($identity['first_site_url']) ? $identity['first_site_url'] : null,
            'current_site_url' => home_url('/'),
            'installed_at_utc' => isset($identity['installed_at']) ? gmdate('c', $identity['installed_at']) : null,
            'exported_at_utc' => gmdate('c'),
            'central_registry_reporting_enabled' => (bool) self::settings()['registry_enabled'],
            'central_registry_status' => get_option(SZ_Oktabit_Connection::STATE, array()),
            'local_license_enforcement' => true,
            'central_license_enforcement' => false,
            'disclosure' => 'Το αρχείο εξάγεται χειροκίνητα. Η κατάσταση κεντρικής αναφοράς φαίνεται στα ξεχωριστά πεδία. Δεν περιέχει κλειδιά.',
        );
    }

    public static function inventory_download() {
        self::authorize();
        check_admin_referer('sz_oktabit_inventory');
        nocache_headers();
        header('Content-Type: application/json; charset=UTF-8');
        header('Content-Disposition: attachment; filename="sz-oktabit-installation.json"');
        echo wp_json_encode(self::inventory(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    public static function overview() {
        self::authorize();
        global $wpdb;
        $settings = self::settings();
        $meta = self::feed_meta();
        $next = wp_next_scheduled(self::CRON);
        $lock = get_option(self::LOCK);
        $running = is_array($lock) && !empty($lock['expires']) && $lock['expires'] >= time();
        $last = $wpdb->get_row('SELECT status, message FROM ' . self::table('logs') . " WHERE status <> 'skipped' ORDER BY id DESC LIMIT 1", ARRAY_A);
        $state = $running ? 'Εκτελείται ενημέρωση' : ($settings['enabled'] ? 'Αυτόματη ενημέρωση ενεργή' : 'Χειροκίνητη λειτουργία');
        self::header('Επισκόπηση');
        echo '<div class="sz-grid"><section class="sz-card"><h2>Σύνδεση API</h2><p class="sz-key">' . esc_html(self::mask($settings['api_key'])) . '</p><p>' . esc_html($state) . '</p><a href="' . esc_url(admin_url('admin.php?page=sz-oktabit-settings')) . '">Διαχείριση ρυθμίσεων →</a></section>';
        echo '<section class="sz-card"><h2>Τελευταίο XML</h2><p class="sz-number">' . ($meta ? esc_html(number_format_i18n($meta['product_count'])) : '—') . ' <small>προϊόντα</small></p><p>oktabit.xml · ' . ($meta ? esc_html(size_format($meta['bytes'], 2)) : 'Δεν έχει παραχθεί ακόμη') . '</p><p>' . esc_html($meta ? self::date($meta['created_at']) : 'Κάντε την πρώτη ενημέρωση.') . '</p></section>';
        echo '<section class="sz-card"><h2>Προγραμματισμός</h2><p>Κάθε <strong>' . esc_html($settings['minutes']) . ' λεπτά</strong></p><p>Επόμενη: ' . esc_html(self::date($next)) . '</p><p class="description">Ώρες: ' . esc_html(wp_timezone_string()) . '</p></section></div>';
        if ($last && $last['status'] === 'error') {
            echo '<div class="notice notice-error inline"><p>' . esc_html($last['message']) . '</p></div>';
        }
        echo '<div class="sz-actions"><button type="button" class="button button-primary sz-action" data-task="run">Ενημέρωση τώρα</button> ';
        if ($meta) {
            echo '<a class="button" href="' . esc_url(wp_nonce_url(admin_url('admin-post.php?action=sz_oktabit_feed'), 'sz_oktabit_feed')) . '">Λήψη XML</a>';
        }
        echo '</div><div id="sz-result" role="status" aria-live="polite"></div>';
        $location = SZ_Oktabit_Files::location();
        if (!is_wp_error($location)) {
            echo '<section class="sz-card sz-feed"><h2>Direct σύνδεσμος XML — πάντα ίδιος</h2><p>Το τελευταίο XML αποθηκεύεται ως <code>xmls_oktabit/oktabit.xml</code> μέσα στο uploads. Ανοίγει απευθείας χωρίς login ή κλειδί συνδέσμου. Δημιουργείται με την πρώτη επιτυχή ενημέρωση.</p><div class="sz-copy-row"><input id="sz-feed-url" class="large-text code" type="text" readonly value="' . esc_attr($location['url']) . '"><button type="button" class="button" id="sz-copy">Αντιγραφή</button></div><p class="description">Ο φάκελος διατηρεί το τρέχον XML και έως 10 προηγούμενες εκδόσεις με διαφορετικό όνομα. Εξαιρέστε το oktabit.xml από cache/CDN ώστε να σερβίρεται η τελευταία έκδοση.</p></section>';
        } else {
            echo '<div class="notice notice-error inline"><p>' . esc_html($location->get_error_message()) . '</p></div>';
        }
        self::render_file_history();
        echo '<section class="sz-card"><h2>Ιστορικό ενημερώσεων</h2><p>Αναλυτικό ιστορικό, στατιστικά και σελιδοποίηση 10 / 20 / 50 / 100 εγγραφών ανά σελίδα.</p><a class="button" href="' . esc_url(admin_url('admin.php?page=sz-oktabit-logs')) . '">Άνοιγμα Ιστορικού & Logs</a></section>';
        self::footer();
    }

    private static function render_file_history() {
        $history = SZ_Oktabit_Files::history();
        echo '<section class="sz-card"><h2>Προηγούμενα XML — έως 10 αρχεία</h2>';
        if (!$history) {
            echo '<p>Δεν υπάρχουν ακόμη προηγούμενες εκδόσεις.</p>';
        } else {
            echo '<div class="sz-table-scroll"><table class="widefat striped"><thead><tr><th>Ημερομηνία έκδοσης</th><th>Αρχείο</th><th>Μέγεθος</th><th>Λήψη</th></tr></thead><tbody>';
            foreach ($history as $file) {
                echo '<tr><td>' . esc_html(self::date($file['created_at'])) . '</td><td><code>' . esc_html($file['name']) . '</code></td><td>' . esc_html(size_format($file['bytes'], 2)) . '</td><td><a href="' . esc_url($file['url']) . '" target="_blank" rel="noopener noreferrer">Άνοιγμα XML</a></td></tr>';
            }
            echo '</tbody></table></div>';
        }
        echo '</section>';
    }

    public static function clear_logs() {
        self::authorize();
        check_admin_referer('sz_oktabit_clear_logs');
        global $wpdb;
        $wpdb->query('DELETE FROM ' . self::table('logs'));
        wp_safe_redirect(admin_url('admin.php?page=sz-oktabit-logs&cleared=1'));
        exit;
    }

    public static function logs_page() {
        self::authorize();
        global $wpdb;
        $settings = self::settings();
        $table = self::table('logs');
        $allowed = array(10, 20, 50, 100);
        $per_page = (int) get_user_meta(get_current_user_id(), 'sz_oktabit_logs_per_page', true);
        if (!in_array($per_page, $allowed, true)) {
            $per_page = 20;
        }
        if (isset($_GET['sz_per_page']) && in_array(absint($_GET['sz_per_page']), $allowed, true)) {
            $per_page = absint($_GET['sz_per_page']);
            update_user_meta(get_current_user_id(), 'sz_oktabit_logs_per_page', $per_page);
        }
        $stats = $wpdb->get_row("SELECT COUNT(*) AS total, SUM(status IN ('success','initial')) AS successful, SUM(status = 'error') AS failed, SUM(status = 'skipped') AS skipped FROM $table", ARRAY_A);
        $count = $stats ? (int) $stats['total'] : 0;
        $pages = max(1, (int) ceil($count / $per_page));
        $page = isset($_GET['sz_page']) ? max(1, absint($_GET['sz_page'])) : 1;
        $page = min($page, $pages);
        $logs = $wpdb->get_results($wpdb->prepare("SELECT * FROM $table ORDER BY id DESC LIMIT %d OFFSET %d", $per_page, ($page - 1) * $per_page), ARRAY_A);
        self::header('Ιστορικό & Logs');
        self::render_file_history();
        echo '<div class="sz-grid">';
        foreach (array('total' => 'Σύνολο εγγραφών', 'successful' => 'Επιτυχείς ενημερώσεις', 'failed' => 'Αποτυχημένες ενημερώσεις') as $key => $label) {
            echo '<section class="sz-card"><h2>' . esc_html($label) . '</h2><p class="sz-number">' . esc_html(number_format_i18n($stats ? (int) $stats[$key] : 0)) . '</p></section>';
        }
        echo '</div><p>Στατιστικά των διατηρούμενων εγγραφών. Παραλείψεις λόγω ενεργής εργασίας: <strong>' . esc_html($stats ? (int) $stats['skipped'] : 0) . '</strong>.</p>';
        if (!empty($_GET['cleared'])) {
            echo '<div class="notice notice-success inline"><p>Το ιστορικό καθαρίστηκε. Το αποθηκευμένο XML διατηρήθηκε.</p></div>';
        }
        echo '<form method="get" action="' . esc_url(admin_url('admin.php')) . '" class="sz-log-toolbar"><input type="hidden" name="page" value="sz-oktabit-logs"><input type="hidden" name="sz_page" value="1"><label for="sz-per-page">Ανά σελίδα </label><select id="sz-per-page" name="sz_per_page">';
        foreach ($allowed as $value) {
            echo '<option value="' . esc_attr($value) . '" ' . selected($per_page, $value, false) . '>' . esc_html($value) . '</option>';
        }
        echo '</select> <button class="button" type="submit">Εφαρμογή</button></form>';
        echo '<div class="sz-table-scroll"><table class="widefat striped"><thead><tr><th>Ημερομηνία / ώρα</th><th>Αρχείο</th><th>Προϊόντα</th><th>Προστέθηκαν</th><th>Αφαιρέθηκαν</th><th>Άλλαξαν</th><th>Διάρκεια</th><th>Αποτέλεσμα</th></tr></thead><tbody>';
        $labels = array('initial' => 'Αρχική καταγραφή', 'success' => 'Επιτυχία', 'error' => 'Σφάλμα', 'skipped' => 'Παράλειψη');
        foreach ($logs as $row) {
            echo '<tr><td>' . esc_html(self::date($row['created_at'])) . '</td><td>oktabit.xml</td>';
            foreach (array('total', 'added', 'removed', 'changed') as $field) {
                echo '<td>' . ($row[$field] === null ? '—' : esc_html(number_format_i18n($row[$field]))) . '</td>';
            }
            echo '<td>' . esc_html(number_format_i18n($row['duration_ms'] / 1000, 1)) . ' s</td><td><strong class="sz-status sz-status-' . esc_attr($row['status']) . '">' . esc_html(isset($labels[$row['status']]) ? $labels[$row['status']] : $row['status']) . '</strong><br><small>' . esc_html($row['message']) . '</small></td></tr>';
        }
        if (!$logs) {
            echo '<tr><td colspan="8">Δεν υπάρχουν ακόμη ενημερώσεις.</td></tr>';
        }
        echo '</tbody></table></div>';
        $base = str_replace('999999999', '%#%', add_query_arg(array('page' => 'sz-oktabit-logs', 'sz_per_page' => $per_page, 'sz_page' => 999999999), admin_url('admin.php')));
        if ($pages > 1) {
            echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post(paginate_links(array('base' => $base, 'format' => '', 'current' => $page, 'total' => $pages))) . '</div></div>';
        }
        echo '<p class="description">' . esc_html(number_format_i18n($count)) . ' εγγραφές · Σελίδα ' . esc_html($page) . ' από ' . esc_html($pages) . '. Διατήρηση έως ' . esc_html($settings['retention_days']) . ' ημέρες και έως ' . esc_html(number_format_i18n($settings['max_entries'])) . ' εγγραφές.</p><p><a href="' . esc_url(admin_url('admin.php?page=sz-oktabit-settings#sz-log-settings')) . '">Ρυθμίσεις διατήρησης ιστορικού →</a></p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="sz_oktabit_clear_logs">';
        wp_nonce_field('sz_oktabit_clear_logs');
        echo '<button type="submit" class="button" data-confirm="Να διαγραφούν όλες οι εγγραφές ιστορικού; Το XML θα διατηρηθεί.">Καθαρισμός ιστορικού</button></form>';
        self::footer();
    }

    public static function settings_page() {
        self::authorize();
        $settings = self::settings();
        self::header('Ρυθμίσεις');
        $notices = array('invalid_license' => 'Το License Key δεν έχει έγκυρη μορφή.', 'saved' => 'Οι ρυθμίσεις αποθηκεύτηκαν.', 'rotated' => 'Ανανεώθηκε μόνο το token του παλιού συνδέσμου λήψης. Το δημόσιο direct link παραμένει ίδιο.', 'invalid_key' => 'Το API Key δεν έχει έγκυρη μορφή.', 'invalid_minutes' => 'Συμπληρώστε ακέραιο αριθμό από 1 έως 10080 λεπτά.', 'required' => 'Για αυτόματη ενημέρωση απαιτούνται API Key και διάστημα σε λεπτά.');
        $notice = isset($_GET['sz_notice']) && is_string($_GET['sz_notice']) ? sanitize_key($_GET['sz_notice']) : '';
        if (isset($notices[$notice])) {
            echo '<div class="notice ' . (in_array($notice, array('saved', 'rotated'), true) ? 'notice-success' : 'notice-error') . ' inline"><p>' . esc_html($notices[$notice]) . '</p></div>';
        }
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="sz-card"><input type="hidden" name="action" value="sz_oktabit_save">';
        wp_nonce_field('sz_oktabit_save');
        echo '<h2>Σύνδεση Oktabit</h2><p>Αποθηκευμένο κλειδί: <code>' . esc_html(self::mask($settings['api_key'])) . '</code></p><label for="sz-api-key"><strong>Νέο API Key</strong></label><p><input type="password" id="sz-api-key" name="api_key" class="regular-text" value="" autocomplete="new-password" spellcheck="false"></p><p class="description">Αφήστε το κενό για να διατηρηθεί το υπάρχον. Το πλήρες αποθηκευμένο κλειδί δεν επιστρέφεται στη σελίδα.</p><p><button type="button" class="button sz-action" data-task="test">Δοκιμή σύνδεσης</button></p><div id="sz-result" role="status" aria-live="polite"></div>';
        echo '<hr><h2>Αυτόματη ενημέρωση</h2><p><label><input type="checkbox" name="enabled" value="1" ' . checked($settings['enabled'], 1, false) . '> Ενεργοποίηση προγραμματισμού</label></p><p><label for="sz-minutes">Κάθε </label><input id="sz-minutes" name="minutes" type="number" min="1" max="10080" step="1" value="' . esc_attr($settings['minutes']) . '"> λεπτά</p><p class="sz-presets">';
        foreach (array(1, 2, 5, 60, 360, 720, 1440) as $value) {
            echo '<button type="button" class="button sz-preset" data-minutes="' . esc_attr($value) . '">' . esc_html($value) . '</button> ';
        }
        echo '</p><p><strong>Προτεινόμενη συχνότητα: κάθε 12 ώρες = 720 λεπτά.</strong> Περίπου 2 ενημερώσεις την ημέρα. Μπορείτε να επιλέξετε διαφορετικό διάστημα σύμφωνα με τις ανάγκες σας.</p><p class="description">Το WP-Cron μπορεί να καθυστερεί χωρίς επισκέψεις. Για συνεπή εκτέλεση ρυθμίστε cron στον server/Plesk. Τα όρια κλήσεων της Oktabit πρέπει να επιβεβαιωθούν από τον προμηθευτή.</p><h2 id="sz-log-settings">Ιστορικό & Logs</h2><p><label for="sz-retention">Διατήρηση ιστορικού: </label><input type="number" id="sz-retention" name="retention_days" min="1" max="365" value="' . esc_attr($settings['retention_days']) . '"> ημέρες.</p><p><label for="sz-max-entries">Μέγιστος αριθμός εγγραφών: </label><input id="sz-max-entries" type="number" name="max_entries" min="100" max="100000" value="' . esc_attr($settings['max_entries']) . '"></p><p class="description">Οι παλαιότερες εγγραφές αφαιρούνται όταν ξεπεραστεί είτε το χρονικό όριο είτε ο μέγιστος αριθμός. Η σελιδοποίηση δεν επηρεάζει τη διατήρηση.</p><p><label><input type="checkbox" name="delete_on_uninstall" value="1" ' . checked($settings['delete_on_uninstall'], 1, false) . '> Διαγραφή όλων των δεδομένων κατά την οριστική διαγραφή του plugin</label></p>';
        SZ_Oktabit_Connection::render_fields($settings);
        submit_button('Αποθήκευση ρυθμίσεων');
        echo '</form><section class="sz-card"><h2>Αποθήκευση XML</h2><p>Τρέχον αρχείο: <code>wp-content/uploads/xmls_oktabit/oktabit.xml</code> στην κανονική εγκατάσταση WordPress. Το πραγματικό uploads path του site χρησιμοποιείται αυτόματα.</p><p>Το direct link είναι δημόσιο και παραμένει ίδιο. Κρατούνται έως <strong>10 προηγούμενα XML</strong>. Η διατήρηση των αρχείων είναι ανεξάρτητη από τις ημέρες και τη σελιδοποίηση των logs.</p><p>Ο παλιός σύνδεσμος λήψης με token εξακολουθεί να διαβάζει το τρέχον φυσικό αρχείο. Η αλλαγή token δεν αλλάζει ούτε προστατεύει το δημόσιο direct link.</p><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="sz_oktabit_rotate">';
        wp_nonce_field('sz_oktabit_rotate');
        echo '<button type="submit" class="button" data-confirm="Θα ακυρωθεί μόνο ο παλιός σύνδεσμος λήψης με token. Το direct link παραμένει ίδιο. Συνέχεια;">Αλλαγή token παλιού συνδέσμου λήψης</button></form></section>';
        $local_license = SZ_Oktabit_License::current();
        echo '<section class="sz-card"><h2>Υπογεγραμμένη άδεια εγκατάστασης</h2><p>' . esc_html($local_license['message']) . '</p><p>Άδεια: <code>' . esc_html($local_license['license']['license_id']) . '</code></p><p class="description">Απαιτούνται τα αρχεία license.php και license.json. Ο τοπικός έλεγχος είναι ανεξάρτητος από τη μελλοντική κεντρική αναφορά.</p></section>';
        $identity = self::inventory();
        echo '<section class="sz-card"><h2>Ταυτότητα εγκατάστασης Social-Zeal</h2><p>Προϊόν: <code>' . esc_html(self::PRODUCT) . '</code><br>Εγκατάσταση: <code>' . esc_html($identity['installation_id']) . '</code><br>Τρέχον site: <code>' . esc_html($identity['current_site_url']) . '</code></p>';
        SZ_Oktabit_Connection::render_status($settings['registry_enabled']);
        if ($identity['first_site_url'] && untrailingslashit($identity['first_site_url']) !== untrailingslashit($identity['current_site_url'])) {
            echo '<p class="sz-status-error">Το URL διαφέρει από την αρχική ενεργοποίηση: ' . esc_html($identity['first_site_url']) . '. Πιθανή μεταφορά ή αντιγραφή εγκατάστασης.</p>';
        }
        echo '<a class="button" href="' . esc_url(wp_nonce_url(admin_url('admin-post.php?action=sz_oktabit_inventory'), 'sz_oktabit_inventory')) . '">Εξαγωγή στοιχείων εγκατάστασης JSON</a></section>';
        self::footer();
    }
}
}
SZ_Oktabit_XML::boot();
SZ_Oktabit_Connection::boot();
