<?php
/** Public, stable XML publication with atomic replacement and ten previous snapshots. */
defined('ABSPATH') || exit;

final class SZ_Oktabit_Files {
    const HISTORY_LIMIT = 10;

    public static function location() {
        $uploads = wp_upload_dir(null, false);
        if (!empty($uploads['error']) || empty($uploads['basedir']) || empty($uploads['baseurl'])) {
            return new WP_Error('uploads_unavailable', 'Ο φάκελος uploads δεν είναι διαθέσιμος. Το προηγούμενο XML διατηρήθηκε.');
        }
        $dir = rtrim($uploads['basedir'], '/\\') . '/xmls_oktabit';
        $url = rtrim($uploads['baseurl'], '/') . '/xmls_oktabit';
        return array('dir' => $dir, 'path' => $dir . '/oktabit.xml', 'url' => $url . '/oktabit.xml', 'baseurl' => $url);
    }

    public static function current_xml() {
        $location = self::location();
        if (is_wp_error($location)) return $location;
        if (!file_exists($location['path'])) return null;
        if (is_link($location['path']) || !is_readable($location['path'])) return new WP_Error('file_unreadable', 'Το αποθηκευμένο XML δεν είναι αναγνώσιμο ή είναι συμβολικός σύνδεσμος.');
        $xml = @file_get_contents($location['path'], false, null, 0, SZ_Oktabit_XML::MAX_BYTES + 1);
        if ($xml === false || strlen($xml) > SZ_Oktabit_XML::MAX_BYTES) return new WP_Error('file_unreadable', 'Το αποθηκευμένο XML δεν είναι αναγνώσιμο ή υπερβαίνει το επιτρεπόμενο μέγεθος.');
        return $xml;
    }

    public static function meta() {
        $xml = self::current_xml();
        if ($xml === null || is_wp_error($xml)) return null;
        $catalog = SZ_Oktabit_Catalog::parse($xml);
        if (is_wp_error($catalog)) return null;
        $location = self::location();
        return array('product_count' => $catalog['count'], 'created_at' => filemtime($location['path']), 'sha256' => $catalog['sha256'], 'bytes' => strlen($xml));
    }

    public static function history() {
        $location = self::location();
        if (is_wp_error($location) || !is_dir($location['dir'])) return array();
        $items = array();
        foreach (glob($location['dir'] . '/oktabit-*.xml') ?: array() as $path) {
            $name = basename($path);
            if (!preg_match('/\Aoktabit-\d{8}-\d{6}-[a-f0-9]{12}\.xml\z/', $name) || !is_file($path) || is_link($path)) continue;
            $items[] = array('name' => $name, 'path' => $path, 'url' => $location['baseurl'] . '/' . $name, 'created_at' => filemtime($path), 'bytes' => filesize($path));
        }
        usort($items, static function ($a, $b) {
            return strcmp($b['name'], $a['name']);
        });
        return $items;
    }

    public static function publish($xml) {
        $catalog = SZ_Oktabit_Catalog::parse($xml);
        if (is_wp_error($catalog)) return $catalog;
        if (strlen($xml) > SZ_Oktabit_XML::MAX_BYTES) return new WP_Error('too_large', 'Το νέο XML υπερβαίνει το όριο των 20 MiB.');
        $location = self::location();
        if (is_wp_error($location)) return $location;
        if (!is_dir($location['dir']) && !wp_mkdir_p($location['dir'])) return new WP_Error('file_directory', 'Δεν δημιουργήθηκε ο φάκελος xmls_oktabit. Ελέγξτε τα δικαιώματα uploads.');
        if (!is_writable($location['dir']) || is_link($location['path']) || (file_exists($location['path']) && !is_file($location['path']))) return new WP_Error('file_permissions', 'Ο φάκελος XML δεν είναι εγγράψιμος ή το oktabit.xml δεν είναι κανονικό αρχείο.');
        if (!file_exists($location['dir'] . '/index.html')) @file_put_contents($location['dir'] . '/index.html', '<!doctype html><title>XML files</title>', LOCK_EX);
        $temporary = $location['dir'] . '/.oktabit-' . bin2hex(random_bytes(12)) . '.tmp';
        $archive_temp = null;
        $archive_path = null;
        $published = false;
        try {
            $written = @file_put_contents($temporary, $xml, LOCK_EX);
            if ($written !== strlen($xml)) return new WP_Error('file_write', 'Αποτυχία εγγραφής προσωρινού XML. Το προηγούμενο αρχείο διατηρήθηκε.');
            if (!@chmod($temporary, 0644)) return new WP_Error('file_permissions', 'Δεν ορίστηκαν δικαιώματα ανάγνωσης στο νέο XML. Το προηγούμενο διατηρήθηκε.');
            if (file_exists($location['path'])) {
                $stamp = filemtime($location['path']);
                $clock = microtime(true);
                $second = (int) $clock;
                $microseconds = sprintf('%06d', (int) (($clock - $second) * 1000000));
                $name = 'oktabit-' . gmdate('Ymd-His', $second) . '-' . $microseconds . bin2hex(random_bytes(3)) . '.xml';
                $archive_path = $location['dir'] . '/' . $name;
                $archive_temp = $location['dir'] . '/.history-' . bin2hex(random_bytes(12)) . '.tmp';
                if (!@copy($location['path'], $archive_temp) || !@chmod($archive_temp, 0644) || !@touch($archive_temp, $stamp) || !@rename($archive_temp, $archive_path)) {
                    return new WP_Error('file_archive', 'Δεν αποθηκεύτηκε η προηγούμενη έκδοση XML. Το τρέχον αρχείο διατηρήθηκε.');
                }
            }
            // Same-directory rename keeps readers on either the complete old or complete new XML.
            if (!@rename($temporary, $location['path'])) return new WP_Error('file_replace', 'Δεν αντικαταστάθηκε το oktabit.xml. Το προηγούμενο αρχείο διατηρήθηκε.');
            $published = true;
            clearstatcache(true, $location['path']);
            $warnings = array();
            foreach (array_slice(self::history(), self::HISTORY_LIMIT) as $old) {
                if (!@unlink($old['path'])) $warnings[] = 'Δεν διαγράφηκε ένα παλιό αντίγραφο. Ελέγξτε τα δικαιώματα φακέλου.';
            }
            return array('url' => $location['url'], 'warnings' => array_values(array_unique($warnings)));
        } finally {
            if (file_exists($temporary)) @unlink($temporary);
            if ($archive_temp && file_exists($archive_temp)) @unlink($archive_temp);
            if (!$published && $archive_path && file_exists($archive_path)) @unlink($archive_path);
        }
    }
}
