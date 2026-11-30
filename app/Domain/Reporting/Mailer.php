<?php
declare(strict_types=1);

/**
 * Sending mail.
 *
 * Nothing in this system sent any until now -- not even the password
 * reset, which hands out its link on screen instead. So there is no
 * house style to follow here, and two decisions are worth stating.
 *
 * TWO WAYS OUT
 *
 * libcurl speaks SMTP, and where it exists it is used: the greeting,
 * STARTTLS, the authentication and the timeouts become its problem
 * rather than ours.
 *
 * It does not exist on the server this runs on. Neither does
 * openssl, and the panel that would add them is not reachable from
 * outside the building -- so there is a second path that holds the
 * conversation over a plain socket, which is always available.
 *
 * That works here only because the mail server is Exchange on the
 * same LAN and offers AUTH LOGIN before STARTTLS. The password is
 * then base64 rather than encrypted, over one hop between two
 * company machines. Across the internet it would be unacceptable.
 * The socket path uses STARTTLS the moment openssl appears, without
 * anything else changing.
 *
 * BOTH PARTS ARE BASE64
 *
 * Not for secrecy -- it is not secret -- but because it settles three
 * separate problems at once. SMTP treats a line beginning with a dot
 * as the end of the message unless the dot is doubled; base64 has no
 * dot in its alphabet, so no line can start with one. A line over 998
 * characters is illegal and these reports have long ones; base64 is
 * wrapped at 76. And "Tk 44.91 cr" beside a Bengali name is UTF-8,
 * which 7-bit transport would mangle.
 *
 * GMAIL
 *
 * Google stopped accepting account passwords over SMTP. MAIL_PASS has
 * to be an App Password: 2-Step Verification on, then
 * myaccount.google.com/apppasswords. It is sixteen letters, usually
 * shown in four groups, and the spaces in it do not matter.
 */
final class Mailer
{
    /** Where a message is going, and what it says. */
    public const DEFAULT_TIMEOUT = 30;

    /*
     * libcurl's own error numbers, named here rather than taken from
     * the CURLE_* constants, because PHP does not define all of them:
     * CURLE_LOGIN_DENIED and CURLE_PEER_FAILED_VERIFICATION are both
     * absent. Referring to them threw "Undefined constant" from inside
     * the handler that exists to explain a failure -- so the one path
     * that only runs when something has already gone wrong was the one
     * path that could not run. The numbers are part of libcurl's
     * published interface and do not move.
     */
    private const E_RESOLVE  = 6;
    private const E_CONNECT  = 7;
    private const E_SSL      = 35;
    private const E_TIMEOUT  = 28;
    private const E_CERT     = 60;
    private const E_LOGIN    = 67;
    private const E_NOTHING  = 52;
    private const E_SEND     = 55;
    private const E_RECV     = 56;

    /**
     * How many times to offer a message the server said "not now" to,
     * and how long to wait before the next try -- multiplied by the
     * attempt, so 20s then 40s. Three attempts spans a minute, which
     * is longer than the rate limit that prompted this and short
     * enough that a run of five editions still finishes in a couple of
     * minutes.
     */
    private const SEND_ATTEMPTS = 3;
    private const RETRY_PAUSE   = 20;

    /**
     * Send one message.
     *
     * @param  list<string>|string $to   one address, or several
     * @param  string              $html the message
     * @param  ?string             $text the same thing without markup, for
     *                                   clients that will not show HTML. Made
     *                                   from $html when not given.
     * @throws RuntimeException when the server refuses it, or is not reachable
     */
    public static function send(array|string $to, string $subject, string $html,
                               ?string $text = null, array|string $cc = []): void
    {
        $config = self::config();
        $rcpt   = self::addresses($to);
        $copy   = array_values(array_diff(self::addresses($cc), $rcpt));

        if (!$rcpt) {
            throw new InvalidArgumentException('No recipient: there is nobody to send this to.');
        }

        $message = self::buildMessage(
            $config['from'],
            $config['from_name'],
            $rcpt,
            $subject,
            $html,
            $text ?? self::toText($html),
            $config['stamp'],
            $copy
        );

        /*
         * Two ways out, because this server has only one of them.
         *
         * libcurl is the better path and is used wherever it exists.
         * Where it does not -- and on this host it does not, nor
         * openssl, and the panel that would enable them is not
         * reachable -- the conversation is held over a plain socket
         * instead. fsockopen is always compiled in.
         */
        if (!function_exists('curl_init')) {
            self::sendOverSocket($config, $rcpt, $copy, $message);
            return;
        }

        /*
         * Try again when the server says "not now".
         *
         * Reaching Exchange from outside the building goes through a
         * receive connector that rate-limits, and it shows up as
         * "MAIL failed: 421" on the fifth message of a run -- every
         * time, measured 2026-11-09. A weekly report is five editions
         * sent back to back, so the last one was being refused and the
         * company it belonged to got nothing.
         *
         * 421 is SMTP for "service not available, try later", and every
         * 4xx is temporary by definition. So a refusal of that shape is
         * waited out rather than reported as a failure. A 5xx -- a bad
         * address, a refused login -- is permanent and still fails at
         * once, because retrying it only wastes a minute.
         */
        $attempt = 0;

        while (true) {
            $attempt++;

            [$ok, $errNo, $error] = self::attemptCurl($config, $rcpt, $copy, $message);

            if ($ok && $errNo === 0) {
                return;
            }

            if ($attempt >= self::SEND_ATTEMPTS || !self::isTransient($errNo, $error)) {
                throw new RuntimeException(self::explain($errNo, $error, $config));
            }

            /* Longer each time: if one pause was not enough the server
               is busier than that, not fractionally busier. */
            sleep(self::RETRY_PAUSE * $attempt);
        }
    }

    /**
     * One attempt at the libcurl send.
     *
     * Separate so the retry above can make another cleanly: a used
     * handle and a consumed body cannot be sent twice.
     *
     * @param  list<string> $rcpt
     * @param  list<string> $copy
     * @return array{0:bool,1:int,2:string}
     */
    private static function attemptCurl(array $config, array $rcpt, array $copy, string $message): array
    {
        $body = fopen('php://temp', 'r+');

        if ($body === false) {
            throw new RuntimeException('Could not hold the message in memory to send it.');
        }

        fwrite($body, $message);
        rewind($body);

        $ch = curl_init();

        curl_setopt_array($ch, [
            CURLOPT_URL            => $config['url'],
            CURLOPT_USERNAME       => $config['user'],
            CURLOPT_PASSWORD       => $config['pass'],
            /*
             * Which authentication to ask for.
             *
             * Left to itself libcurl picks the strongest the server
             * advertises, and anwargroup's Exchange advertises
             * "GSSAPI NTLM LOGIN" -- so it reaches for GSSAPI, which
             * needs a Kerberos ticket no web server has, and the
             * attempt dies there. Both of the other two were checked
             * against the live server and both return 235; LOGIN is
             * named because it is the one every host's curl can do,
             * NTLM being an optional build feature.
             *
             * MAIL_AUTH in .env overrides it, for a server that wants
             * something else.
             */
            CURLOPT_LOGIN_OPTIONS  => 'AUTH=' . $config['auth'],
            CURLOPT_MAIL_FROM      => '<' . $config['from'] . '>',
            /* Copied addresses are recipients to the server even though
               they are a separate header to the reader. */
            CURLOPT_MAIL_RCPT      => array_map(static fn(string $a): string => '<' . $a . '>',
                                                array_merge($rcpt, $copy)),
            CURLOPT_UPLOAD         => true,
            CURLOPT_INFILE         => $body,
            CURLOPT_INFILESIZE     => strlen($message),
            CURLOPT_TIMEOUT        => $config['timeout'],
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_RETURNTRANSFER => true,
            /* STARTTLS on the plain port, or TLS from the first byte on
               the implicit one. Either way the password never crosses in
               the clear. */
            CURLOPT_USE_SSL        => CURLUSESSL_ALL,
            /* Encryption is demanded either way by USE_SSL above. What
               these two decide is whether the certificate behind it is
               checked -- see config() for why one private address
               cannot pass that check. */
            CURLOPT_SSL_VERIFYPEER => $config['verify'],
            CURLOPT_SSL_VERIFYHOST => $config['verify'] ? 2 : 0,
        ]);

        $ok    = curl_exec($ch);
        $errNo = curl_errno($ch);
        $error = curl_error($ch);

        curl_close($ch);
        fclose($body);

        return [$ok !== false, $errNo, $error];
    }

    /**
     * Is this failure worth waiting out?
     *
     * Yes for an SMTP 4xx, which the standard defines as temporary --
     * the rate limit above answers 421 -- and for the transport errors
     * that mean the conversation broke rather than was refused. No for
     * anything else: a 5xx, a rejected password, a certificate that
     * does not match are all settled answers, and asking again returns
     * the same one.
     */
    private static function isTransient(int $errNo, string $error): bool
    {
        /* 4xx anywhere in what the server said. */
        if (preg_match('/\b4\d\d\b/', $error)) {
            return true;
        }

        /* Named locally for the reason the block at the top of this
           class gives: PHP does not define every CURLE_* constant, and
           a missing one would throw from inside the retry that exists
           to recover from a failure. */
        return in_array($errNo, [
            self::E_TIMEOUT,   // 28
            self::E_SEND,      // 55 -- the shape the 421 arrives in
            self::E_RECV,      // 56
            self::E_NOTHING,   // 52
            self::E_CONNECT,   // 7
        ], true);
    }

    /* ============================================================
       SMTP OVER A PLAIN SOCKET

       For a server with no curl and no openssl. Anwar's Exchange
       offers AUTH LOGIN on 25 and 587 BEFORE STARTTLS, which is what
       makes this possible at all: the password is base64 rather than
       encrypted, so it is only acceptable because both machines sit
       on the same LAN -- 192.168.100.33 to 192.168.100.8, one hop,
       two milliseconds. It would not be acceptable across the
       internet, and the code upgrades itself the moment it can: if
       openssl appears, STARTTLS is used and nothing else changes.
    ============================================================ */

    /**
     * @param list<string> $rcpt
     * @param list<string> $copy
     */
    private static function sendOverSocket(array $config, array $rcpt, array $copy, string $message): void
    {
        $host = $config['socket_host'];
        $port = $config['port'];

        $sock = @fsockopen($host, $port, $errNo, $errStr, 15);

        if (!$sock) {
            throw new RuntimeException(sprintf(
                'Could not reach the mail server at %s:%d. %s. '
                . 'If the name does not resolve on this server, put the address in MAIL_HOST instead.',
                $host, $port, $errStr ?: 'Error ' . $errNo));
        }

        stream_set_timeout($sock, max(10, (int)$config['timeout']));

        try {
            self::expect($sock, 220, 'greeting');

            $caps = self::say($sock, 'EHLO ' . self::helo($config['from']), 250, 'EHLO');

            /* Encrypt if this server can. It could not when this was
               written; it can now, and this happened on its own. */
            if (stripos($caps, 'STARTTLS') !== false
                && in_array('tls', stream_get_transports(), true)) {
                self::say($sock, 'STARTTLS', 220, 'STARTTLS');

                /*
                 * The same judgement the curl path makes, for the same
                 * reason -- config() has it in full. It matters here
                 * too, and not only in theory: PHP defaults to
                 * verifying, so the day curl stops loading and this
                 * path goes live again, it would fail at exactly the
                 * point curl failed on 2026-11-08 rather than falling
                 * back to the plain conversation it used to hold.
                 */
                if (!$config['verify']) {
                    stream_context_set_option($sock, 'ssl', 'verify_peer', false);
                    stream_context_set_option($sock, 'ssl', 'verify_peer_name', false);
                    stream_context_set_option($sock, 'ssl', 'allow_self_signed', true);
                }

                if (!@stream_socket_enable_crypto($sock, true, STREAM_CRYPTO_METHOD_ANY_CLIENT)) {
                    throw new RuntimeException('The mail server accepted STARTTLS but the handshake failed.');
                }

                /* Capabilities are re-stated on the encrypted channel. */
                $caps = self::say($sock, 'EHLO ' . self::helo($config['from']), 250, 'EHLO after STARTTLS');
            }

            if ($config['user'] !== '') {
                if (stripos($caps, 'AUTH') === false) {
                    throw new RuntimeException('The mail server offers no authentication on this port.');
                }

                self::say($sock, 'AUTH LOGIN', 334, 'AUTH LOGIN');
                self::say($sock, base64_encode($config['user']), 334, 'username');
                self::say($sock, base64_encode($config['pass']), 235, 'password');
            }

            self::say($sock, 'MAIL FROM:<' . $config['from'] . '>', 250, 'MAIL FROM');

            foreach (array_merge($rcpt, $copy) as $address) {
                self::say($sock, 'RCPT TO:<' . $address . '>', 250, 'RCPT TO ' . $address);
            }

            self::say($sock, 'DATA', 354, 'DATA');

            /*
             * A line of a single dot ends the message, so one inside
             * it must be doubled. Both parts are base64, whose
             * alphabet has no dot, but the headers are not -- and a
             * subject is one config change away from starting with
             * one.
             */
            fwrite($sock, preg_replace('/^\./m', '..', $message) . "\r\n.\r\n");

            self::expect($sock, 250, 'the message itself');

            @fwrite($sock, "QUIT\r\n");
        } finally {
            @fclose($sock);
        }
    }

    /** Send one command and insist on the reply code. */
    private static function say($sock, string $line, int $want, string $what): string
    {
        fwrite($sock, $line . "\r\n");

        return self::expect($sock, $want, $what);
    }

    /**
     * Read one reply -- which may be several lines -- and check it.
     *
     * A multi-line reply puts a hyphen after the code on every line
     * but the last; reading only the first would leave the rest in
     * the buffer to be mistaken for the answer to the next command.
     */
    private static function expect($sock, int $want, string $what): string
    {
        $all = '';

        while (true) {
            $line = fgets($sock, 2048);

            if ($line === false) {
                $meta = stream_get_meta_data($sock);

                throw new RuntimeException(sprintf('The mail server stopped answering during %s%s.',
                    $what, !empty($meta['timed_out']) ? ' (timed out)' : ''));
            }

            $all .= $line;

            if (preg_match('/^(\d{3}) /', $line, $m)) {
                if ((int)$m[1] !== $want) {
                    throw new RuntimeException(sprintf('The mail server refused %s: %s',
                        $what, trim($all)));
                }

                return $all;
            }
        }
    }

    /** The name we announce ourselves by. */
    private static function helo(string $from): string
    {
        $domain = explode('@', $from)[1] ?? '';

        return $domain !== '' ? $domain : 'localhost';
    }

    /* ============================================================
       THE MESSAGE
    ============================================================ */

    /**
     * An RFC 5322 message, multipart/alternative.
     *
     * Separated out, and public, so the shape of it can be checked
     * without a mail server: headers present, both parts attached,
     * every line short enough, the boundary not appearing inside the
     * content it divides.
     *
     * @param list<string> $to
     * @param string $stamp RFC 2822 date; passed in rather than read from the
     *                      clock so the same inputs always give the same bytes
     */
    public static function buildMessage(
        string $from,
        string $fromName,
        array $to,
        string $subject,
        string $html,
        string $text,
        string $stamp,
        array $cc = []
    ): string {
        /*
         * The boundary must not occur in either part or the message
         * falls apart where it happens to appear. Derived from the
         * content, so it cannot collide with it.
         */
        $boundary = '=_' . substr(hash('sha256', $html . $text . $stamp), 0, 32);

        $headers = [
            'Date'                      => $stamp,
            'From'                      => self::nameAndAddress($fromName, $from),
            'To'                        => implode(', ', $to),
            'Subject'                   => self::encodeHeader($subject),
            'Message-ID'                => '<' . hash('sha256', $stamp . $subject . implode(',', $to))
                                           . '@' . (explode('@', $from)[1] ?? 'localhost') . '>',
            'MIME-Version'              => '1.0',
            'Content-Type'              => 'multipart/alternative; boundary="' . $boundary . '"',
            'X-Auto-Response-Suppress'  => 'All',
            /* Out-of-office replies to a weekly robot help nobody. */
            'Auto-Submitted'            => 'auto-generated',
        ];

        /* Somebody already addressed directly is not also copied:
           two headers naming one person reads as a mistake, and the
           dedupe belongs here rather than only in send(), because
           this is the half that can be tested. */
        $cc = array_values(array_diff($cc, $to));

        if ($cc) {
            /* After To, before Subject, which is the conventional order
               and the one a reader's eye expects. */
            $headers = array_slice($headers, 0, 3, true)
                     + ['Cc' => implode(', ', $cc)]
                     + array_slice($headers, 3, null, true);
        }

        $out = '';

        foreach ($headers as $name => $value) {
            $out .= $name . ': ' . $value . "\r\n";
        }

        $out .= "\r\n";

        foreach ([['text/plain', $text], ['text/html', $html]] as [$type, $content]) {
            $out .= '--' . $boundary . "\r\n"
                 . 'Content-Type: ' . $type . "; charset=UTF-8\r\n"
                 . "Content-Transfer-Encoding: base64\r\n\r\n"
                 . chunk_split(base64_encode($content), 76, "\r\n");
        }

        return $out . '--' . $boundary . "--\r\n";
    }

    /** "Anwar Group Marketing" <mkt@...>, with the name encoded if it needs it. */
    private static function nameAndAddress(string $name, string $address): string
    {
        $name = trim($name);

        return $name === '' ? $address : self::encodeHeader($name) . ' <' . $address . '>';
    }

    /**
     * A header value safe to send.
     *
     * Plain ASCII goes as it is -- readable in the raw message, which
     * matters when somebody is reading a bounce. Anything else is
     * encoded whole, because a multi-byte character split across two
     * encoded words arrives as rubbish.
     */
    public static function encodeHeader(string $value): string
    {
        /* A newline in a header is how a subject line becomes an extra
           Bcc. Nothing reaches here that a person typed, but the day
           something does, it must not be the day we find out. */
        $value = (string)preg_replace('/[\r\n]+/', ' ', $value);

        if (preg_match('/^[\x20-\x7E]*$/', $value)) {
            return $value;
        }

        return '=?UTF-8?B?' . base64_encode($value) . '?=';
    }

    /**
     * The HTML as something readable without it.
     *
     * Rough on purpose. A real conversion of this report would be a
     * second renderer to keep in step with the first; what a plain-text
     * reader needs is the words in order, and a link to the page where
     * the real thing lives.
     */
    public static function toText(string $html): string
    {
        /* Hidden preheader, styles and scripts are not content. */
        $text = (string)preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', '', $html);

        $text = (string)preg_replace('#<(br|/tr|/div|/p|/h[1-6])\s*/?>#i', "\n", $text);
        $text = (string)preg_replace('#</td>#i', ' ', $text);
        $text = strip_tags($text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        /* Collapse the acres of whitespace that table markup leaves. */
        $text = (string)preg_replace('/[ \t]+/', ' ', $text);
        $text = (string)preg_replace('/ ?\n ?/', "\n", $text);
        $text = (string)preg_replace('/\n{3,}/', "\n\n", $text);

        return trim($text);
    }

    /* ============================================================
       SETTINGS
    ============================================================ */

    /**
     * What .env says, checked.
     *
     * @return array{url:string,socket_host:string,port:int,user:string,pass:string,from:string,from_name:string,timeout:int,stamp:string,host:string,auth:string,verify:bool}
     */
    private static function config(): array
    {
        $host = trim((string)Env::get('MAIL_HOST', ''));
        $user = trim((string)Env::get('MAIL_USER', ''));
        $pass = (string)Env::get('MAIL_PASS', '');
        $from = trim((string)Env::get('MAIL_FROM', '')) ?: $user;

        $missing = [];

        foreach (['MAIL_HOST' => $host, 'MAIL_USER' => $user, 'MAIL_PASS' => $pass] as $key => $value) {
            if ($value === '') {
                $missing[] = $key;
            }
        }

        if ($missing) {
            throw new RuntimeException(
                'Mail is not set up: ' . implode(', ', $missing) . ' missing from .env. '
                . 'For Gmail, MAIL_PASS is an App Password from '
                . 'myaccount.google.com/apppasswords, not the account password.'
            );
        }

        /*
         * Gmail shows an App Password as four groups of four. People
         * paste it as shown, and the spaces are not part of it.
         */
        $pass = str_replace(' ', '', $pass);

        $port     = Env::int('MAIL_PORT', 587);
        $security = strtolower(trim((string)Env::get('MAIL_SECURITY', 'tls')));
        $scheme   = $security === 'ssl' ? 'smtps' : 'smtp';

        /* LOGIN unless .env says otherwise. Upper-cased because
           libcurl matches the mechanism name exactly. */
        $auth = strtoupper(trim((string)Env::get('MAIL_AUTH', 'LOGIN'))) ?: 'LOGIN';

        /*
         * Encrypted always; verified wherever that means anything.
         *
         * This is the fault that stopped the 2026-11-08 report. While
         * the host had no openssl the socket path talked plain SMTP and
         * no certificate came into it -- that is how the 2026-11-01
         * report went out. Once curl and a CA bundle arrived later that
         * same day the handshake started being checked, and it cannot
         * pass here:
         *
         *   - MAIL_HOST is 192.168.100.8, because mail.anwargroup.net
         *     is an internal zone this server's resolver does not know.
         *     A certificate names a host, never an address, so verifying
         *     one against the other fails by construction.
         *   - Asking for the name instead does not help twice over. The
         *     name resolves publicly, to 115.127.82.116, which does not
         *     answer from this server. And Exchange answers this subnet
         *     on a receive connector carrying its own internal
         *     certificate -- CN=EXCH2, SAN EXCH2 and EXCH2.anwargroup.com
         *     -- which no public CA signs and the Mozilla bundle will
         *     never contain. Measured from the server on 2026-11-08:
         *     the same address serves CN=mail.anwargroup.net to the
         *     office LAN and CN=EXCH2 to this one.
         *
         * So for a private address the channel is encrypted and left
         * unauthenticated, which is what this one hop can offer and
         * strictly more than the cleartext it replaced:
         * 192.168.100.33 to 192.168.100.8, two milliseconds, never
         * leaving the building. For anything else -- Gmail, any public
         * relay -- verification stays fully on, because out there it is
         * the only thing standing between a password and whoever
         * answers instead.
         *
         * MAIL_TLS_VERIFY=true forces checking back on, which is the
         * line to change the day Exchange is given a certificate this
         * server can verify.
         */
        $verify = self::shouldVerify($host);

        return [
            'auth'      => $auth,
            'port'      => $port,
            /* fsockopen wants host and port apart, and ssl:// for an
               implicit-TLS port. */
            'socket_host' => ($security === 'ssl' ? 'ssl://' : '') . $host,
            'url'       => $scheme . '://' . $host . ':' . $port,
            'verify'    => $verify,
            'host'      => $host,
            'user'      => $user,
            'pass'      => $pass,
            'from'      => $from,
            'from_name' => trim((string)Env::get('MAIL_FROM_NAME', 'Anwar Group Marketing')),
            'timeout'   => max(10, Env::int('MAIL_TIMEOUT', self::DEFAULT_TIMEOUT)),
            'stamp'     => date('r'),
        ];
    }

    /**
     * Should this host's certificate be checked?
     *
     * MAIL_TLS_VERIFY settles it when set. Unset, the answer is no for
     * a private or loopback address and yes for everything else -- so
     * the exception cannot quietly follow a copied .env out to a real
     * relay on the internet, which is the way a convenience like this
     * normally goes wrong.
     */
    private static function shouldVerify(string $host): bool
    {
        $told = trim((string)Env::get('MAIL_TLS_VERIFY', ''));

        if ($told !== '') {
            return Env::bool('MAIL_TLS_VERIFY', true);
        }

        /* A name is verifiable by definition: it is what a certificate
           carries, so it stays verified. */
        if (filter_var($host, FILTER_VALIDATE_IP) === false) {
            return true;
        }

        /* An address, then. Verified unless it is private or loopback,
           where no public CA can vouch for whatever answers. */
        return filter_var(
            $host,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        ) !== false;
    }

    /**
     * @param list<string>|string $to
     * @return list<string>
     */
    private static function addresses(array|string $to): array
    {
        $list = is_string($to) ? preg_split('/[,;]+/', $to) : $to;
        $out  = [];

        foreach ($list ?: [] as $address) {
            $address = trim((string)$address);

            if ($address === '') {
                continue;
            }

            if (!filter_var($address, FILTER_VALIDATE_EMAIL)) {
                throw new InvalidArgumentException("\"$address\" is not an email address.");
            }

            /* The same person twice is one message, not two. */
            if (!in_array($address, $out, true)) {
                $out[] = $address;
            }
        }

        return $out;
    }

    /**
     * cURL's failures, said usefully.
     *
     * "Login denied" against Gmail means one thing almost every time,
     * and a person reading a cron log at seven on a Sunday should not
     * have to know that already.
     *
     * @param array{host:string,user:string,url:string,auth:string} $config
     */
    private static function explain(int $errNo, string $error, array $config): string
    {
        $where = ' (' . $config['url'] . ' as ' . $config['user'] . ')';

        return match ($errNo) {
            self::E_LOGIN => 'The mail server refused the login' . $where
                . ' using AUTH=' . $config['auth'] . '. '
                . 'If the server is Exchange, try MAIL_AUTH=NTLM in .env and a username in '
                . 'DOMAIN\user form. If it is Gmail, the password must be an App Password '
                . 'from myaccount.google.com/apppasswords with 2-Step Verification switched on '
                . 'first -- the account password is refused however correct it is. '
                . 'cURL said: ' . $error,

            self::E_CONNECT, self::E_TIMEOUT => 'Could not reach the mail server'
                . $where . '. The port is often closed for outgoing mail on a company network; '
                . 'ask whoever runs the server to allow it. cURL said: ' . $error,

            self::E_RESOLVE => 'No such mail server: "' . $config['host']
                . '" does not resolve. Check MAIL_HOST in .env. cURL said: ' . $error,

            self::E_SSL, self::E_CERT => 'The secure connection to the '
                . 'mail server failed' . $where . '. If the port is 465 set MAIL_SECURITY=ssl; '
                . 'if it is 587 set MAIL_SECURITY=tls. cURL said: ' . $error,

            default => 'The message was not sent' . $where . '. cURL said: ' . $error
                . ' (error ' . $errNo . ')',
        };
    }
}
