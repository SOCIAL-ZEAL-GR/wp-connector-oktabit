<?php
/** Shared local Social-Zeal admin hub. Other bridges can register their own module. */
defined('ABSPATH') || exit;

if (!class_exists('SZ_Social_Zeal_Admin', false)) {
final class SZ_Social_Zeal_Admin {
    const SLUG = 'social-zeal';
    private static $booted = false;
    private static $modules = array();

    public static function boot() {
        if (self::$booted) return;
        self::$booted = true;
        add_action('admin_menu', array(__CLASS__, 'menu'), 9);
    }

    public static function register_module($slug, $module) {
        self::$modules[$slug] = $module;
    }

    public static function menu() {
        global $menu;
        $exists = false;
        foreach ((array) $menu as $item) {
            if (isset($item[2]) && $item[2] === self::SLUG) { $exists = true; break; }
        }
        if (!$exists) {
            add_menu_page('SOCIAL-ZEAL.GR', 'SOCIAL-ZEAL.GR', 'manage_options', self::SLUG, array(__CLASS__, 'dashboard'), 'dashicons-admin-generic', 58);
            add_submenu_page(self::SLUG, 'SOCIAL-ZEAL.GR — Dashboard', 'Dashboard', 'manage_options', self::SLUG, array(__CLASS__, 'dashboard'));
        }
    }

    public static function dashboard() {
        if (!current_user_can('manage_options')) wp_die('Δεν έχετε δικαίωμα πρόσβασης.', '', array('response' => 403));
        echo '<div class="wrap sz-oktabit"><div class="sz-heading"><div><span class="sz-brand">SOCIAL-ZEAL.GR</span><h1>Οι γέφυρές σας</h1><p>Διαχειριστείτε τις εγκατεστημένες γέφυρες Social-Zeal από ένα σημείο.</p></div><a href="https://social-zeal.gr" target="_blank" rel="noopener noreferrer">Υποστήριξη ↗</a></div><div class="sz-module-grid">';
        foreach (self::$modules as $slug => $module) {
            echo '<section class="sz-card sz-module"><div class="sz-module-heading"><span class="sz-module-icon dashicons dashicons-database-import" aria-hidden="true"></span><span class="sz-version">v' . esc_html($module['version']) . '</span></div><h2>' . esc_html($module['title']) . '</h2><p>' . esc_html($module['description']) . '</p><a class="button button-primary" href="' . esc_url(admin_url('admin.php?page=' . $slug)) . '">Άνοιγμα dashboard</a></section>';
        }
        echo '</div><p class="sz-footer">Developed by <a href="https://social-zeal.gr" target="_blank" rel="noopener noreferrer">SOCIAL-ZEAL.GR</a></p></div>';
    }

    public static function tabs($pages, $active) {
        echo '<nav class="sz-tabs" aria-label="Επιλογές Oktabit">';
        foreach ($pages as $slug => $label) {
            echo '<a class="sz-tab' . ($active === $slug ? ' sz-tab-active' : '') . '"' . ($active === $slug ? ' aria-current="page"' : '') . ' href="' . esc_url(admin_url('admin.php?page=' . $slug)) . '">' . esc_html($label) . '</a>';
        }
        echo '</nav>';
    }
}
}
