<?php
/** Static rendering of actual admin callbacks with simulated WordPress adapters. */
$render_page = $argv[1] ?? 'overview';
$render_per_page = $argv[2] ?? '';
$render_number = $argv[3] ?? 1;
$argv = array($argv[0]);
ob_start();
require __DIR__ . '/integration.php';
ob_end_clean();
function esc_html($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
function esc_attr($s) { return esc_html($s); }
function esc_url($s) { return esc_html($s); }
function admin_url($s = '') { return 'https://demo.example.test/wp-admin/' . $s; }
function wp_next_scheduled($hook) { return time() + 43200; }
function wp_date($format, $timestamp, $timezone) { return (new DateTimeImmutable('@' . $timestamp))->setTimezone($timezone)->format($format); }
function wp_timezone() { return new DateTimeZone('Europe/Athens'); }
function wp_timezone_string() { return 'Europe/Athens'; }
function number_format_i18n($number, $decimals = 0) { return number_format((float) $number, $decimals, ',', '.'); }
function size_format($bytes, $decimals) { return round($bytes / 1024 / 1024, $decimals) . ' MB'; }
function wp_nonce_url($url, $action) { return $url . '&_wpnonce=demo-nonce'; }
function add_query_arg($args, $url) { return $url . (strpos($url, '?') === false ? '?' : '&') . http_build_query($args); }
function absint($v) { return abs((int) $v); }
function untrailingslashit($v) { return rtrim($v, '/\\'); }
function sanitize_key($s) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower($s)); }
function checked($a, $b, $echo) { return $a == $b ? 'checked="checked"' : ''; }
function selected($a, $b, $echo) { return $a == $b ? 'selected="selected"' : ''; }
function wp_nonce_field($action) { echo '<input type="hidden" name="_wpnonce" value="demo-nonce">'; }
function submit_button($text) { echo '<p><button class="button button-primary">' . esc_html($text) . '</button></p>'; }
function wp_kses_post($s) { return $s; }
function paginate_links($args) { return '<span>Σελίδα ' . $args['current'] . ' / ' . $args['total'] . '</span>'; }
function get_current_user_id() { return 1; }
function get_user_meta($id, $key, $single) { return $GLOBALS['test_per_page'] ?? ''; }
function update_user_meta($id, $key, $value) { $GLOBALS['test_per_page'] = $value; }
function add_menu_page($title, $label, $cap, $slug, $callback, ...$args) { $GLOBALS['preview_top'][$slug] = $label; }
function add_submenu_page($parent, $title, $label, $cap, $slug, $callback, ...$args) { $GLOBALS['preview_sub'][$parent][$slug] = $label; }
function remove_submenu_page($parent, $slug) { unset($GLOBALS['preview_sub'][$parent][$slug]); }
update_option(SZ_Oktabit_XML::OPTION, array('api_key' => 'test-key-1234567890', 'feed_token' => str_repeat('b', 64), 'license_key' => 'license-secret-1234567890', 'enabled' => 1, 'minutes' => 720));
update_option(SZ_Oktabit_XML::IDENTITY, array('installation_id' => 'f538491c-3228-4a07-a997-000000000001', 'first_site_url' => home_url('/'), 'installed_at' => time()));
$demo_products = array();
for ($i = 1; $i <= 258; ++$i) $demo_products['DEMO-' . str_pad($i, 3, '0', STR_PAD_LEFT)] = 100 + $i;
SZ_Oktabit_Files::publish(fixture($demo_products));
$wpdb->logs = array(array('created_at' => time(), 'status' => 'success', 'message' => 'Το XML ενημερώθηκε επιτυχώς. Αυτόματη εκτέλεση.', 'total' => 258, 'added' => 20, 'removed' => 3, 'changed' => 8, 'bytes' => 32000, 'duration_ms' => 25800));
$GLOBALS['test_admin'] = true;
$page = $render_page;
$plugin_page = array('hub' => 'social-zeal', 'overview' => 'sz-oktabit', 'settings' => 'sz-oktabit-settings', 'logs' => 'sz-oktabit-logs')[$page] ?? 'sz-oktabit';
$_GET = array();
if ($page === 'logs') {
    $sample = end($wpdb->logs);
    $wpdb->logs = array();
    for ($i = 0; $i < 135; ++$i) { $wpdb->logs[] = array_merge($sample, array('created_at' => time() - (135 - $i) * 43200)); }
    if ($render_per_page !== '') $_GET['sz_per_page'] = $render_per_page;
    $_GET['sz_page'] = $render_number;
}
SZ_Social_Zeal_Admin::menu();
SZ_Oktabit_Bootstrap::menu();
SZ_Oktabit_Bootstrap::hide_secondary_menu();
$css = file_get_contents(__DIR__ . '/../src/sz-oktabit-xml/assets/admin.css');
echo '<!doctype html><html lang="el"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Oktabit XML admin QA</title><style>body{font:14px system-ui;background:#f0f0f1;margin:28px}h1,h2{line-height:1.4}a{color:#1761c4}input,select{padding:8px;border:1px solid #8c8f94;border-radius:4px;max-width:100%;box-sizing:border-box}.button{display:inline-block;padding:8px 12px;background:#fff;color:#1761c4;border:1px solid #1761c4;border-radius:4px;text-decoration:none;cursor:pointer}.button-primary{background:#1761c4;color:white}.regular-text{width:390px}.large-text{width:100%}.widefat{width:100%;border-collapse:collapse;text-align:left}.striped tr:nth-child(even){background:#f7f9fc}code{font-family:monospace}.notice{padding:8px 15px;background:white}.notice-error{border-left:4px solid #b32d2e}' . $css . '</style><body>';
echo '<style>body{margin:0;color:#1d2327;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif}.preview-bar{height:32px;position:fixed;top:0;left:0;right:0;background:#1d2327;color:#e3e5e8;display:flex;align-items:center;gap:20px;padding:0 16px;z-index:10;font-size:13px}.preview-bar small{margin-left:auto;color:#c3c4c7}.preview-w{font-family:Georgia,serif;font-weight:bold;border:1px solid #c3c4c7;border-radius:50%;width:20px;height:20px;text-align:center;line-height:20px}.preview-sidebar{position:fixed;top:32px;left:0;bottom:0;width:180px;background:#1d2327;color:#c3c4c7;padding-top:14px;font-size:13px}.preview-item{padding:11px 14px;display:block;color:#c3c4c7;text-decoration:none}.preview-item span{display:inline-block;width:24px;color:#9ca3a9}.preview-divider{height:15px}.preview-current{background:#2271b1;color:#fff;font-weight:600}.preview-current span{color:#fff}.preview-sub{background:#2c3338;padding:8px 0}.preview-sub a{display:block;padding:9px 18px;color:#c3c4c7;text-decoration:none}.preview-sub a.selected{color:#fff;font-weight:600}.preview-main{margin-left:180px;padding:32px 28px 30px}.preview-label{font-size:12px;color:#657287;padding:16px 0 0}.sz-heading{padding-top:18px}.preview-sidebar .preview-current{margin-top:5px}.sz-module-icon{font-family:inherit;text-align:center}.sz-module-icon:before{content:"↻"}.widefat th{background:#f7f9fc}@media(max-width:760px){.preview-sidebar{width:150px}.preview-main{margin-left:150px;padding-left:16px;padding-right:16px}.preview-bar{gap:10px}.preview-bar small{font-size:11px}}</style>';
echo '<div class="preview-bar"><span class="preview-w">W</span><span>Προεπισκόπηση WordPress</span><span>+ Νέο</span><small>Διαχειριστής · SOCIAL-ZEAL.GR</small></div><aside class="preview-sidebar"><div class="preview-item"><span>▦</span> Πίνακας ελέγχου</div><div class="preview-divider"></div><div class="preview-item"><span>▤</span> Άρθρα</div><div class="preview-item"><span>▧</span> Πολυμέσα</div><div class="preview-item"><span>▱</span> Σελίδες</div><div class="preview-item"><span>◉</span> Σχόλια</div><div class="preview-divider"></div><div class="preview-item"><span>▣</span> WooCommerce</div><div class="preview-item"><span>◇</span> Προϊόντα</div><div class="preview-divider"></div>';
foreach ($GLOBALS['preview_top'] as $slug => $label) {
    echo '<a class="preview-item preview-current" href="' . esc_url(admin_url('admin.php?page=' . $slug)) . '"><span>⚙</span> ' . esc_html($label) . '</a><div class="preview-sub">';
    foreach ($GLOBALS['preview_sub'][$slug] ?? array() as $child => $child_label) echo '<a' . (($page === 'hub' ? $child === 'social-zeal' : $child === 'sz-oktabit') ? ' class="selected"' : '') . ' href="' . esc_url(admin_url('admin.php?page=' . $child)) . '">' . esc_html($child_label) . '</a>';
    echo '</div>';
}
echo '<div class="preview-divider"></div><div class="preview-item"><span>◈</span> Εμφάνιση</div><div class="preview-item"><span>⌘</span> Πρόσθετα</div><div class="preview-item"><span>♙</span> Χρήστες</div><div class="preview-item"><span>⚒</span> Εργαλεία</div><div class="preview-item"><span>⚙</span> Ρυθμίσεις</div></aside><main class="preview-main"><div class="preview-label">Προεπισκόπηση νέας δομής · Ενδεικτικά δεδομένα</div>';
if ($page === 'hub') SZ_Social_Zeal_Admin::dashboard();
elseif ($page === 'settings') SZ_Oktabit_XML::settings_page();
elseif ($page === 'logs') SZ_Oktabit_XML::logs_page();
else SZ_Oktabit_XML::overview();
echo '</main></body></html>';
