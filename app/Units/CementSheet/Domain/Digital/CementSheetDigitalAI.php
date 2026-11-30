<?php
declare(strict_types=1);

/*
 * Anwar Cement Sheet's own copy of DigitalAI.
 *
 * One of four. The same class exists under app/Units/Cement,
 * app/Units/CementSheet and app/Units/Ispat, and the shared original
 * is still at app/app/Domain\Digital\DigitalAI.php. They were identical the day this
 * was generated and are expected to diverge: this is the file to edit
 * to change how Anwar Cement Sheet behaves, and editing it cannot affect
 * another unit.
 *
 * Nothing calls CementSheetDigitalAI by name. The autoloader loads it for a
 * Anwar Cement Sheet session and aliases it to DigitalAI, so every existing
 * call site reaches this copy unchanged -- see the autoloader note in
 * app/bootstrap.php and docs/structure.md.
 *
 * The cost is the obvious one: a fault in logic all four units share
 * has to be fixed here and in the other three. Check the siblings
 * before assuming a fix is finished.
 */

/**
 * The AI behind Create & Post: captions, pictures, and a month's plan.
 *
 * Writing (captions, the plan) goes to Google Gemini first -- free, and
 * it can look at the picture -- and to DeepSeek when Gemini is busy,
 * over its free limit, or not set up. Pictures come from Cloudflare
 * Workers AI (FLUX), free up to a daily allowance.
 *
 * Keys live in .env on the server, never in the database and never in
 * the browser:
 *
 *   GEMINI_API_KEY=...        aistudio.google.com -> Get API key
 *   GEMINI_MODEL=gemini-flash-latest
 *   DEEPSEEK_API_KEY=...      platform.deepseek.com -> API keys
 *   DEEPSEEK_MODEL=deepseek-chat
 *   CF_ACCOUNT_ID=...         dash.cloudflare.com -> the account ID on the right
 *   CF_AI_TOKEN=...           My Profile -> API Tokens -> "Workers AI" template
 *   CF_IMAGE_MODEL=@cf/black-forest-labs/flux-1-schnell
 *   AI_DAILY_TEXT=300         per unit per day
 *   AI_DAILY_IMAGES=60        per unit per day
 *
 * When the company buys a paid AI, a new provider is one more method
 * here; nothing else in the system changes.
 *
 * Every call is written to dm_ai_log: who, what, which provider, how
 * long, and the error if it failed.
 */
final class CementSheetDigitalAI
{
    private const GEMINI_BASE = 'https://generativelanguage.googleapis.com/v1beta';
    private const DEEPSEEK_BASE = 'https://api.deepseek.com';
    private const CF_BASE = 'https://api.cloudflare.com/client/v4';

    public const TONES = ['Friendly', 'Professional', 'Promotional', 'Informative', 'Festive', 'Emotional', 'Bold'];
    public const LANGS = ['bn' => 'Bangla', 'en' => 'English', 'mix' => 'Bangla with an English line'];
    public const LENGTHS = ['short' => '1-2 lines', 'medium' => '3-5 lines', 'long' => '6-10 lines'];
    public const STYLES = [
        'photo' => 'realistic commercial photograph, natural light, sharp focus',
        'product' => 'clean studio product shot on a plain background, soft shadows',
        'illustration' => 'modern flat illustration, clean shapes',
        '3d' => 'polished 3D render, soft lighting',
        'festive' => 'festive celebratory scene, warm colours, Bangladeshi cultural motifs',
    ];

    /** Which providers are set up -- shown in Setup and used to grey out buttons. */
    public static function status(): array
    {
        $g = self::key('GEMINI_API_KEY') !== '';
        $d = self::key('DEEPSEEK_API_KEY') !== '';
        $c = self::key('CF_ACCOUNT_ID') !== '' && self::key('CF_AI_TOKEN') !== '';
        return [
            'text' => $g || $d, 'image' => $c,
            'providers' => [
                ['name' => 'Google Gemini', 'for' => 'Captions, month plan (reads the picture)', 'ready' => $g, 'env' => 'GEMINI_API_KEY',
                 'model' => self::model('GEMINI_MODEL', 'gemini-flash-latest')],
                ['name' => 'DeepSeek', 'for' => 'Backup for captions and the plan', 'ready' => $d, 'env' => 'DEEPSEEK_API_KEY',
                 'model' => self::model('DEEPSEEK_MODEL', 'deepseek-chat')],
                ['name' => 'Cloudflare Workers AI', 'for' => 'AI pictures', 'ready' => $c, 'env' => 'CF_ACCOUNT_ID + CF_AI_TOKEN',
                 'model' => self::model('CF_IMAGE_MODEL', '@cf/black-forest-labs/flux-1-schnell')],
            ],
            'limits' => ['text' => self::limit('AI_DAILY_TEXT', 300), 'images' => self::limit('AI_DAILY_IMAGES', 60)],
        ];
    }

    /* ============================================================
       CAPTIONS
    ============================================================ */

    /**
     * Three caption options for a post.
     *
     * @param array{prompt?:string,tone?:string,language?:string,length?:string,hashtags?:bool,emoji?:bool,cta?:bool,media_id?:int,activity_id?:int,draft?:string} $d
     * @return array{captions:list<array{text:string}>, provider:string, read_image:bool}
     */
    public static function caption(int $sbu, array $d): array
    {
        self::guard($sbu, 'CAPTION');
        $prompt = self::text($d['prompt'] ?? '', 1200);
        $draft = self::text($d['draft'] ?? '', 3000);
        $tone = in_array($d['tone'] ?? '', self::TONES, true) ? $d['tone'] : 'Friendly';
        $lang = isset(self::LANGS[$d['language'] ?? '']) ? $d['language'] : 'bn';
        $len = isset(self::LENGTHS[$d['length'] ?? '']) ? $d['length'] : 'medium';

        $plan = '';
        if (!empty($d['activity_id'])) {
            $r = CementSheetDigitalService::find((int)$d['activity_id']);
            if ($r && (int)$r['sbu_id'] === $sbu) {
                $plan = "Plan row: \"" . $r['title'] . "\"" . ($r['pillar'] ? ", pillar " . $r['pillar'] : '') . ($r['format'] ? ", format " . $r['format'] : '')
                      . ($r['brief'] ? ". Brief: " . mb_substr((string)$r['brief'], 0, 800) : '');
            }
        }
        if ($prompt === '' && $plan === '' && $draft === '' && empty($d['media_id'])) {
            throw new InvalidArgumentException('Say what the post is about, pick a plan row, or add a picture first.');
        }
        $image = !empty($d['media_id']) ? self::imageFor($sbu, (int)$d['media_id']) : null;

        $ask = "Write 3 different Facebook captions for this post.\n"
             . ($prompt !== '' ? "About the post: $prompt\n" : '')
             . ($plan !== '' ? "$plan\n" : '')
             . ($draft !== '' ? "The team's draft (improve it, keep the facts): $draft\n" : '')
             . ($image ? "A picture goes with the post; it is attached. Describe what matters in it only if it helps.\n" : '')
             . "Tone: $tone. Language: " . self::LANGS[$lang] . ". Length: " . self::LENGTHS[$len] . ".\n"
             . (!empty($d['emoji']) ? "Use a few fitting emoji.\n" : "No emoji.\n")
             . (!empty($d['hashtags']) ? "End with 3-6 hashtags, including the brand's own.\n" : "No hashtags.\n")
             . (!empty($d['cta']) ? "Close with the brand's contact line or call to action.\n" : '')
             . 'Reply as JSON only: {"captions":["...","...","..."]}';

        [$out, $provider, $usedImage] = self::write($sbu, 'CAPTION', self::system($sbu), $ask, $image, $prompt ?: $plan);
        $list = [];
        foreach ((array)($out['captions'] ?? []) as $c) {
            $t = trim(is_array($c) ? (string)($c['text'] ?? '') : (string)$c);
            if ($t !== '') $list[] = ['text' => mb_substr($t, 0, 5000)];
        }
        if (!$list) throw new RuntimeException('The AI answered without a caption. Try again, or change the prompt.');
        return ['captions' => array_slice($list, 0, 3), 'provider' => $provider, 'read_image' => $usedImage];
    }

    /* ============================================================
       PICTURES
    ============================================================ */

    /**
     * A picture from a description, filed in the media library.
     *
     * @param array{prompt:string,style?:string,aspect?:string} $d
     */
    public static function image(int $sbu, array $d): array
    {
        self::guard($sbu, 'IMAGE');
        $prompt = self::text($d['prompt'] ?? '', 900);
        if (mb_strlen($prompt) < 4) throw new InvalidArgumentException('Describe the picture you want.');
        if (self::key('CF_ACCOUNT_ID') === '' || self::key('CF_AI_TOKEN') === '') {
            throw new RuntimeException('AI pictures are not set up yet: CF_ACCOUNT_ID and CF_AI_TOKEN go in the server\'s .env file (Setup shows how).');
        }
        $style = self::STYLES[$d['style'] ?? ''] ?? self::STYLES['photo'];
        $aspect = ['square' => [1024, 1024], 'portrait' => [896, 1120], 'story' => [768, 1344], 'landscape' => [1344, 768]][$d['aspect'] ?? 'square'] ?? [1024, 1024];
        $brand = self::brand($sbu);
        /* Words in AI pictures come out garbled, Bangla worst of all: the brand designer adds the words. */
        $full = $prompt . '. Style: ' . $style . '. Setting: Bangladesh' . ($brand['about'] ? ' (' . mb_substr($brand['about'], 0, 160) . ')' : '')
              . '. No text, no letters, no logos, no watermark.';

        $model = self::model('CF_IMAGE_MODEL', '@cf/black-forest-labs/flux-1-schnell');
        $url = rtrim((string)(Env::get('CF_BASE', '') ?: self::CF_BASE), '/') . '/accounts/' . rawurlencode(self::key('CF_ACCOUNT_ID')) . '/ai/run/' . $model;
        $body = ['prompt' => $full];
        if (str_contains($model, 'flux-1-schnell')) $body['steps'] = 6;
        else { $body['width'] = $aspect[0]; $body['height'] = $aspect[1]; }

        $t0 = microtime(true);
        try {
            [$status, $raw, $type] = self::http('POST', $url, ['Authorization: Bearer ' . self::key('CF_AI_TOKEN'), 'Content-Type: application/json'], json_encode($body), 90);
            if ($status >= 400) throw new RuntimeException('Cloudflare said ' . $status . ': ' . self::errorText($raw));
            if (str_starts_with($type, 'image/')) $bin = $raw;
            else {
                $j = json_decode($raw, true);
                $b64 = $j['result']['image'] ?? null;
                if (!is_string($b64) || $b64 === '') throw new RuntimeException('Cloudflare answered without a picture: ' . self::errorText($raw));
                $bin = (string)base64_decode($b64, true);
            }
            if (strlen($bin) < 1000) throw new RuntimeException('The picture came back empty.');
            $item = CementSheetDigitalMedia::storeBytes($sbu, $bin, null, 'ai-' . date('Ymd-His'), 'AI: ' . mb_substr($prompt, 0, 120), 'AI', $prompt);
            self::log($sbu, 'IMAGE', 'cloudflare', $model, $prompt, true, null, $t0);
            if (CementSheetDigitalStudio::installed()) CementSheetDigitalStudio::event($sbu, 'ai_image', null, $item['id'], null, 'AI picture: ' . mb_substr($prompt, 0, 200));
            return $item;
        } catch (Throwable $e) {
            self::log($sbu, 'IMAGE', 'cloudflare', $model, $prompt, false, $e->getMessage(), $t0);
            throw $e instanceof RuntimeException ? $e : new RuntimeException($e->getMessage());
        }
    }

    /* ============================================================
       A MONTH'S PLAN
    ============================================================ */

    /**
     * Draft content rows for a month. Nothing is saved: the page shows
     * them, the team ticks what to keep, and only those are added.
     *
     * @param array{month:string,count?:int,focus?:string,language?:string} $d
     * @return array{rows:list<array>, provider:string}
     */
    public static function plan(int $sbu, array $d): array
    {
        self::guard($sbu, 'PLAN');
        [$month, $from, $to] = CementSheetDigitalService::month($d['month'] ?? null);
        $count = max(4, min(30, (int)($d['count'] ?? 12)));
        $focus = self::text($d['focus'] ?? '', 1200);
        $lang = isset(self::LANGS[$d['language'] ?? '']) ? $d['language'] : 'bn';

        /* What is already planned, so the AI fills gaps rather than repeating. */
        $have = array_map(static fn($r) => $r['date'] . ' ' . $r['title'], array_slice(CementSheetDigitalService::rows($sbu, $from, $to), 0, 40));
        $ask = "Plan $count Facebook posts for " . date('F Y', strtotime($from)) . " (dates $from to $to).\n"
             . ($focus !== '' ? "Focus this month: $focus\n" : '')
             . ($have ? "Already planned (do not repeat these):\n- " . implode("\n- ", $have) . "\n" : '')
             . "Spread the dates sensibly across the month; include days that matter in Bangladesh this month if they fit the brand.\n"
             . 'Pillars to choose from: ' . implode(', ', CementSheetDigitalService::PILLARS) . ".\n"
             . 'Formats to choose from: ' . implode(', ', CementSheetDigitalService::FORMATS) . ".\n"
             . 'Objectives to choose from: ' . implode(', ', CementSheetDigitalService::OBJECTIVES) . ".\n"
             . "Titles and briefs in English. Captions in " . self::LANGS[$lang] . ".\n"
             . 'Reply as JSON only: {"rows":[{"date":"YYYY-MM-DD","title":"...","pillar":"...","format":"...","objective":"...","brief":"what the creative shows, 1-2 sentences","caption":"..."}]}';

        [$out, $provider] = self::write($sbu, 'PLAN', self::system($sbu), $ask, null, $focus ?: 'month plan ' . $month);
        $rows = [];
        foreach ((array)($out['rows'] ?? []) as $r) {
            if (!is_array($r)) continue;
            $date = (string)($r['date'] ?? '');
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $date < $from || $date > $to) continue;
            $title = self::text($r['title'] ?? '', 200);
            if ($title === '') continue;
            $rows[] = [
                'date' => $date, 'title' => $title,
                'pillar' => self::pick((string)($r['pillar'] ?? ''), CementSheetDigitalService::PILLARS, 'Brand awareness'),
                'format' => self::pick((string)($r['format'] ?? ''), CementSheetDigitalService::FORMATS, 'Static image'),
                'objective' => self::pick((string)($r['objective'] ?? ''), CementSheetDigitalService::OBJECTIVES, 'Engagement'),
                'brief' => self::text($r['brief'] ?? '', 1000) ?: $title,
                'caption' => self::text($r['caption'] ?? '', 3000),
            ];
        }
        usort($rows, static fn($a, $b) => strcmp($a['date'], $b['date']));
        if (!$rows) throw new RuntimeException('The AI did not return a usable plan. Try again, or say more about the month.');
        return ['rows' => array_slice($rows, 0, $count), 'provider' => $provider];
    }

    /* ============================================================
       WRITING: Gemini, then DeepSeek
    ============================================================ */

    /**
     * @return array{0:array,1:string,2:bool} parsed JSON, provider, whether the picture was read
     */
    private static function write(int $sbu, string $kind, string $system, string $ask, ?array $image, string $what, ?float $temp = null): array
    {
        $errors = [];
        if (self::key('GEMINI_API_KEY') !== '') {
            $t0 = microtime(true);
            $model = self::model('GEMINI_MODEL', 'gemini-flash-latest');
            try {
                $parts = [['text' => $ask]];
                if ($image) $parts[] = ['inline_data' => ['mime_type' => $image['mime'], 'data' => base64_encode($image['bytes'])]];
                $body = ['systemInstruction' => ['parts' => [['text' => $system]]],
                         'contents' => [['role' => 'user', 'parts' => $parts]],
                         'generationConfig' => ['temperature' => $temp ?? 0.9, 'responseMimeType' => 'application/json']];
                $url = rtrim((string)(Env::get('GEMINI_BASE', '') ?: self::GEMINI_BASE), '/') . '/models/' . rawurlencode($model) . ':generateContent';
                [$status, $raw] = self::http('POST', $url, ['x-goog-api-key: ' . self::key('GEMINI_API_KEY'), 'Content-Type: application/json'], json_encode($body), 60);
                if ($status >= 400) throw new RuntimeException('Gemini said ' . $status . ': ' . self::errorText($raw));
                $j = json_decode($raw, true);
                $text = '';
                foreach ((array)($j['candidates'][0]['content']['parts'] ?? []) as $p) $text .= (string)($p['text'] ?? '');
                $out = self::json($text);
                self::log($sbu, $kind, 'gemini', $model, $what, true, null, $t0);
                return [$out, 'Gemini', (bool)$image];
            } catch (Throwable $e) {
                $errors[] = $e->getMessage();
                self::log($sbu, $kind, 'gemini', $model, $what, false, $e->getMessage(), $t0);
            }
        }
        if (self::key('DEEPSEEK_API_KEY') !== '') {
            $t0 = microtime(true);
            $model = self::model('DEEPSEEK_MODEL', 'deepseek-chat');
            try {
                $body = ['model' => $model, 'temperature' => $temp ?? 1.0, 'response_format' => ['type' => 'json_object'],
                         'messages' => [['role' => 'system', 'content' => $system],
                                        ['role' => 'user', 'content' => $ask . ($image ? "\n(The picture could not be shown to you; write from the text.)" : '')]]];
                $url = rtrim((string)(Env::get('DEEPSEEK_BASE', '') ?: self::DEEPSEEK_BASE), '/') . '/chat/completions';
                [$status, $raw] = self::http('POST', $url, ['Authorization: Bearer ' . self::key('DEEPSEEK_API_KEY'), 'Content-Type: application/json'], json_encode($body), 90);
                if ($status >= 400) throw new RuntimeException('DeepSeek said ' . $status . ': ' . self::errorText($raw));
                $j = json_decode($raw, true);
                $out = self::json((string)($j['choices'][0]['message']['content'] ?? ''));
                self::log($sbu, $kind, 'deepseek', $model, $what, true, null, $t0);
                return [$out, 'DeepSeek', false];
            } catch (Throwable $e) {
                $errors[] = $e->getMessage();
                self::log($sbu, $kind, 'deepseek', $model, $what, false, $e->getMessage(), $t0);
            }
        }
        if (!$errors) throw new RuntimeException('AI writing is not set up yet: GEMINI_API_KEY (or DEEPSEEK_API_KEY) goes in the server\'s .env file. Setup shows how.');
        throw new RuntimeException('The AI could not answer: ' . implode(' / ', array_map(static fn($e) => mb_substr($e, 0, 200), $errors)));
    }

    /**
     * Sort Facebook comments: what each person wants. Used by the Monitor
     * (DigitalMonitor), from the cron job as well as from the page, so it
     * does not need a signed-in person.
     *
     * @param array $items [['id' => 12, 'text' => '...', 'post' => 'first line of the post'], ...]
     * @return array{0: array<int, array>, 1: string} [id => [tag, sentiment, urgent, note]], provider
     */
    public static function sortComments(int $sbu, array $items): array
    {
        $u = Sbu::find($sbu) ?? ['name' => 'the company'];
        $b = self::brand($sbu);
        $system = "You sort Facebook comments left on the Page of {$u['name']}, Bangladesh (Anwar Group of Industries)."
            . ($b['about'] ? " What the company sells: {$b['about']}" : '')
            . " Comments may be in Bangla, English or Banglish. For EVERY comment return one item:\n"
            . '{"items":[{"id":<the id>,"tag":"QUESTION|LEAD|COMPLAINT|PRAISE|OTHER|SPAM","sentiment":"POSITIVE|NEUTRAL|NEGATIVE","urgent":true|false,"note":"<= 12 English words: what they want"}]}' . "\n"
            . "LEAD = wants to buy: asks the price, a dealer or shop, delivery, availability, or contact/inbox. "
            . "QUESTION = asks anything else. COMPLAINT = a problem with a product, delivery, a dealer or the company. "
            . "PRAISE = thanks or compliments. SPAM = ads, links to unrelated things, scams. OTHER = tags of friends, emojis, anything else. "
            . "urgent = true for an angry complaint, a safety or quality problem, or a lead asking to be contacted. "
            . "Answer with the JSON only.";
        $lines = [];
        foreach ($items as $it) {
            $lines[] = json_encode(['id' => $it['id'], 'post' => mb_substr((string)($it['post'] ?? ''), 0, 80), 'comment' => mb_substr((string)$it['text'], 0, 500)], JSON_UNESCAPED_UNICODE);
        }
        [$out, $provider] = self::write($sbu, 'COMMENTS', $system, "Comments, one per line:\n" . implode("\n", $lines), null,
            'Sort ' . count($items) . ' comments', 0.2);
        $res = [];
        foreach ((array)($out['items'] ?? $out) as $r) {
            if (!is_array($r) || !isset($r['id'])) continue;
            $tag = strtoupper((string)($r['tag'] ?? 'OTHER'));
            $sent = strtoupper((string)($r['sentiment'] ?? 'NEUTRAL'));
            $res[(int)$r['id']] = [
                'tag' => in_array($tag, ['QUESTION', 'LEAD', 'COMPLAINT', 'PRAISE', 'OTHER', 'SPAM'], true) ? $tag : 'OTHER',
                'sentiment' => in_array($sent, ['POSITIVE', 'NEUTRAL', 'NEGATIVE'], true) ? $sent : 'NEUTRAL',
                'urgent' => !empty($r['urgent']),
                'note' => mb_substr(trim((string)($r['note'] ?? '')), 0, 300) ?: null,
            ];
        }
        return [$res, strtolower($provider)];
    }

    /** What the AI is told about the brand, every time. */
    private static function system(int $sbu): string
    {
        $u = Sbu::find($sbu) ?? ['name' => 'the company'];
        $b = self::brand($sbu);
        return "You write social media posts for {$u['name']}, a company of Anwar Group of Industries (Anwars, since 1834), Bangladesh.\n"
             . ($b['about'] ? "About the brand: {$b['about']}\n" : '')
             . ($b['voice'] ? "Brand voice: {$b['voice']}\n" : '')
             . ($b['hashtags'] ? "Brand hashtags: {$b['hashtags']}\n" : '')
             . ($b['cta'] ? "Contact line / call to action: {$b['cta']}\n" : '')
             . ($b['avoid'] ? "Never: {$b['avoid']}\n" : '')
             . "Write natural, correct Bangla (Bengali script) when Bangla is asked for -- not transliteration. "
             . "Never invent prices, offers, phone numbers, awards or technical figures that were not given. "
             . "Never mention competitors. Keep it suitable for a family audience.";
    }

    /** The brand notes the team keeps in Setup, with sensible starting text. */
    public static function brand(int $sbu): array
    {
        $row = null;
        try {
            $st = Database::pdo()->prepare('SELECT about, voice, hashtags, cta, avoid FROM dm_brand WHERE sbu_id = ?');
            $st->execute([$sbu]);
            $row = $st->fetch() ?: null;
        } catch (Throwable $e) { /* 021 not run yet */ }
        /*
         * Each unit's own starting text lives in its own folder now --
         * app/Units/Polymer, app/Units/CementSheet and so on, behind
         * UnitProfile::brandDefaults(). This service used to carry a
         * match on sbu.code listing all four companies, which meant a
         * shared service had to know which company it was serving in
         * order to describe it.
         *
         * A unit with no profile -- Head Office, which publishes
         * nothing, or an operating unit added before its folder is
         * written -- keeps the neutral fallback this always had.
         */
        $start = Unit::forSbu($sbu)?->brandDefaults()
            ?? ['about' => '', 'voice' => '', 'hashtags' => '#Anwars'];
        $out = ['about' => '', 'voice' => '', 'hashtags' => '', 'cta' => '', 'avoid' => '', 'saved' => (bool)$row];
        foreach (['about', 'voice', 'hashtags', 'cta', 'avoid'] as $k) {
            $out[$k] = trim((string)($row[$k] ?? '')) !== '' ? (string)$row[$k] : (string)($start[$k] ?? '');
        }
        return $out;
    }

    public static function saveBrand(int $sbu, array $d): array
    {
        if (!CementSheetDigitalService::canEdit($sbu, 'digital_setup')) throw new RuntimeException('Only someone who can edit Digital Marketing -> Setup in this unit can change its brand notes.');
        $v = static fn(string $k, int $n) => mb_substr(trim(clean_text((string)($d[$k] ?? ''))), 0, $n) ?: null;
        Database::pdo()->prepare('INSERT INTO dm_brand (sbu_id, about, voice, hashtags, cta, avoid, updated_by) VALUES (?,?,?,?,?,?,?)
                                  ON DUPLICATE KEY UPDATE about = VALUES(about), voice = VALUES(voice), hashtags = VALUES(hashtags),
                                    cta = VALUES(cta), avoid = VALUES(avoid), updated_by = VALUES(updated_by)')
            ->execute([$sbu, $v('about', 1500), $v('voice', 600), $v('hashtags', 300), $v('cta', 300), $v('avoid', 600), $_SESSION['user_id'] ?? null]);
        return self::brand($sbu);
    }

    /* ============================================================
       PLUMBING
    ============================================================ */

    /** Session unit, edit right, and today's allowance. */
    private static function guard(int $sbu, string $kind): void
    {
        if (!CementSheetDigitalService::canEdit($sbu, $kind === 'PLAN' ? 'digital' : 'digital_post')) throw new RuntimeException('Your role does not let you use the AI here.');
        $limit = $kind === 'IMAGE' ? self::limit('AI_DAILY_IMAGES', 60) : self::limit('AI_DAILY_TEXT', 300);
        try {
            $st = Database::pdo()->prepare('SELECT COUNT(*) FROM dm_ai_log WHERE sbu_id = ? AND kind ' . ($kind === 'IMAGE' ? "= 'IMAGE'" : "IN ('CAPTION','PLAN')") . ' AND ok = 1 AND created_at >= CURDATE()');
            $st->execute([$sbu]);
            if ((int)$st->fetchColumn() >= $limit) {
                throw new RuntimeException('Today\'s AI ' . ($kind === 'IMAGE' ? 'picture' : 'writing') . ' allowance (' . $limit . ') for this unit is used up. It resets at midnight.');
            }
        } catch (PDOException $e) {
            throw new RuntimeException('Run database/021_digital_studio.sql first.');
        }
        if (function_exists('set_time_limit')) @set_time_limit(150);
    }

    /** A picture from the library for Gemini to look at: the file if small, else its thumbnail. */
    private static function imageFor(int $sbu, int $id): ?array
    {
        $m = CementSheetDigitalMedia::row($id);
        if (!$m || (int)$m['sbu_id'] !== $sbu || $m['kind'] !== 'IMAGE') return null;
        $root = CementSheetDigitalMedia::root();
        foreach ([[$m['file_key'], $m['mime_type']], [$m['thumb_key'], 'image/jpeg']] as [$key, $mime]) {
            if ($key && is_file($root . '/' . $key) && filesize($root . '/' . $key) <= 3.5 * 1024 * 1024
                && in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
                return ['mime' => $mime, 'bytes' => (string)file_get_contents($root . '/' . $key)];
            }
        }
        return null;
    }

    /**
     * @return array{0:int,1:string,2:string} status, body, content type
     */
    private static function http(string $method, string $url, array $headers, ?string $body, int $timeout): array
    {
        if (!function_exists('curl_init')) throw new RuntimeException('This server has no cURL, so it cannot reach the AI.');
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
        ]);
        if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        $raw = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $type = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($raw === false || $status === 0) throw new RuntimeException('Could not reach ' . (parse_url($url, PHP_URL_HOST) ?: 'the AI') . ($err ? ' (' . $err . ')' : '') . '.');
        return [$status, (string)$raw, strtolower($type)];
    }

    /** The JSON inside an answer, even when it is wrapped in ``` fences. */
    private static function json(string $text): array
    {
        $t = trim($text);
        if (preg_match('/```(?:json)?\s*(.+?)```/s', $t, $m)) $t = trim($m[1]);
        $j = json_decode($t, true);
        if (!is_array($j)) {
            $a = strpos($t, '{'); $b = strrpos($t, '}');
            if ($a !== false && $b > $a) $j = json_decode(substr($t, $a, $b - $a + 1), true);
        }
        if (!is_array($j)) throw new RuntimeException('The AI did not answer in the expected form.');
        return $j;
    }

    private static function errorText(string $raw): string
    {
        $j = json_decode($raw, true);
        $m = $j['error']['message'] ?? $j['errors'][0]['message'] ?? $j['message'] ?? null;
        return mb_substr(is_string($m) ? $m : trim(strip_tags($raw)), 0, 300) ?: 'no details';
    }

    private static function log(int $sbu, string $kind, string $provider, string $model, string $prompt, bool $ok, ?string $error, float $t0): void
    {
        try {
            Database::pdo()->prepare('INSERT INTO dm_ai_log (sbu_id, user_id, kind, provider, model, prompt, ok, error, ms) VALUES (?,?,?,?,?,?,?,?,?)')
                ->execute([$sbu, $_SESSION['user_id'] ?? null, $kind, $provider, mb_substr($model, 0, 100), mb_substr($prompt, 0, 1000),
                           $ok ? 1 : 0, $error !== null ? mb_substr($error, 0, 500) : null, (int)round((microtime(true) - $t0) * 1000)]);
        } catch (Throwable $e) { /* the log never stops the work */ }
    }

    private static function key(string $name): string
    {
        return trim((string)Env::get($name, ''));
    }

    private static function model(string $name, string $default): string
    {
        $m = trim((string)Env::get($name, ''));
        return $m !== '' && preg_match('~^[@A-Za-z0-9._/:-]+$~', $m) ? $m : $default;
    }

    private static function limit(string $name, int $default): int
    {
        $n = (int)Env::get($name, $default);
        return $n > 0 ? $n : $default;
    }

    private static function text(mixed $v, int $max): string
    {
        return mb_substr(trim(clean_text((string)$v)), 0, $max);
    }

    /** The list value the AI meant, matched loosely. */
    private static function pick(string $v, array $list, string $default): string
    {
        $v = mb_strtolower(trim($v));
        foreach ($list as $x) if (mb_strtolower($x) === $v) return $x;
        foreach ($list as $x) if ($v !== '' && (str_contains(mb_strtolower($x), $v) || str_contains($v, mb_strtolower($x)))) return $x;
        return $default;
    }
}