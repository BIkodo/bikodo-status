<?php
/* One round of checks. Every minute:  * * * * * php /path/to/cron.php
 * Without command line access:        https://status.example.com/cron.php?key=YOUR_KEY   (the key is in the settings) */
declare(strict_types=1);
use BikodoStatus\{App, Checker};
require __DIR__ . '/src/bootstrap.php';
if (!App::installed()) { exit("Not installed yet\n"); }
if (PHP_SAPI !== 'cli') {
    header('Content-Type: text/plain');
    if (!hash_equals(App::get('cron_key'), (string) ($_GET['key'] ?? ''))) { http_response_code(403); exit("Wrong key\n"); }
}
set_time_limit(300);
$n = Checker::run();
echo $n < 0 ? "The previous round is still running\n" : "Checked: $n\n";
