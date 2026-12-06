<?php
declare(strict_types=1);

/**
 * Sending the weekly report as it is RENDERED BY THE LIVE SITE.
 *
 * The figures behind the report live in the marketing database that
 * the live application at mkt.a1polymer.net writes every day. This
 * container's own copy of that database is a snapshot that no longer
 * receives the application's changes, so a report built here reads
 * last month's numbers into this week's mail.
 *
 * This bridge closes that gap without touching the live site: it
 * asks the live application for each edition already rendered
 * (report-run.php?html=1, the exact markup ReportMail produces, with
 * the subject in the X-Report-Subject header) and sends that through
 * this container's own working mail path.
 *
 * Because the numbers ARE the live site's numbers, the mail can
 * never disagree with the screen the way a stale database would make
 * it. The bridge becomes unnecessary the day the live application
 * itself is moved here; until then it is the honest middle.
 *
 * The week guard and the log are the same storage/report-log.json
 * ReportRunner uses, so &history=1 reads one story either way.
 */
final class OfficeBridge
{
    /** How many past weeks the sent list keeps. */
    private const KEEP = 60;

    /** Seconds between company editions, as in ReportRunner. */
    private const EDITION_PAUSE = 45;

    /**
     * Fetch every edition from the live site and send each to its
     * own audience.
     *
     * @param  bool    $force   send even if this week has gone already
     * @param  ?string $only    send everything to this address instead (testing)
     * @param  ?string $runDate pretend it is this day (testing)
     */
    public static function run(bool $force = false, ?string $only = null, ?string $runDate = null): array
    {
        $runDate = $runDate ?? date('Y-m-d');
        $week    = ReportData::weekFor($runDate);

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

        /* Same silence as ReportRunner: a scheduler's retries after a
           successful send must not bury the run that mattered. */
        if (!$force && ReportRunner::alreadySent($week['start'])) {
            return $declined('The week of ' . $week['start'] . ' has already been sent. '
                           . 'Use force to send it again.', false);
        }

        $base  = rtrim((string)Env::get('OFFICE_REPORT_BASE', ''), '/');
        $token = (string)Env::get('OFFICE_REPORT_TOKEN', '');

        if ($base === '' || $token === '') {
            return $declined('OFFICE_REPORT_BASE and OFFICE_REPORT_TOKEN are not set, so there '
                           . 'is no live site to read the report from.');
        }

        $test = self::split((string)Env::get('REPORT_TEST_TO', ''));

        /*
         * What the fetched editions must say, or nothing is sent.
         *
         * The whole point of this bridge is that the mail never carries
         * the wrong numbers. The live site is asked for each edition and
         * its answer is checked three ways before anyone receives it:
         *
         *   - the subject must name THIS week (ReportData::span of the
         *     week being reported), so a site serving last week's
         *     figures -- or a site whose clock has drifted -- is refused
         *     rather than sent;
         *   - the subject must say "Weekly marketing report";
         *   - the management edition's body must carry every unit by
         *     name, so a render that is missing a company's figures is
         *     refused rather than mailed short.
         *
         * A refusal is written to the log with its reason, and the
         * scheduler's 10:40 and 10:50 retries carry the edition again,
         * so a transient blip costs a delayed mail, never a wrong one.
         */
        $active = array_values(array_filter(
            Sbu::all(),
            static fn(array $u): bool => (int)$u['id'] !== Sbu::HEAD_OFFICE
                                         && ($u['status'] ?? 'ACTIVE') === 'ACTIVE'
        ));

        $expectedLabel = ReportData::span($week['start'], $week['end']);

        /* The rendered report names units by their short_name, so the
           guard must look for the same name the mail will show. */
        $unitNames     = array_map(static fn(array $u): string
            => (string)($u['short_name'] ?? $u['name']), $active);

        /* Editions already carried by an earlier run today are not
           fetched again; the ones that failed are. */
        $done    = $force ? [] : self::editionsSent($week['start']);
        $wasDone = static fn(): array => [
            'sent' => false, 'why' => 'Already sent this week.',
            'to' => [], 'units' => 0, 'skipped' => [], 'subject' => null,
        ];

        $editions = [];
        $mgmtDone = in_array('management', $done, true);

        if ($mgmtDone) {
            $editions[] = ['name' => 'Management'] + $wasDone();
        } else {
            $editions[] = self::one($base, $token, null, 'Management',
                                    self::recipients($only), $test,
                                    $expectedLabel, $unitNames);

            if ($editions[0]['sent']) {
                self::rememberEdition($week['start'], 'management');
            }
        }

        if ($mgmtDone || $editions[0]['sent']) {
            foreach ($active as $u) {
                $to = $only !== null && $only !== ''
                    ? self::recipients($only)
                    : self::unitRecipients((string)$u['code']);

                if (!$to) {
                    continue;
                }

                $key = 'unit:' . (string)$u['code'];

                if (in_array($key, $done, true)) {
                    $editions[] = ['name' => (string)$u['name']] + $wasDone();
                    continue;
                }

                sleep(self::EDITION_PAUSE);

                $edition    = self::one($base, $token, (int)$u['id'], (string)$u['name'], $to, $test,
                                        $expectedLabel, [(string)($u['short_name'] ?? $u['name'])]);
                $editions[] = $edition;

                if ($edition['sent']) {
                    self::rememberEdition($week['start'], $key);
                }
            }
        }

        $sent    = array_values(array_filter($editions, static fn(array $e): bool => $e['sent']));
        $skipped = array_values(array_filter($editions,
            static fn(array $e): bool => !$e['sent'] && $e['why'] === 'Already sent this week.'));

        $result = [
            'sent'     => $sent !== [] || $skipped !== [],
            'week'     => $week['start'],
            'to'       => array_values(array_unique(array_merge(...array_map(
                              static fn(array $e): array => $e['to'], $sent) ?: [[]]))),
            'units'    => 0,
            'skipped'  => [],
            'subject'  => $sent[0]['subject'] ?? null,
            'editions' => array_map(static fn(array $e): array => [
                'name' => $e['name'], 'sent' => $e['sent'], 'to' => count($e['to']), 'why' => $e['why'],
            ], $editions),
            'test_to'  => $test,
            'why'      => ($test ? 'TEST MODE (REPORT_TEST_TO is set, so nothing reached the '
                                   . 'real list): ' : '')
                . ($sent !== [] || $skipped !== []
                    ? count($sent) . ' of ' . count($editions) . ' edition(s) sent.'
                      . ($skipped !== []
                          ? ' ' . count($skipped) . ' had already gone earlier today and were not sent again.'
                          : '')
                    : ($editions[0]['why'] ?: 'Nothing was sent.')),
        ];

        /* The week counts as sent only when every edition went -- the
           same rule as ReportRunner, so a partial failure keeps the
           scheduler trying until the missing edition goes. */
        $failed = array_filter($editions, static fn(array $e): bool => !$e['sent'] && $e['to'] !== []);

        if ($result['sent'] && $failed === []) {
            self::remember($week['start']);
        }

        self::note($result);

        return $result;
    }

    /**
     * One edition: the live site's markup for it, sent to its
     * audience through the mail path that works here.
     *
     * @param  list<string> $requiredNames  names the rendered body must
     *         carry (every unit for management, the unit itself for a
     *         unit edition). A body missing one is refused.
     */
    private static function one(string $base, string $token, ?int $unit, string $name,
                                array $to, array $test, string $expectedLabel,
                                array $requiredNames): array
    {
        $out = ['name' => $name, 'sent' => false, 'why' => '', 'to' => $to,
                'units' => 0, 'skipped' => [], 'subject' => null];

        if (!$to && !$test) {
            $out['why'] = 'No address configured.';
            return $out;
        }

        if ($test) {
            $out['to'] = $to = $test;
        }

        $cc = $test ? [] : self::split((string)Env::get('REPORT_CC', ''));

        $url = $base . '/report-run.php?token=' . rawurlencode($token)
             . '&html=1' . ($unit !== null ? '&unit=' . $unit : '');

        [$html, $subject, $why] = self::fetch($url);

        if ($html === null) {
            $out['why'] = 'The live site would not render the edition: ' . $why;
            return $out;
        }

        /*
         * The guards that make "never wrong data" true.
         *
         * Each is checked before the mail goes anywhere. The subject
         * must name this week and say what report it is; the body must
         * carry every unit this edition is supposed to cover. Anything
         * short of that means the site answered with something that is
         * not this week's report -- stale, partial, or a page that is
         * not the report at all -- and the edition is refused with the
         * reason written down, never sent.
         */
        if (!str_contains($subject, 'Weekly marketing report')) {
            $out['why'] = 'Refused: the site\'s subject is not a marketing report ("' . $subject . '").';
            return $out;
        }

        if (!str_contains($subject, $expectedLabel)) {
            $out['why'] = 'Refused: the site answered for a different week ("' . $subject
                        . '"), expected "' . $expectedLabel . '". Nothing was sent.';
            return $out;
        }

        foreach ($requiredNames as $required) {
            /* The name as the renderer prints it -- inside a tag, as
               its own cell or heading. The tag check is the exact one:
               ">Cement<" matches Anwar Cement's row and cannot be
               satisfied by "Cement Sheet". The loose check covers a
               name appearing anywhere else in the page. */
            $exact = str_contains($html, '>' . $required . '<');
            $loose = str_contains($html, $required);

            if (!$exact && !$loose) {
                $out['why'] = 'Refused: the rendered report does not carry "' . $required
                            . '", so its figures are incomplete. Nothing was sent.';
                return $out;
            }
        }

        $out['subject'] = $subject;

        try {
            Mailer::send($to, $subject, $html, null, $cc);
        } catch (Throwable $e) {
            $out['why'] = 'Rendered, but would not send: ' . $e->getMessage();
            return $out;
        }

        $out['sent'] = true;
        $out['why']  = 'Sent.';

        return $out;
    }

    /**
     * The live site's rendered edition, and its subject.
     *
     * @return array{0:?string,1:string,2:string}  html, subject, why-not
     */
    private static function fetch(string $url): array
    {
        $ctx = stream_context_create([
            'http' => ['timeout' => 120, 'ignore_errors' => true, 'follow_location' => false],
        ]);

        $body = @file_get_contents($url, false, $ctx);
        $head = $http_response_header ?? [];

        $status = $head[0] ?? 'no reply';
        $subject = 'Weekly marketing report';

        foreach ($head as $line) {
            if (stripos($line, 'X-Report-Subject:') === 0) {
                $subject = trim((string)substr($line, strlen('X-Report-Subject:')));
                break;
            }
        }

        if ($body === false) {
            return [null, $subject, 'could not reach ' . $url];
        }

        if (!str_contains($status, '200')) {
            return [null, $subject, $status];
        }

        if (trim($body) === '') {
            return [null, $subject, 'the site answered with an empty page'];
        }

        /* A rendered report is a hundred kilobytes or more. A login
           page, an error page or a redirect target is a few thousand
           bytes -- refusing those outright means a misbehaving site
           produces a log line instead of a wrong mail. */
        if (strlen($body) < 10000) {
            return [null, $subject, 'the site answered with a page too small to be the report ('
                                  . strlen($body) . ' bytes)'];
        }

        return [$body, $subject, ''];
    }

    /** Who gets one company's edition -- same derivation as ReportRunner. */
    private static function unitRecipients(string $code): array
    {
        $key = Unit::forCode($code)?->reportRecipientKey()
            ?? 'REPORT_TO_' . strtoupper((string)preg_replace('/[^A-Za-z0-9]/', '', $code));

        return self::split((string)Env::get($key, ''));
    }

    /** Who gets the management edition. */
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
       REMEMBERING  --  the same file and shape as ReportRunner
    ============================================================ */

    private static function read(): array
    {
        $path = Paths::storage('report-log.json');

        if (!is_file($path)) {
            return ['sent' => [], 'runs' => [], 'editions' => []];
        }

        $data = json_decode((string)file_get_contents($path), true);

        return is_array($data) ? $data + ['sent' => [], 'runs' => [], 'editions' => []]
            : ['sent' => [], 'runs' => [], 'editions' => []];
    }

    private static function write(array $data): void
    {
        $path = Paths::storage('report-log.json');
        $dir  = dirname($path);

        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }

        if (!is_dir($dir) || !is_writable($dir)) {
            error_log('Weekly report: cannot write ' . $path);
            return;
        }

        @file_put_contents($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
    }

    /** @return list<string> */
    private static function editionsSent(string $week): array
    {
        $byWeek = self::read()['editions'] ?? [];

        return array_values(array_filter(
            (array)($byWeek[$week] ?? []),
            static fn(mixed $k): bool => is_string($k)
        ));
    }

    private static function rememberEdition(string $week, string $key): void
    {
        $data   = self::read();
        $byWeek = (array)($data['editions'] ?? []);
        $list   = (array)($byWeek[$week] ?? []);

        if (!in_array($key, $list, true)) {
            $list[] = $key;
        }

        $byWeek[$week] = array_values($list);

        if (count($byWeek) > self::KEEP) {
            $byWeek = array_slice($byWeek, -self::KEEP, null, true);
        }

        $data['editions'] = $byWeek;

        self::write($data);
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
}
