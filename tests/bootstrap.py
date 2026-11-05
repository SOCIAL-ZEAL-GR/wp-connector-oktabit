"""Check the real bootstrap in isolated PHP processes; no live WordPress required."""
import argparse
import json
import pathlib
import shutil
import subprocess
import tempfile

parser = argparse.ArgumentParser()
parser.add_argument('--php', default='php')
parser.add_argument('--source', default=None)
parser.add_argument('--domain', default='onething.gr')
args = parser.parse_args()
source = pathlib.Path(args.source) if args.source else pathlib.Path(__file__).resolve().parents[1] / 'src' / 'sz-oktabit-xml'
stub = r'''<?php
define('ABSPATH', __DIR__ . '/');
$notices = array();
$actions = array();
$menus = array();
$visible = array();
$menu = array();
function home_url($p = '') { return getenv('TEST_SITE') . $p; }
function wp_parse_url($url, $component = -1) { return parse_url($url, $component); }
function current_user_can($cap) { return true; }
function esc_html($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
function esc_url($s) { return esc_html($s); }
function admin_url($s = '') { return getenv('TEST_SITE') . '/wp-admin/' . $s; }
function register_activation_hook(...$args) {}
function register_deactivation_hook(...$args) {}
function add_filter(...$args) {}
function add_action($hook, $callback, ...$args) { $GLOBALS['actions'][$hook][] = $callback; if ($hook === 'admin_notices') $GLOBALS['notices'][] = $callback; }
function add_menu_page($title, $label, $cap, $slug, $callback, ...$args) { $GLOBALS['menus'][$slug] = $callback; $GLOBALS['menu'][] = array($label, $cap, $slug); }
function add_submenu_page($parent, $title, $label, $cap, $slug, $callback, ...$args) { $GLOBALS['menus'][$slug] = $callback; $GLOBALS['visible'][$parent][$slug] = $label; }
function remove_submenu_page($parent, $slug) { unset($GLOBALS['visible'][$parent][$slug]); }
function plugin_basename($s) { return basename($s); }
require __DIR__ . '/ENTRY';
ob_start(); foreach ($notices as $notice) $notice(); $message = ob_get_clean();
foreach ($actions['admin_menu'] ?? array() as $callback) $callback();
$registered_submenus = $visible;
foreach ($actions['admin_head'] ?? array() as $callback) $callback();
$hub = '';
if (class_exists('SZ_Oktabit_Bootstrap', false)) {
    SZ_Social_Zeal_Admin::boot(); // Repeated module boot must not duplicate the shared parent.
    ob_start(); call_user_func($menus['social-zeal']); $hub = ob_get_clean();
}
$diagnostics = '';
if (!class_exists('SZ_Oktabit_XML', false) && isset($menus['sz-oktabit'])) { ob_start(); call_user_func($menus['sz-oktabit']); $diagnostics = ob_get_clean(); }
$selection = array();
if (class_exists('SZ_Oktabit_Bootstrap', false)) {
    foreach (array('sz-oktabit', 'sz-oktabit-settings', 'sz-oktabit-logs', 'other-page') as $plugin_page) {
        $selection[$plugin_page] = array(SZ_Oktabit_Bootstrap::parent_file('original'), SZ_Oktabit_Bootstrap::submenu_file('original'));
    }
}
echo json_encode(array('runtime_loaded' => class_exists('SZ_Oktabit_XML', false), 'notice' => $message, 'menus' => array_keys($menus), 'registered_submenus' => $registered_submenus, 'visible' => $visible, 'top' => $menu, 'selection' => $selection, 'hub' => $hub, 'diagnostics' => $diagnostics));
'''
cases = [
    ('valid_root', 'https://onething.gr', None, True, 'sz-oktabit-xml.php'),
    ('valid_www', 'https://www.onething.gr', None, True, 'sz-oktabit-xml.php'),
    ('wrong_domain', 'https://other.gr', None, False, 'sz-oktabit-xml.php'),
    ('missing_verifier', 'https://onething.gr', 'license.php', False, 'sz-oktabit-xml.php'),
    ('missing_license', 'https://onething.gr', 'license.json', False, 'sz-oktabit-xml.php'),
    ('corrupt_license', 'https://onething.gr', 'corrupt_json', False, 'sz-oktabit-xml.php'),
    ('corrupt_verifier', 'https://onething.gr', 'corrupt_php', False, 'sz-oktabit-xml.php'),
    ('missing_runtime', 'https://onething.gr', 'protected-runtime.php', False, 'sz-oktabit-xml.php'),
    ('direct_runtime_wrong_domain', 'https://other.gr', None, False, 'protected-runtime.php'),
    ('direct_runtime_missing_verifier', 'https://onething.gr', 'license.php', False, 'protected-runtime.php'),
]
for name, site, mutation, expected, entry in cases:
    site = site.replace('onething.gr', args.domain)
    with tempfile.TemporaryDirectory(prefix='sz-bootstrap-') as folder:
        folder = pathlib.Path(folder)
        for file in source.iterdir():
            if file.is_file() and file.suffix in ('.php', '.json'):
                shutil.copy2(file, folder / file.name)
        if mutation in ('license.php', 'license.json', 'protected-runtime.php'):
            (folder / mutation).unlink()
        if mutation == 'corrupt_json':
            (folder / 'license.json').write_text('{broken')
        if mutation == 'corrupt_php':
            (folder / 'license.php').write_text('<?php syntax error !')
        harness = folder / 'check.php'
        harness.write_text(stub.replace('ENTRY', entry))
        import os
        result = subprocess.run([args.php, '-n', str(harness)], env={**os.environ, 'TEST_SITE': site}, capture_output=True, text=True, check=True)
        assert 'Warning:' not in result.stdout and 'Fatal error:' not in result.stdout, (name, result.stdout)
        output = json.loads(result.stdout)
        assert output['runtime_loaded'] is expected, (name, output)
        if entry == 'sz-oktabit-xml.php':
            assert set(output['menus']) == {'social-zeal', 'sz-oktabit', 'sz-oktabit-settings', 'sz-oktabit-logs'}, (name, output)
            assert set(output['registered_submenus']['social-zeal']) == {'social-zeal', 'sz-oktabit', 'sz-oktabit-settings', 'sz-oktabit-logs'}, (name, output)
            assert output['visible'] == {'social-zeal': {'social-zeal': 'Dashboard', 'sz-oktabit': 'Oktabit'}}, (name, output)
            assert len(output['top']) == 1 and output['top'][0][0] == 'SOCIAL-ZEAL.GR', name
            assert 'Άνοιγμα dashboard' in output['hub'] and 'page=sz-oktabit' in output['hub'], name
            for slug in ('sz-oktabit', 'sz-oktabit-settings', 'sz-oktabit-logs'):
                assert output['selection'][slug] == ['social-zeal', 'sz-oktabit'], name
            assert output['selection']['other-page'] == ['original', 'original'], name
            if not expected:
                assert output['notice'] and output['diagnostics'], name
                assert site in output['diagnostics'], name
                assert 'aria-label="Επιλογές Oktabit"' in output['diagnostics'], name
        print('PASS:', name)
