<?php
/**
 * Plugin Name: Social-Zeal Oktabit XML
 * Plugin URI: https://social-zeal.gr
 * Description: Αυτόματη λήψη XML Oktabit με προγραμματισμό, ασφαλή διάθεση αρχείου και ιστορικό αλλαγών.
 * Version: 1.4.1
 * Requires at least: 6.2
 * Requires PHP: 8.3
 * Author: SOCIAL-ZEAL.GR
 * Author URI: https://social-zeal.gr
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: sz-oktabit-xml
 * Update URI: https://social-zeal.gr/plugins/sz-oktabit-xml
 */
defined('ABSPATH') || exit;
define('SZ_OKTABIT_PLUGIN_FILE', __FILE__);
require_once __DIR__ . '/includes-admin.php';

/** Keep the admin accessible even when the licensed runtime cannot start. */
final class SZ_Oktabit_Bootstrap {
    const VERSION = '1.4.1';
    private static $state = array('valid' => false, 'code' => 'not_loaded', 'message' => 'Η γέφυρα δεν έχει φορτωθεί.');

    public static function boot() {
        SZ_Social_Zeal_Admin::boot();
        SZ_Social_Zeal_Admin::register_module('sz-oktabit', array('title' => 'Oktabit', 'description' => 'XML καταλόγου, προγραμματισμός ενημερώσεων και ιστορικό αλλαγών.', 'version' => self::VERSION));
        add_action('admin_menu', array(__CLASS__, 'menu'));
        // WordPress must resolve the parent and authorize the page before menu items are hidden.
        add_action('admin_head', array(__CLASS__, 'hide_secondary_menu'), 0);
        add_action('admin_enqueue_scripts', array(__CLASS__, 'styles'));
        add_filter('parent_file', array(__CLASS__, 'parent_file'));
        add_filter('submenu_file', array(__CLASS__, 'submenu_file'));
        add_filter('plugin_action_links_' . plugin_basename(SZ_OKTABIT_PLUGIN_FILE), array(__CLASS__, 'links'));
        register_deactivation_hook(SZ_OKTABIT_PLUGIN_FILE, static function () {
            wp_clear_scheduled_hook('sz_oktabit_refresh');
            wp_clear_scheduled_hook('sz_oktabit_registry_heartbeat');
        });
        self::load_runtime();
    }

    private static function block($code, $message) {
        self::$state = array('valid' => false, 'code' => $code, 'message' => $message);
        add_action('admin_notices', array(__CLASS__, 'notice'));
    }

    private static function load_runtime() {
        if (!is_readable(__DIR__ . '/license.php')) {
            self::block('verifier_missing', 'Λείπει το απαραίτητο license.php. Η γέφυρα δεν ξεκίνησε.');
            return;
        }
        try {
            require_once __DIR__ . '/license.php';
            if (!class_exists('SZ_Oktabit_License', false)) {
                self::block('verifier_invalid', 'Το αρχείο ελέγχου άδειας δεν είναι έγκυρο.');
                return;
            }
            self::$state = SZ_Oktabit_License::current();
            if (!self::$state['valid']) {
                self::block(self::$state['code'], self::$state['message']);
                return;
            }
            if (!is_readable(__DIR__ . '/protected-runtime.php')) {
                self::block('runtime_missing', 'Λείπει το αρχείο λειτουργίας protected-runtime.php.');
                return;
            }
            require_once __DIR__ . '/protected-runtime.php';
            if (!class_exists('SZ_Oktabit_XML', false)) {
                self::block('runtime_blocked', 'Η γέφυρα δεν φορτώθηκε. Ελέγξτε την άδεια και τα αρχεία εγκατάστασης.');
            }
        } catch (Throwable $error) {
            self::block('load_error', 'Αποτυχία φόρτωσης (' . get_class($error) . '). Ελέγξτε τα αρχεία και τη συμβατότητα PHP/Loader.');
        }
    }

    public static function menu() {
        add_submenu_page(SZ_Social_Zeal_Admin::SLUG, 'Oktabit — Επισκόπηση', 'Oktabit', 'manage_options', 'sz-oktabit', array(__CLASS__, 'overview'));
        add_submenu_page(SZ_Social_Zeal_Admin::SLUG, 'Oktabit — Ρυθμίσεις', 'Oktabit — Ρυθμίσεις', 'manage_options', 'sz-oktabit-settings', array(__CLASS__, 'settings'));
        add_submenu_page(SZ_Social_Zeal_Admin::SLUG, 'Oktabit — Ιστορικό & Logs', 'Oktabit — Ιστορικό & Logs', 'manage_options', 'sz-oktabit-logs', array(__CLASS__, 'logs'));
    }

    public static function hide_secondary_menu() {
        // admin_head runs after admin page authorization and hook resolution, before sidebar output.
        remove_submenu_page(SZ_Social_Zeal_Admin::SLUG, 'sz-oktabit-settings');
        remove_submenu_page(SZ_Social_Zeal_Admin::SLUG, 'sz-oktabit-logs');
    }

    private static function pages() {
        return array('sz-oktabit' => 'Επισκόπηση', 'sz-oktabit-settings' => 'Ρυθμίσεις', 'sz-oktabit-logs' => 'Ιστορικό & Logs');
    }

    public static function navigation() {
        global $plugin_page;
        $pages = self::pages();
        $active = is_string($plugin_page) && isset($pages[$plugin_page]) ? $plugin_page : 'sz-oktabit';
        echo '<a class="sz-back" href="' . esc_url(admin_url('admin.php?page=' . SZ_Social_Zeal_Admin::SLUG)) . '">← Όλες οι γέφυρες</a>';
        SZ_Social_Zeal_Admin::tabs($pages, $active);
    }

    public static function parent_file($parent) {
        global $plugin_page;
        return is_string($plugin_page) && isset(self::pages()[$plugin_page]) ? SZ_Social_Zeal_Admin::SLUG : $parent;
    }

    public static function submenu_file($submenu) {
        global $plugin_page;
        return is_string($plugin_page) && isset(self::pages()[$plugin_page]) ? 'sz-oktabit' : $submenu;
    }

    public static function styles($hook) {
        if ($hook === 'toplevel_page_' . SZ_Social_Zeal_Admin::SLUG || strpos($hook, 'sz-oktabit') !== false) {
            wp_enqueue_style('sz-oktabit', plugins_url('assets/admin.css', SZ_OKTABIT_PLUGIN_FILE), array(), self::VERSION);
        }
    }

    public static function links($links) {
        array_unshift($links, '<a href="' . esc_url(admin_url('admin.php?page=sz-oktabit-settings')) . '">Ρυθμίσεις</a>');
        return $links;
    }

    public static function notice() {
        if (current_user_can('manage_options')) echo '<div class="notice notice-error"><p><strong>Social-Zeal Oktabit XML:</strong> ' . esc_html(self::$state['message']) . ' <a href="' . esc_url(admin_url('admin.php?page=sz-oktabit')) . '">Έλεγχος εγκατάστασης</a></p></div>';
    }

    private static function usable() {
        return self::$state['valid'] && class_exists('SZ_Oktabit_XML', false);
    }

    public static function overview() {
        if (self::usable()) { SZ_Oktabit_XML::overview(); return; }
        self::diagnostics();
    }

    public static function settings() {
        if (self::usable()) { SZ_Oktabit_XML::settings_page(); return; }
        self::diagnostics();
    }

    public static function logs() {
        if (self::usable()) { SZ_Oktabit_XML::logs_page(); return; }
        self::diagnostics();
    }

    private static function domains_in_file() {
        $path = __DIR__ . '/license.json';
        if (!is_readable($path)) return 'Δεν είναι διαθέσιμο το αρχείο άδειας';
        $document = json_decode(file_get_contents($path, false, null, 0, 16385), true);
        $raw = is_array($document) && isset($document['payload']) && is_string($document['payload']) ? base64_decode($document['payload'], true) : false;
        $payload = $raw !== false ? json_decode($raw, true) : null;
        $domains = is_array($payload) && isset($payload['domains']) && is_array($payload['domains']) ? $payload['domains'] : array();
        $safe = array_filter(array_slice($domains, 0, 20), static function ($domain) { return is_string($domain) && strlen($domain) <= 253; });
        return $safe ? implode(' · ', $safe) : 'Δεν ήταν αναγνώσιμα';
    }

    private static function diagnostics() {
        if (!current_user_can('manage_options')) { wp_die('Δεν έχετε δικαίωμα πρόσβασης.', '', array('response' => 403)); }
        echo '<div class="wrap sz-oktabit"><div class="sz-heading"><div><span class="sz-brand">SOCIAL-ZEAL.GR</span><h1>Oktabit — Έλεγχος εγκατάστασης</h1><p>v' . esc_html(self::VERSION) . '</p></div></div>';
        self::navigation();
        echo '<div class="notice notice-error inline"><p>' . esc_html(self::$state['message']) . '</p></div><p>Το περιβάλλον διαχείρισης παραμένει διαθέσιμο. Η παραγωγή XML θα ξεκινήσει όταν λυθεί το παρακάτω πρόβλημα.</p><table class="widefat striped"><tbody>';
        $rows = array(
            'Κωδικός ελέγχου' => self::$state['code'],
            'URL WordPress (home_url)' => home_url('/'),
            'Domain WordPress' => wp_parse_url(home_url('/'), PHP_URL_HOST) ?: 'Δεν αναγνωρίστηκε',
            'Host αιτήματος' => isset($_SERVER['HTTP_HOST']) && is_string($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : 'CLI / χωρίς HTTP_HOST',
            'Domains στο αρχείο άδειας (στοιχεία διάγνωσης)' => self::domains_in_file(),
            'PHP' => PHP_VERSION,
            'Ώρα server (UTC)' => gmdate('Y-m-d H:i:s'),
            'OpenSSL' => function_exists('openssl_verify') ? 'Διαθέσιμο' : 'Δεν είναι διαθέσιμο',
            'SimpleXML' => function_exists('simplexml_load_string') ? 'Διαθέσιμο' : 'Δεν είναι διαθέσιμο',
            'license.php' => is_readable(__DIR__ . '/license.php') ? 'Αναγνώσιμο' : 'Λείπει / μη αναγνώσιμο',
            'license.json' => is_readable(__DIR__ . '/license.json') ? 'Αναγνώσιμο' : 'Λείπει / μη αναγνώσιμο',
            'protected-runtime.php' => is_readable(__DIR__ . '/protected-runtime.php') ? 'Αναγνώσιμο' : 'Λείπει / μη αναγνώσιμο',
        );
        foreach ($rows as $label => $value) echo '<tr><th scope="row">' . esc_html($label) . '</th><td><code>' . esc_html($value) . '</code></td></tr>';
        echo '</tbody></table><p>Σε domain_mismatch ελέγξτε ότι το URL WordPress και το domain πρόσβασης αντιστοιχούν στο domain για το οποίο εκδόθηκε η άδεια. Σε clock ελέγξτε την ημερομηνία του server. Για ελλιπή ή αλλοιωμένα αρχεία επανεγκαταστήστε το πλήρες ZIP χωρίς διαγραφή δεδομένων.</p><p><a href="https://social-zeal.gr" target="_blank" rel="noopener noreferrer">Υποστήριξη Social-Zeal</a></p></div>';
    }
}
SZ_Oktabit_Bootstrap::boot();
