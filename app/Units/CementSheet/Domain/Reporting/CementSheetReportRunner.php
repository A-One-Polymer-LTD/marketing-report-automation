<?php
declare(strict_types=1);

/*
 * Anwar Cement Sheet's own copy of ReportRunner.
 *
 * One of four. The same class exists under app/Units/Cement,
 * app/Units/CementSheet and app/Units/Ispat, and the shared original
 * is still at app/app/Domain\Reporting\ReportRunner.php. They were identical the day this
 * was generated and are expected to diverge: this is the file to edit
 * to change how Anwar Cement Sheet behaves, and editing it cannot affect
 * another unit.
 *
 * Nothing calls CementSheetReportRunner by name. The autoloader loads it for a
 * Anwar Cement Sheet session and aliases it to ReportRunner, so every existing
 * call site reaches this copy unchanged -- see the autoloader note in
 * app/bootstrap.php and docs/structure.md.
 *
 * The cost is the obvious one: a fault in logic all four units share
 * has to be fixed here and in the other three. Check the siblings
 * before assuming a fix is finished.
 */

/**
 * Running the weekly report: gather, render, send, and remember.
 *
 * ReportData gathers, ReportMail renders, Mailer sends. This decides
 * whether to, who to, and what to write down afterwards.
 *
 * IT REFUSES TO SEND THE SAME WEEK TWICE
 *
 * A scheduled task that is asked to fetch a URL will sometimes fetch
 * it twice -- a retry after a timeout that had in fact succeeded, a
 * second schedule somebody added and forgot. Two identical reports on
 * one Sunday teach people the mail is noise. So the week that was
 * sent is written down, and a second run for the same week does
 * nothing and says so. --force overrides it, which is what testing
 * needs.
 *
 * WHAT IT WRITES DOWN
 *
 * One line per run in storage/report-log.json: the week, when, to
 * whom, and what went wrong if anything. storage/ is outside the
 * document root and refused by its own .htaccess, so it is not
 * readable over the web. Nobody watches a cron; the only way anyone
 * learns it has been failing since September is if it kept a note.
 */
final class CementSheetReportRunner
{
    /** How many past runs the log keeps. */
    private const KEEP = 60;

    /**
     * REPORT_TEST_TO: while it holds an address, EVERY edition goes
     * there and nowhere else.
     *
     * The official account and the real list are for the scheduled
     * Sunday run. A test reaching ten marketing staff is not
     * undoable, and a report arriving on a Wednesday -- or twice --
     * teaches people the Sunday mail is noise.
     *
     * A convention would not be enough. Somebody will eventually
     * fetch the address without &html=1 to see what happens, and the
     * answer should not be "it mailed everybody". So the redirect is
     * in the code, it applies to every edition including the copies,
     * and the only way past it is to clear the setting deliberately.
     */
    private const TEST_KEY = 'REPORT_TEST_TO';

    /**
     * Build and send everything due this week.
     *
     * Two editions go out. One covers all four companies and goes to
     * management; one covers a single company and goes to the people
     * in it. The second is built per company rather than rendered
     * per company -- see CementSheetReportData::build() -- so one company's
     * mail cannot contain another's figures even if the template is
     * wrong.
     *
     * A company with no address configured is skipped silently. That
     * is how the editions are switched on one at a time while they
     * are being checked.
     *
     * @param  bool    $force   send even if this week has gone already
     * @param  ?string $only    send everything to this address instead (testing)
     * @param  ?string $runDate pretend it is this day (testing)
     */
    public static function run(bool $force = false, ?string $only = null, ?string $runDate = null): array
    {
        $runDate = $runDate ?? date('Y-m-d');
        $week    = CementSheetReportData::weekFor($runDate);

        /*
         * A run that decides NOT to send is still a run, and is
         * written down as one.
         *
         * These two used to return without a word, so the log could
         * not tell "it ran and declined" from "it never ran at all".
         * Which is the only question worth asking of a schedule
         * nobody is watching.
         */
        $declined = static function (string $why, bool $log = true) use ($week): array {
            $out = ['sent' => false, 'why' => $why, 'week' => $week['start'], 'to' => [],
                    'units' => 0, 'skipped' => [], 'subject' => null, 'editions' => []];

            if ($log) {
                self::note($out);
            }

            return $out;
        };

        if (!$force && !Env::bool('REPORT_ENABLED', true)) {
            return $declined('REPORT_ENABLED is false in .env, so nothing is sent.');
        }

        /*
         * The one decline that is not written down.
         *
         * A scheduler asks every half hour through Sunday so that a
         * failed 11:00 still gets the report out on the day -- see
         * scripts/weekly-report-cron.bat. Once it has gone, the eleven
         * remaining asks each decline for this reason, and logging
         * them buries the send that matters: history() shows ten runs,
         * so &history=1 would show nothing but no-ops.
         *
         * Nothing is lost by the silence. That a week went out is in
         * the sent list and in the successful run's own line, and
         * "did it run at all" -- the question the paragraph above
         * exists for -- is now answered better elsewhere, because the
         * scheduler's own log records every invocation with its exit
         * code whether it sent anything or not.
         *
         * The other decline above stays logged: REPORT_ENABLED being
         * false is a thing somebody did, and worth a line.
         */
        if (!$force && self::alreadySent($week['start'])) {
            return $declined('The week of ' . $week['start'] . ' has already been sent. '
                           . 'Use force to send it again.', false);
        }

        $editions = [];
        $test     = self::split((string)Env::get(self::TEST_KEY, ''));

        /* Management first: if the figures cannot be read at all, the
           company editions will not fare better and we stop there. */
        $editions[] = self::one(null, 'Management', self::recipients($only), $runDate, $force, $test);

        if ($editions[0]['sent'] || $editions[0]['units'] > 0) {
            foreach (Sbu::all() as $u) {
                if ((int)$u['id'] === Sbu::HEAD_OFFICE || ($u['status'] ?? 'ACTIVE') !== 'ACTIVE') {
                    continue;
                }

                $to = $only !== null && $only !== ''
                    ? self::recipients($only)
                    : self::unitRecipients((string)$u['code']);

                if (!$to) {
                    continue;
                }

                $editions[] = self::one((int)$u['id'], (string)$u['name'], $to, $runDate, $force, $test);
            }
        }

        $sent = array_values(array_filter($editions, static fn(array $e): bool => $e['sent']));

        $result = [
            'sent'     => $sent !== [],
            'week'     => $week['start'],
            'to'       => array_values(array_unique(array_merge(...array_map(
                              static fn(array $e): array => $e['to'], $sent) ?: [[]]))),
            'units'    => $editions[0]['units'] ?? 0,
            'skipped'  => $editions[0]['skipped'] ?? [],
            'subject'  => $editions[0]['subject'] ?? null,
            'editions' => array_map(static fn(array $e): array => [
                'name' => $e['name'], 'sent' => $e['sent'], 'to' => count($e['to']), 'why' => $e['why'],
            ], $editions),
            'test_to'  => $test,
            'why'      => ($test ? 'TEST MODE (' . self::TEST_KEY . ' is set, so nothing reached the '
                                   . 'real list): ' : '')
                . ($sent !== []
                    ? count($sent) . ' of ' . count($editions) . ' edition(s) sent.'
                    : ($editions[0]['why'] ?: 'Nothing was sent.')),
        ];

        if ($result['sent']) {
            self::remember($week['start']);
        }

        self::note($result);

        return $result;
    }

    /**
     * One edition: build it for this audience, render it, send it.
     *
     * A failure here is recorded against the edition and does not
     * stop the others. Management losing its copy is no reason for
     * four companies to lose theirs.
     */
    private static function one(?int $unit, string $name, array $to, string $runDate,
                               bool $force, array $test = []): array
    {
        $out = ['name' => $name, 'sent' => false, 'why' => '', 'to' => $to,
                'units' => 0, 'skipped' => [], 'subject' => null];

        if (!$to) {
            $out['why'] = 'No address configured.';
            return $out;
        }

        /* Whatever was configured, a test build goes to the tester. */
        $cc = $test ? [] : self::split((string)Env::get('REPORT_CC', ''));

        if ($test) {
            $out['to'] = $to = $test;
        }

        try {
            $report = CementSheetReportData::build($runDate, $unit);
        } catch (Throwable $e) {
            $out['why'] = 'Could not read the figures: ' . $e->getMessage();
            return $out;
        }

        $out['units']   = count($report['units']);
        $out['skipped'] = array_values(array_map(
            static fn(array $f): string => (string)($f['unit']['name'] ?? '?'), $report['failed']));

        if (!$report['units']) {
            $out['why'] = 'No figures could be read, so nothing was sent.';
            return $out;
        }

        $out['subject'] = ($test ? '[TEST] ' : '') . CementSheetReportMail::subject($report);

        try {
            Mailer::send($to, $out['subject'], CementSheetReportMail::render($report), null, $cc);
        } catch (Throwable $e) {
            $out['why'] = 'Built, but would not send: ' . $e->getMessage();
            return $out;
        }

        $out['sent'] = true;
        $out['why']  = 'Sent.';

        return $out;
    }

    /**
     * Who gets one company's edition.
     *
     * REPORT_TO_A1POLYMER, REPORT_TO_ANCEMENT and so on -- the unit's
     * own code, which is what the rest of the application already
     * keys everything by.
     *
     * @return list<string>
     */
    private static function unitRecipients(string $code): array
    {
        /* The unit owns the name of its own key, so a unit whose key
           ever has to differ says so in its folder rather than forcing
           a special case in here. The derivation is unchanged, and is
           repeated as the fallback for a code with no profile yet. */
        $key = Unit::forCode($code)?->reportRecipientKey()
            ?? 'REPORT_TO_' . strtoupper((string)preg_replace('/[^A-Za-z0-9]/', '', $code));

        return self::split((string)Env::get($key, ''));
    }

    /** @return list<string> */
    private static function split(string $raw): array
    {
        $out = [];

        foreach (preg_split('/[,;]+/', $raw) ?: [] as $address) {
            $address = trim($address);

            if ($address !== '' && filter_var($address, FILTER_VALIDATE_EMAIL)) {
                $out[] = $address;
            }
        }

        return array_values(array_unique($out));
    }

    /* ============================================================
       WHO
    ============================================================ */

    /** Who gets the management edition. @return list<string> */
    private static function recipients(?string $only): array
    {
        if ($only !== null && $only !== '') {
            return self::split($only);
        }

        return array_values(array_unique(array_merge(
            self::split((string)Env::get('REPORT_TO', '')),
            self::split((string)Env::get('REPORT_BCC', ''))
        )));
    }

    /* ============================================================
       REMEMBERING
    ============================================================ */

    private static function logPath(): string
    {
        return Paths::storage('report-log.json');
    }

    private static function read(): array
    {
        $path = self::logPath();

        if (!is_file($path)) {
            return ['sent' => [], 'runs' => []];
        }

        $data = json_decode((string)file_get_contents($path), true);

        return is_array($data) ? $data + ['sent' => [], 'runs' => []] : ['sent' => [], 'runs' => []];
    }

    private static function write(array $data): void
    {
        $path = self::logPath();
        $dir  = dirname($path);

        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }

        if (!is_dir($dir) || !is_writable($dir)) {
            /* Not being able to write the note must not stop the mail. */
            error_log('Weekly report: cannot write ' . $path);
            return;
        }

        @file_put_contents($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
    }

    public static function alreadySent(string $week): bool
    {
        return in_array($week, self::read()['sent'], true);
    }

    private static function remember(string $week): void
    {
        $data = self::read();

        if (!in_array($week, $data['sent'], true)) {
            $data['sent'][] = $week;
        }

        $data['sent'] = array_slice($data['sent'], -self::KEEP);

        self::write($data);
    }

    private static function note(array $result): void
    {
        $data = self::read();

        array_unshift($data['runs'], [
            'at'      => date('c'),
            'week'    => $result['week'],
            'sent'    => $result['sent'],
            'why'     => $result['why'],
            'to'      => $result['to'],
            'units'   => $result['units'],
            'skipped' => $result['skipped'],
        ]);

        $data['runs'] = array_slice($data['runs'], 0, self::KEEP);

        self::write($data);

        if (!$result['sent'] && $result['why'] !== '') {
            error_log('Weekly report not sent: ' . $result['why']);
        }
    }

    /* ============================================================
       SENDING ITSELF, WITHOUT A SCHEDULER

       BT-Panel would normally hold a weekly task, but its port is
       not reachable from outside the building and nobody here has
       the login. So the application schedules itself: any page load
       on or after Sunday 11:00, in a week that has not been sent,
       fires the run and returns immediately.

       There is precedent in this codebase. app/cron/facebook.php
       says of itself that without the cron job "the system still
       posts when someone approves, and catches up whenever someone
       opens Digital Marketing". This is the same bargain.

       It costs almost nothing. Outside the window the whole thing is
       two integer comparisons and no file touched at all.
    ============================================================ */

    /** The hour, on Sunday, from which a run is due. */
    private const DUE_HOUR = 11;

    /** How long a claimed attempt holds the week before another may try. */
    private const RETRY_AFTER = 1800;

    /**
     * How many attempts a week gets before it is left alone.
     *
     * Twelve at half an hour apart is six hours of trying, so a fault
     * cleared the same morning still gets the report out on the day.
     * Past that it is a real fault and wants a person, not another
     * identical attempt: the log says how many were made.
     */
    private const MAX_ATTEMPTS = 12;

    /**
     * Fire the weekly run if it is due and nobody has done it.
     *
     * Called from bootstrap on every web request, so the cheap
     * checks come first and the expensive ones never run on the
     * other six and a half days.
     *
     * The work is not done here. A loopback request to the trigger
     * does it in a process of its own, so the person whose page load
     * happened to be the one that noticed waits about a millisecond
     * rather than the minute a full run takes.
     */
    public static function maybeRunOnSchedule(): void
    {
        /*
         * Due from Sunday 11:00, and still due every day after until
         * it has gone.
         *
         * It fired only on Sunday to begin with, which quietly made
         * the whole thing depend on somebody opening the site that
         * day. Nobody in on a Sunday -- a holiday, a long weekend --
         * and the week's report was simply never sent, with no error
         * anywhere, because nothing had gone wrong. It just never
         * happened.
         *
         * Monday's first page load now sends it instead. Late, and
         * dated with the week it covers, which is the right week
         * either way: weekFor() reports the last completed week
         * whatever day it is asked on.
         */
        if (PHP_SAPI === 'cli'
            || !Env::bool('REPORT_ENABLED', true)
            || trim((string)Env::get('REPORT_TOKEN', '')) === '') {
            return;
        }

        /* Sunday before eleven is too early; it is not Sunday's
           report until Sunday's morning is over. */
        if ((int)date('w') === 0 && (int)date('G') < self::DUE_HOUR) {
            return;
        }

        $week = CementSheetReportData::weekFor(date('Y-m-d'))['start'];

        if (self::alreadySent($week)) {
            return;
        }

        /*
         * Claim the attempt before making it.
         *
         * Sunday morning is when people arrive, so a dozen page loads
         * can reach this within the same second. fopen with 'x' fails
         * if the file is already there, and fails atomically, which
         * is the whole point -- a lock taken after the decision would
         * let two requests both decide to fire.
         *
         * The marker used to be permanent, and its comment claimed
         * "Monday's first load clears it" while no code anywhere did.
         * So one failed attempt retired the week: the run above is
         * still due every day until it has gone, but the claim it had
         * to get through was never released, and the self-trigger went
         * quiet for good. That is what happened on 2026-11-08 -- the
         * 11:00 run failed on a certificate, left its marker, and the
         * report had to be sent by hand once the mail was fixed.
         *
         * So it expires instead. Still one run per RETRY_AFTER, which
         * is what stops a failure being retried on every page load for
         * the rest of the day; but a transient fault now recovers on
         * its own, which was the whole intent. MAX_ATTEMPTS then draws
         * the line: something still broken after that many tries is
         * not going to come right by being asked again, and each try
         * costs a full minute of building the report.
         */
        $marker   = Paths::storage('report-attempt-' . $week . '.lock');
        $attempts = 0;

        if (is_file($marker)) {
            /* An older marker held an ISO date and nothing else, which
               decodes to null and counts as the one attempt it was. */
            $prev     = (array)json_decode((string)@file_get_contents($marker), true);
            $attempts = (int)($prev['attempts'] ?? 1);

            if ($attempts >= self::MAX_ATTEMPTS
                || (int)@filemtime($marker) > time() - self::RETRY_AFTER) {
                return;
            }

            /* Dropped so the claim below can be made atomically. Two
               requests here both unlink and both try; 'x' still lets
               exactly one of them through. */
            @unlink($marker);
        }

        $claim = @fopen($marker, 'x');

        if ($claim === false) {
            return;
        }

        $attempts++;

        fwrite($claim, (string)json_encode(['at' => date('c'), 'attempts' => $attempts]));
        fclose($claim);

        self::fireAndForget($attempts);
    }

    /**
     * Ask ourselves to do the run, and do not wait for the answer.
     *
     * Over plain HTTP on the loopback: the site redirects http to
     * https for the outside world, but the redirect is not applied
     * to this path from here -- checked, it reaches PHP and answers
     * 200. Which matters because without openssl there is no https
     * client on this server to use instead.
     */
    private static function fireAndForget(int $attempt = 1): void
    {
        $token = rawurlencode(trim((string)Env::get('REPORT_TOKEN', '')));
        $host  = (string)(Env::get('REPORT_SELF_HOST', '') ?: 'mkt.a1polymer.net');

        $sock = @fsockopen('127.0.0.1', 80, $errNo, $errStr, 5);

        if (!$sock) {
            error_log('Weekly report: could not call itself - ' . ($errStr ?: $errNo));
            return;
        }

        $request = "GET /report-run.php?token={$token}&async=1 HTTP/1.1\r\n"
                 . "Host: {$host}\r\n"
                 . "User-Agent: weekly-report-self-trigger\r\n"
                 . "Connection: close\r\n\r\n";

        @stream_set_timeout($sock, 5);
        @fwrite($sock, $request);

        /* One line, so the request is certainly on the wire before
           the socket closes. The rest of the answer is of no
           interest: the log is where the outcome is recorded. */
        @fgets($sock, 128);
        @fclose($sock);

        /* Named by attempt, so the log distinguishes "it fired once and
           failed" from "it has been retrying all day and still fails" --
           which read identically while the marker was permanent and only
           one attempt was ever possible. */
        error_log(sprintf(
            'Weekly report: run triggered by a page load (attempt %d of %d).',
            $attempt,
            self::MAX_ATTEMPTS
        ));
    }

    /** Old attempt markers, cleared so storage does not fill with them. */
    public static function tidy(): void
    {
        foreach (glob(Paths::storage('report-attempt-*.lock')) ?: [] as $file) {
            if (@filemtime($file) < time() - 86400 * 21) {
                @unlink($file);
            }
        }
    }

    /** The last few runs, for a person checking whether it is working. */
    public static function history(int $limit = 10): array
    {
        return array_slice(self::read()['runs'], 0, $limit);
    }
}
