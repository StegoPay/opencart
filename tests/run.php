<?php
/**
 * Tests without OpenCart: the shared logic against fakes, then the OpenCart adapter against stand-ins for
 * OpenCart's DB, config, cache and checkout order model, on an in-memory SQLite database. Run: php tests/run.php
 */

error_reporting(E_ALL);
set_error_handler(function ($no, $str, $file, $line) { throw new ErrorException($str, 0, $no, $file, $line); });

$lib = __DIR__ . '/../stegopay/system/library/stegopay/';
foreach (['Money', 'Client', 'Store', 'Logic', 'OpenCartStore'] as $f) {
    require $lib . $f . '.php';
}

require __DIR__ . '/core.php';
require __DIR__ . '/adapter.php';

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
