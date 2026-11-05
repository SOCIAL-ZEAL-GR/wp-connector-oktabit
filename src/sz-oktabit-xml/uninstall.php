<?php
defined('WP_UNINSTALL_PLUGIN') || exit;
$settings = get_option('sz_oktabit_settings', array());
if (!empty($settings['delete_on_uninstall'])) {
    global $wpdb;
    $wpdb->query('DROP TABLE IF EXISTS ' . $wpdb->prefix . 'sz_oktabit_feed');
    $wpdb->query('DROP TABLE IF EXISTS ' . $wpdb->prefix . 'sz_oktabit_logs');
    delete_option('sz_oktabit_settings');
    delete_option('sz_oktabit_identity');
    delete_option('sz_oktabit_run_lock');
    delete_option('sz_oktabit_registry_state');
    $uploads = wp_upload_dir(null, false);
    if (empty($uploads['error']) && !empty($uploads['basedir'])) {
        $dir = rtrim($uploads['basedir'], '/\\') . '/xmls_oktabit';
        if (is_dir($dir)) {
            foreach (array_merge(glob($dir . '/*.xml') ?: array(), glob($dir . '/.oktabit-*.tmp') ?: array(), glob($dir . '/.history-*.tmp') ?: array()) as $path) {
                $name = basename($path);
                if ($name === 'oktabit.xml' || preg_match('/\Aoktabit-\d{8}-\d{6}-[a-f0-9]{12}\.xml\z/', $name) || preg_match('/\A\.(oktabit|history)-[a-f0-9]{24}\.tmp\z/', $name)) {
                    if (is_file($path) || is_link($path)) @unlink($path);
                }
            }
            $index = $dir . '/index.html';
            if (is_file($index) && file_get_contents($index) === '<!doctype html><title>XML files</title>') @unlink($index);
            if (count(glob($dir . '/*') ?: array()) === 0) @rmdir($dir);
        }
    }

}
wp_clear_scheduled_hook('sz_oktabit_refresh');

wp_clear_scheduled_hook('sz_oktabit_registry_heartbeat');
