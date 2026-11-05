<?php
/** Run against an unmodified official wp-admin/includes/plugin.php; no database required.
 * php tests/admin-access.php CORE_PLUGIN_PHP PLUGIN_DIRECTORY DOMAIN PAGE admin|subscriber
 */
error_reporting(E_ALL);
define('ABSPATH', __DIR__ . '/');
$menu = $submenu = $admin_page_hooks = $_registered_pages = $_parent_pages = array();
$_wp_real_parent_file = $_wp_menu_nopriv = $_wp_submenu_nopriv = $_wp_nopriv_pages = array();
$test_hooks = array();
$test_domain = $argv[3];
$test_role = $argv[5] ?? 'admin';
$pagenow = 'admin.php';
$typenow = '';
$parent_file = '';
$plugin_page = $argv[4];
function home_url($path = '') { return 'https://' . $GLOBALS['test_domain'] . $path; }
function wp_parse_url($url, $component = -1) { return parse_url($url, $component); }
function current_user_can($cap) { return $GLOBALS['test_role'] === 'admin' && $cap === 'manage_options'; }
function plugin_basename($path) { return basename($path); }
function sanitize_title($text) { return strtolower(preg_replace('/[^a-z0-9-]+/i', '-', $text)); }
function set_url_scheme($url) { return $url; }
function add_action($hook, $callback, $priority = 10, ...$args) { $GLOBALS['test_hooks'][$hook][$priority][] = $callback; }
function add_filter(...$args) {}
function has_action($hook) { return !empty($GLOBALS['test_hooks'][$hook]); }
function register_activation_hook(...$args) {}
function register_deactivation_hook(...$args) {}
function _doing_it_wrong(...$args) { throw new RuntimeException('Incorrect WordPress API call'); }
function fire_hook($hook) {
    $callbacks = $GLOBALS['test_hooks'][$hook] ?? array();
    ksort($callbacks);
    foreach ($callbacks as $priority) foreach ($priority as $callback) call_user_func($callback);
}
require $argv[1]; // Actual menu registration, parent resolution and authorization functions.
require $argv[2] . '/sz-oktabit-xml.php';
fire_hook('admin_menu');
$parent = get_admin_page_parent();
$allowed = user_can_access_admin_page();
$page_hook = get_plugin_page_hook($plugin_page, $parent);
$callback_before_head = $page_hook ? has_action($page_hook) : false;
fire_hook('admin_head');
$callback_after_head = $page_hook ? has_action($page_hook) : false;
$visible = array_column($submenu['social-zeal'] ?? array(), 2);
echo json_encode(array('parent' => $parent, 'allowed' => $allowed, 'hook' => $page_hook,
    'callback_before_head' => (bool) $callback_before_head, 'callback_after_head' => (bool) $callback_after_head,
    'visible' => array_values($visible), 'role' => $test_role, 'page' => $plugin_page));
