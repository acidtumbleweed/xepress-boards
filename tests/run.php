<?php
// Runs this plugin's tests inside an xepress checkout (they use xepress's own test harness):
//   php tests/run.php /path/to/xepress
// The test is copied into the checkout's tests/ for the run and removed afterwards.

$xepress = rtrim($argv[1] ?? '', '/');
if ($xepress === '' || !is_file("$xepress/vendor/bin/phpunit") || !is_file("$xepress/tests/TestCase.php"))
{
    fwrite(STDERR, "Usage: php tests/run.php /path/to/xepress (a checkout with `composer install` done)\n");
    exit(2);
}
$copy = "$xepress/tests/BoardsTest.php";
if (!copy(__DIR__ . '/BoardsTest.php', $copy))
    exit(1);
putenv('XEPRESS_BOARDS=' . dirname(__DIR__));
passthru('cd ' . escapeshellarg($xepress) . ' && php bin/xepress build >/dev/null && php vendor/bin/phpunit --filter BoardsTest', $status);
unlink($copy);
exit($status);
