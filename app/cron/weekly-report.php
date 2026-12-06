<?php
declare(strict_types=1);

/*
 * The weekly report, from a command line.
 *
 *   php app/cron/weekly-report.php
 *   php app/cron/weekly-report.php --force
 *   php app/cron/weekly-report.php --to=someone@example.com
 *   php app/cron/weekly-report.php --date=2026-10-25
 *   php app/cron/weekly-report.php --history
 *
 * The server this runs on today is Windows under BT-Panel, whose
 * scheduled tasks fetch an address rather than run a command, so the
 * Sunday send goes through public/report-run.php. This is here for a
 * person at a prompt, and for the day the host has a command line:
 * both reach the same ReportRunner, so neither can drift from the
 * other.
 *
 * It is outside public/, so it cannot be opened from a browser, and
 * it refuses to run any way but from the command line.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('NO_SESSION_REQUEST', true);

require __DIR__ . '/../bootstrap.php';

$args = [];

foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--([a-z]+)(?:=(.*))?$/', $arg, $m)) {
        $args[$m[1]] = $m[2] ?? '1';
    }
}

if (isset($args['history'])) {
    foreach (ReportRunner::history(10) as $r) {
        printf("%s  week %s  %s  %s\n", $r['at'], $r['week'],
            $r['sent'] ? 'SENT    ' : 'not sent', $r['why']);
    }
    exit;
}

try {
    /*
     * Where the figures come from.
     *
     * REPORT_SOURCE=office (OFFICE_REPORT_BASE + OFFICE_REPORT_TOKEN
     * set) reads the report as rendered by the live site, so the mail
     * always carries the same numbers the screens show. Anything else
     * builds from the database this container points at, which is the
     * original behaviour and the day-this-is-the-live-site behaviour.
     */
    $fromOffice = strtolower((string)Env::get('REPORT_SOURCE', 'db')) === 'office';

    $result = $fromOffice
        ? OfficeBridge::run(isset($args['force']), $args['to'] ?? null, $args['date'] ?? null)
        : ReportRunner::run(isset($args['force']), $args['to'] ?? null, $args['date'] ?? null);

    echo $result['sent'] ? "SENT\n" : "NOT SENT\n";
    echo '  week   ', $result['week'], PHP_EOL;
    echo '  reason ', $result['why'], PHP_EOL;
    echo '  units  ', $result['units'], PHP_EOL;

    if ($result['to']) {
        echo '  to     ', implode(', ', $result['to']), PHP_EOL;
    }

    if ($result['skipped']) {
        echo '  skipped ', implode(', ', $result['skipped']), PHP_EOL;
    }

    exit($result['sent'] ? 0 : 1);
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    exit(1);
}
