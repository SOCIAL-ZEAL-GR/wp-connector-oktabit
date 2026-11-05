<?php
ob_start();
require __DIR__ . '/integration.php';
ob_end_clean();
$checks = 0;
$location = SZ_Oktabit_Files::location();
foreach (glob($location['dir'] . '/*') ?: array() as $path) if (is_file($path)) unlink($path);
check($location['url'] === 'https://onething.gr/wp-content/uploads/xmls_oktabit/oktabit.xml', 'Exact direct URL');
$url = $location['url'];
$versions = array();
for ($i = 0; $i < 15; ++$i) {
    $versions[$i] = fixture(array('A' => $i));
    $result = SZ_Oktabit_Files::publish($versions[$i]);
    check(!is_wp_error($result) && $result['url'] === $url, 'Stable URL across publication ' . $i);
    check(file_get_contents($location['path']) === $versions[$i], 'Published bytes are complete for version ' . $i);
}
$history = SZ_Oktabit_Files::history();
check(count($history) === 10, 'Exactly ten previous XMLs retained');
foreach ($history as $index => $file) {
    check(file_get_contents($file['path']) === $versions[13 - $index], 'History retains newest previous version in correct order');
}
$before_names = array_column($history, 'name');
check(is_wp_error(SZ_Oktabit_Files::publish('<root><broken>')), 'Malformed new file rejected');
check(file_get_contents($location['path']) === $versions[14], 'Malformed publication preserves current file');
check(array_column(SZ_Oktabit_Files::history(), 'name') === $before_names, 'Malformed publication does not rotate history');
file_put_contents($location['dir'] . '/unrelated.xml', 'user-owned-file');
SZ_Oktabit_Files::publish(fixture(array('A' => 15)));
check(file_get_contents($location['dir'] . '/unrelated.xml') === 'user-owned-file', 'Unrelated files never pruned');
check(count(SZ_Oktabit_Files::history()) === 10, 'Retention holds after extra update');
check(count(glob($location['dir'] . '/.oktabit-*.tmp') ?: array()) === 0 && count(glob($location['dir'] . '/.history-*.tmp') ?: array()) === 0, 'No staging files left');
$meta = SZ_Oktabit_Files::meta();
check($meta['product_count'] === 1 && $meta['sha256'] === hash('sha256', file_get_contents($location['path'])), 'Metadata matches actual published file');
$saved = file_get_contents($location['path']);
rename($location['path'], $location['path'] . '.safe');
mkdir($location['path']);
check(is_wp_error(SZ_Oktabit_Files::publish(fixture(array('A' => 16)))), 'Directory in place of XML handled cleanly');
rmdir($location['path']);
rename($location['path'] . '.safe', $location['path']);
check(file_get_contents($location['path']) === $saved, 'Publication path failure preserves old bytes');
echo 'PASS: ' . $checks . " physical XML/history assertions.\n";
