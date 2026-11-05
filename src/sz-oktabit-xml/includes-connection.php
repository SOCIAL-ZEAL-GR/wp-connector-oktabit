<?php
/** Social-Zeal installation reporting client. Private master source for future encoding. */
defined('ABSPATH') || exit;

final class SZ_Oktabit_Connection {
    const ENDPOINT = 'https://social-zeal.gr/wp-json/social-zeal/v1/installations/heartbeat';
    const CRON = 'sz_oktabit_registry_heartbeat';
    const STATE = 'sz_oktabit_registry_state';

    public static function boot() {
        add_action('init', array(__CLASS__, 'ensure_schedule'));
        add_action(self::CRON, array(__CLASS__, 'scheduled_report'));
        add_action('wp_ajax_sz_oktabit_connect', array(__CLASS__, 'ajax_report'));
    }

    public static function ensure_schedule() {
        $settings = SZ_Oktabit_XML::settings();
        if (!$settings['registry_enabled']) {
            if (wp_next_scheduled(self::CRON)) {
                wp_clear_scheduled_hook(self::CRON);
            }
            return;
        }
        if (!wp_next_scheduled(self::CRON)) {
            wp_schedule_event(time() + 30, 'daily', self::CRON);
        }
    }

    public static function scheduled_report() {
        self::report('heartbeat');
    }

    public static function stop() {
        self::report('deactivated', 3);
        wp_clear_scheduled_hook(self::CRON);
    }

    public static function payload($event) {
        global $wpdb;
        $identity = get_option(SZ_Oktabit_XML::IDENTITY, array());
        $site = untrailingslashit(home_url('/'));
        $id = isset($identity['installation_id']) ? $identity['installation_id'] : '';
        if (!$id) {
            return new WP_Error('missing_identity', 'Δεν υπάρχει ταυτότητα εγκατάστασης. Απενεργοποιήστε και ενεργοποιήστε ξανά το plugin.');
        }
        $feed = SZ_Oktabit_Files::meta();
        return array(
            'protocol_version' => 1,
            'request_id' => wp_generate_uuid4(),
            'product_id' => SZ_Oktabit_XML::PRODUCT,
            'plugin_version' => SZ_Oktabit_XML::VERSION,
            'installation_id' => $id,
            'site_instance_id' => hash('sha256', $id . '|' . $site),
            'site_url' => $site,
            'first_site_url' => isset($identity['first_site_url']) ? $identity['first_site_url'] : null,
            'event' => $event,
            'plugin_active' => $event !== 'deactivated',
            'reported_at_utc' => gmdate('c'),
            'installed_at_utc' => isset($identity['installed_at']) ? gmdate('c', $identity['installed_at']) : null,
            'xml_product_count' => $feed ? (int) $feed['product_count'] : null,
            'xml_updated_at_utc' => $feed ? gmdate('c', (int) $feed['created_at']) : null,
        );
    }

    private static function state($status, $message, $extra = array()) {
        $previous = get_option(self::STATE, array());
        $state = array_merge(array(
            'status' => $status, 'message' => $message, 'last_attempt_at' => time(),
            'last_success_at' => isset($previous['last_success_at']) ? $previous['last_success_at'] : null,
            'license_status' => 'unknown',
        ), $extra);
        update_option(self::STATE, $state, false);
        return $state;
    }

    public static function report($event = 'manual', $timeout = 10) {
        $settings = SZ_Oktabit_XML::settings();
        if (!$settings['registry_enabled']) {
            return new WP_Error('reporting_disabled', 'Ενεργοποιήστε και αποθηκεύστε πρώτα τη σύνδεση Social-Zeal στις Ρυθμίσεις.');
        }
        $payload = self::payload($event);
        if (is_wp_error($payload)) {
            return $payload;
        }
        $headers = array('Content-Type' => 'application/json; charset=UTF-8', 'Accept' => 'application/json');
        if ($settings['license_key'] !== '') {
            $headers['Authorization'] = 'Bearer ' . $settings['license_key'];
        }
        $response = wp_safe_remote_post(self::ENDPOINT, array(
            'headers' => $headers, 'body' => wp_json_encode($payload),
            'timeout' => max(1, min(10, (int) $timeout)), 'redirection' => 0, 'sslverify' => true,
            'limit_response_size' => 65536, 'data_format' => 'body',
        ));
        if (is_wp_error($response)) {
            self::state('unreachable', 'Δεν ήταν δυνατή η επικοινωνία με το Social-Zeal. Η γέφυρα XML συνεχίζει να λειτουργεί.');
            return new WP_Error('registry_network', 'Η κεντρική υπηρεσία δεν είναι προσβάσιμη. Η γέφυρα XML συνεχίζει κανονικά.');
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code === 404 || $code === 503) {
            self::state('pending', 'Η κεντρική υπηρεσία δεν είναι ακόμη διαθέσιμη. Θα επαναληφθεί η επικοινωνία αυτόματα.', array('http_status' => $code));
            return new WP_Error('registry_pending', 'Αναμονή κεντρικού μηχανισμού Social-Zeal. Θα γίνει νέα αυτόματη προσπάθεια, χωρίς επίδραση στο XML.');
        }
        if ($code !== 200) {
            self::state('rejected', 'Η κεντρική υπηρεσία επέστρεψε HTTP ' . $code . '. Η άδεια δεν επιβεβαιώθηκε.', array('http_status' => $code));
            return new WP_Error('registry_http', 'Η κεντρική υπηρεσία επέστρεψε HTTP ' . $code . '. Η άδεια δεν επιβεβαιώθηκε.');
        }
        $data = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($data) || !isset($data['protocol_version'], $data['request_id'], $data['product_id'], $data['site_instance_id'], $data['registered'])
            || $data['protocol_version'] !== 1 || $data['registered'] !== true
            || $data['request_id'] !== $payload['request_id'] || $data['product_id'] !== $payload['product_id']
            || $data['site_instance_id'] !== $payload['site_instance_id']) {
            self::state('invalid_response', 'Λήφθηκε μη αναμενόμενη απόκριση. Η εγκατάσταση δεν θεωρείται καταχωρισμένη.');
            return new WP_Error('registry_protocol', 'Η υπηρεσία δεν απάντησε με το αναμενόμενο πρωτόκολλο καταχώρισης.');
        }
        $license = isset($data['license_status']) && in_array($data['license_status'], array('unconfigured', 'pending', 'active', 'expired', 'revoked', 'domain_mismatch'), true) ? $data['license_status'] : 'unknown';
        if ($settings['license_key'] === '') {
            $license = 'unconfigured';
        } elseif ($license === 'active' && (!isset($data['licensed_site_url']) || !is_string($data['licensed_site_url']) || untrailingslashit($data['licensed_site_url']) !== $payload['site_url'])) {
            $license = 'domain_mismatch';
        }
        self::state('registered', 'Η εγκατάσταση καταχωρίστηκε στην κεντρική υπηρεσία.', array('last_success_at' => time(), 'license_status' => $license, 'http_status' => 200));
        return array('message' => 'Επιτυχής καταχώριση εγκατάστασης. Κατάσταση άδειας: ' . self::license_label($license) . '.');
    }

    public static function license_label($status) {
        $labels = array('unknown' => 'Δεν έχει επιβεβαιωθεί', 'unconfigured' => 'Δεν έχει οριστεί κλειδί', 'pending' => 'Σε αναμονή', 'active' => 'Επιβεβαιωμένη για το συγκεκριμένο URL', 'expired' => 'Ληγμένη', 'revoked' => 'Ανακληθείσα', 'domain_mismatch' => 'Το URL δεν αντιστοιχεί στην άδεια');
        return isset($labels[$status]) ? $labels[$status] : $labels['unknown'];
    }

    public static function ajax_report() {
        if (!current_user_can('manage_options')) {
            wp_die('Δεν έχετε δικαίωμα πρόσβασης.', '', array('response' => 403));
        }
        check_ajax_referer('sz_oktabit_ajax', 'nonce');
        $result = self::report('manual');
        if (is_wp_error($result)) {
            wp_send_json_error(array('message' => $result->get_error_message()));
        }
        wp_send_json_success($result);
    }

    public static function render_fields($settings) {
        echo '<hr><h2>Σύνδεση Social-Zeal / Άδεια</h2><p><label><input type="checkbox" name="registry_enabled" value="1" ' . checked($settings['registry_enabled'], 1, false) . '> Ενεργοποίηση αναφοράς εγκατάστασης στη Social-Zeal</label></p><p class="description">Αποστέλλονται στο social-zeal.gr: URL site, UUID εγκατάστασης, έκδοση plugin, κατάσταση ενεργοποίησης, ημερομηνία και πλήθος προϊόντων του τελευταίου XML. Δεν αποστέλλονται το API Key της Oktabit, το περιεχόμενο XML ή στοιχεία χρηστών. Γίνεται επικοινωνία περίπου κάθε 24 ώρες μέσω WP-Cron και προσπάθεια κατά την απενεργοποίηση. Όταν είναι ανενεργή η επιλογή δεν γίνεται επικοινωνία.</p>';
        $mask = strlen($settings['license_key']) >= 12 ? substr($settings['license_key'], 0, 5) . '********' . substr($settings['license_key'], -5) : ($settings['license_key'] ? '********' : 'Δεν έχει οριστεί');
        echo '<p>License Key Social-Zeal: <code>' . esc_html($mask) . '</code></p><p><label for="sz-license-key">Νέο License Key </label><input type="password" id="sz-license-key" name="license_key" class="regular-text" value="" autocomplete="new-password"></p><p class="description">Ξεχωριστό από το API Key Oktabit. Κενό πεδίο διατηρεί το υπάρχον.</p><p><label><input type="checkbox" name="clear_license_key" value="1"> Αφαίρεση αποθηκευμένου License Key</label></p><p><strong>Η κεντρική αναφορά δεν μπλοκάρει τη λειτουργία XML· η τοπική υπογεγραμμένη άδεια ελέγχεται χωριστά.</strong> Ο κεντρικός μηχανισμός δεν έχει ακόμη υλοποιηθεί. Αποθηκεύστε την επιλογή για να προγραμματιστούν οι προσπάθειες σύνδεσης.</p>';
    }

    public static function render_status($enabled) {
        $state = get_option(self::STATE, array());
        $message = !$enabled ? 'Η αναφορά εγκατάστασης είναι απενεργοποιημένη.' : (isset($state['message']) ? $state['message'] : 'Έτοιμο για πρώτη επικοινωνία.');
        $when = isset($state['last_success_at']) && $state['last_success_at'] ? wp_date('d/m/Y H:i:s', $state['last_success_at'], wp_timezone()) : 'Δεν έχει επιβεβαιωθεί επικοινωνία';
        echo '<p><strong>' . esc_html($message) . '</strong></p><p>Τελευταία επιβεβαιωμένη επικοινωνία: ' . esc_html($when) . '<br>Άδεια (τελευταία απάντηση): ' . esc_html(self::license_label(isset($state['license_status']) ? $state['license_status'] : 'unknown')) . '</p><p><button type="button" class="button sz-action" data-task="connect">Επικοινωνία τώρα</button></p>';
    }
}
