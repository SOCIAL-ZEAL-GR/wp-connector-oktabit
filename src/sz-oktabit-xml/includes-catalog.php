<?php
/** XML validation and comparison. No credentials or network calls. */
defined('ABSPATH') || exit;

final class SZ_Oktabit_Catalog {
    public static function parse($xml) {
        if (!is_string($xml) || $xml === '' || preg_match('/<!\s*(DOCTYPE|ENTITY)\b/i', $xml)) {
            return new WP_Error('invalid_xml', 'Το αρχείο είναι κενό ή περιέχει μη επιτρεπόμενο ορισμό XML.');
        }
        if (!function_exists('simplexml_load_string')) {
            return new WP_Error('missing_xml', 'Απαιτείται η επέκταση PHP SimpleXML.');
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $root = simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA);
            if ($root === false || $root->getName() !== 'root') {
                return new WP_Error('invalid_xml', 'Δεν επιστράφηκε έγκυρος XML κατάλογος Oktabit. Το προηγούμενο αρχείο διατηρήθηκε.');
            }
            $index = array();
            foreach ($root->children() as $item) {
                if ($item->getName() !== 'item') {
                    return new WP_Error('invalid_schema', 'Ο κατάλογος περιέχει μη αναμενόμενα στοιχεία.');
                }
                $code = trim((string) $item->product_code);
                if ($code === '') {
                    return new WP_Error('missing_code', 'Βρέθηκε προϊόν χωρίς product_code. Το προηγούμενο XML διατηρήθηκε.');
                }
                // Prefix avoids numeric PHP array keys and preserves identifiers exactly.
                $key = 'code:' . $code;
                if (isset($index[$key])) {
                    return new WP_Error('duplicate_code', 'Βρέθηκαν διπλοί κωδικοί product_code. Το προηγούμενο XML διατηρήθηκε.');
                }
                $index[$key] = hash('sha256', wp_json_encode(self::canonical($item), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            }
            if (!$index) {
                return new WP_Error('empty_catalog', 'Το API επέστρεψε μηδενικά προϊόντα. Για προστασία διατηρήθηκε το προηγούμενο XML.');
            }
            ksort($index, SORT_STRING);
            return array('count' => count($index), 'index' => $index, 'sha256' => hash('sha256', $xml));
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private static function canonical($node) {
        $attributes = array();
        foreach ($node->attributes() as $key => $value) {
            $attributes[$key] = (string) $value;
        }
        ksort($attributes, SORT_STRING);
        $children = array();
        foreach ($node->children() as $child) {
            $name = $child->getName();
            if (!isset($children[$name])) {
                $children[$name] = array();
            }
            $children[$name][] = self::canonical($child);
        }
        ksort($children, SORT_STRING);
        return array('attributes' => $attributes, 'text' => trim((string) $node), 'children' => $children);
    }

    public static function diff($old, $new, $initial = false) {
        if ($initial) {
            return array('initial' => true, 'added' => null, 'removed' => null, 'changed' => null);
        }
        $changed = 0;
        foreach (array_intersect_key($new, $old) as $key => $hash) {
            if ($old[$key] !== $hash) {
                ++$changed;
            }
        }
        return array(
            'initial' => false,
            'added' => count(array_diff_key($new, $old)),
            'removed' => count(array_diff_key($old, $new)),
            'changed' => $changed,
        );
    }
}
