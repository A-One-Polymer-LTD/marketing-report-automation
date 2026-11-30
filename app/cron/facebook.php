<?php
declare(strict_types=1);

/*
 * Facebook, on a timer. cPanel -> Cron Jobs -> every 5 minutes:
 *
 *   /usr/local/bin/php /home/apolyme1/mkt.a1polymer.net/app/cron/facebook.php
 *
 * Each run:
 *   1. posts what is due on the Pages connected in Setup (approved posts,
 *      and scheduled ones whose time has come)
 *   2. re-reads each connected Page's posts and numbers once an hour
 *
 * It is outside public/, so nobody can open it from a browser, and it
 * refuses to run any way but from the command line. Two runs never
 * overlap: a run that finds the last one still going leaves.
 *
 * Without this job the system still posts when someone approves, and
 * catches up whenever someone opens Digital Marketing -- the job only
 * means nothing waits for that.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Run from the command line (cPanel cron).\n");
}

define('NO_SESSION_REQUEST', true);
require __DIR__ . '/../bootstrap.php';

$lockFile = DigitalMedia::root() . '/.facebook-cron.lock';
$lock = fopen($lockFile, 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    echo date('c') . " the last run is still going\n";
    exit(0);
}

$started = microtime(true);
try {
    if (!FacebookGraph::installed()) {
        echo date('c') . " run database/023_facebook_direct.sql first\n";
        exit(0);
    }
    $posted = FacebookGraph::publishDue(20);
    $synced = FacebookGraph::sync(null, false, 55);
    printf("%s posted %d, failed %d; pages read %d, errors %d, not due %d (%.1fs)\n",
        date('c'), $posted['posted'], $posted['failed'], $synced['pages'], $synced['errors'], $synced['skipped'],
        microtime(true) - $started);
    foreach ($synced['details'] ?? [] as $page => $d) {
        if (!empty($d['error'])) echo "  $page: {$d['error']}\n";
    }
} catch (Throwable $e) {
    echo date('c') . ' ' . get_class($e) . ': ' . $e->getMessage() . "\n";
    error_log('cron/facebook.php: ' . $e->getMessage());
    exit(1);
} finally {
    flock($lock, LOCK_UN);
    fclose($lock);
}
