<?php
declare(strict_types=1);

/*
 * Anwar Cement Sheet's own copy of DigitalMedia.
 *
 * One of four. The same class exists under app/Units/Cement,
 * app/Units/CementSheet and app/Units/Ispat, and the shared original
 * is still at app/app/Domain\Digital\DigitalMedia.php. They were identical the day this
 * was generated and are expected to diverge: this is the file to edit
 * to change how Anwar Cement Sheet behaves, and editing it cannot affect
 * another unit.
 *
 * Nothing calls CementSheetDigitalMedia by name. The autoloader loads it for a
 * Anwar Cement Sheet session and aliases it to DigitalMedia, so every existing
 * call site reaches this copy unchanged -- see the autoloader note in
 * app/bootstrap.php and docs/structure.md.
 *
 * The cost is the obvious one: a fault in logic all four units share
 * has to be fixed here and in the other three. Check the siblings
 * before assuming a fix is finished.
 */

/**
 * The media library: every image and video uploaded for a post.
 *
 * Files live in storage/media, beside app/ and outside the web root,
 * so nothing is reachable by guessing a URL. They are served by
 * media-file.php to a signed-in user of the unit, or to anyone holding
 * a signed link that expires -- the way Facebook will fetch a file at
 * publishing time (phase 3) without a login.
 *
 * Uploads arrive in pieces (chunk() then finish()), so cPanel's upload
 * size limit never decides how big a video can be. Each finished file
 * is fingerprinted (SHA-256): the same file uploaded twice is stored
 * once and the second upload returns the first.
 *
 *   storage/media/<unit>/<yyyy>/<mm>/<sha256>.<ext>
 *   storage/media/<unit>/thumbs/<sha256>.jpg
 *   storage/media/tmp/<upload id>/<n>.part        (while uploading)
 */
final class CementSheetDigitalMedia
{
    public const MAX_BYTES = 1024 * 1024 * 1024;   /* 1 GB a file */
    private const TYPES = [
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif',
        'mp4' => 'video/mp4', 'm4v' => 'video/mp4', 'mov' => 'video/quicktime', 'webm' => 'video/webm',
    ];

    public static function root(): string
    {
        $dir = Paths::storage('media');
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException('The media folder cannot be created. Ask the host to make storage/ writable.');
        }
        /* Belt and braces: if storage/ is ever inside the web root, it still serves nothing. */
        $ht = dirname($dir) . '/.htaccess';
        if (!is_file($ht)) @file_put_contents($ht, "Require all denied\nDeny from all\n");
        return $dir;
    }

    /** How big a piece the browser may send, from this server's own limits. */
    public static function limits(): array
    {
        $bytes = static function (string $v): int {
            $v = trim($v);
            if ($v === '' || $v === '-1') return PHP_INT_MAX;
            $n = (int)$v;
            return match (strtolower(substr($v, -1))) { 'g' => $n << 30, 'm' => $n << 20, 'k' => $n << 10, default => $n };
        };
        $cap = min($bytes((string)ini_get('upload_max_filesize')), $bytes((string)ini_get('post_max_size')));
        $chunk = (int)max(256 * 1024, min(8 * 1024 * 1024, $cap - 256 * 1024));
        return ['chunk' => $chunk, 'max' => self::MAX_BYTES, 'types' => array_keys(self::TYPES)];
    }

    /* ============================================================
       UPLOAD
    ============================================================ */

    /** One piece of a file, stored as it came. */
    public static function chunk(string $upload, int $index, int $total, array $file): array
    {
        self::sbuForWrite();
        if (!preg_match('/^[a-f0-9]{16,40}$/', $upload)) throw new InvalidArgumentException('Bad upload id.');
        if ($index < 0 || $total < 1 || $index >= $total || $total > 5000) throw new InvalidArgumentException('Bad piece number.');
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string)($file['tmp_name'] ?? ''))) {
            throw new InvalidArgumentException('A piece of the file did not arrive (upload error ' . (int)($file['error'] ?? -1) . '). Try again.');
        }
        $dir = self::tmp($upload);
        if (!move_uploaded_file((string)$file['tmp_name'], $dir . '/' . $index . '.part')) {
            throw new RuntimeException('The server could not save the upload. Check that storage/ is writable.');
        }
        return ['received' => $index + 1, 'of' => $total];
    }

    private static function tmp(string $upload): string
    {
        $dir = self::root() . '/tmp/' . Sbu::id() . '-' . $upload;
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) throw new RuntimeException('The upload folder cannot be created.');
        return $dir;
    }

    /**
     * Put the pieces together, check the file, fingerprint it, file it.
     *
     * @param array{upload:string,total:int,name:string,size:int,width?:int,height?:int,duration?:float,thumb?:string,activity_id?:int,title?:string} $d
     */
    public static function finish(array $d): array
    {
        $sbu = self::sbuForWrite();
        $upload = (string)($d['upload'] ?? '');
        if (!preg_match('/^[a-f0-9]{16,40}$/', $upload)) throw new InvalidArgumentException('Bad upload id.');
        $total = (int)($d['total'] ?? 0);
        $name = mb_substr(trim(basename((string)($d['name'] ?? 'file'))), 0, 200) ?: 'file';
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!isset(self::TYPES[$ext])) throw new InvalidArgumentException('Only images (JPG, PNG, WebP, GIF) and videos (MP4, MOV, WebM) can go in the library.');

        $dir = self::tmp($upload);
        $whole = $dir . '/whole';
        $out = fopen($whole, 'wb');
        if (!$out) throw new RuntimeException('The server could not assemble the file.');
        try {
            for ($i = 0; $i < $total; $i++) {
                $part = $dir . '/' . $i . '.part';
                if (!is_file($part)) throw new InvalidArgumentException('Piece ' . ($i + 1) . ' of ' . $total . ' is missing. Upload the file again.');
                $in = fopen($part, 'rb');
                stream_copy_to_stream($in, $out);
                fclose($in);
            }
        } finally {
            fclose($out);
        }
        $size = filesize($whole);
        try {
            if ($size !== (int)($d['size'] ?? -1)) throw new InvalidArgumentException('The file arrived incomplete (' . $size . ' of ' . (int)($d['size'] ?? 0) . ' bytes). Upload it again.');
            if ($size > self::MAX_BYTES) throw new InvalidArgumentException('Files over 1 GB are not accepted.');
            $mime = self::mimeOf($whole);
            $kind = str_starts_with($mime, 'image/') ? 'IMAGE' : (str_starts_with($mime, 'video/') || $mime === 'application/mp4' ? 'VIDEO' : null);
            if (!$kind || !in_array($mime, array_merge(array_values(self::TYPES), ['application/mp4', 'video/x-m4v']), true)) {
                throw new InvalidArgumentException('"' . $name . '" is not an image or video the library accepts (it reads as ' . $mime . ').');
            }
            $sha = hash_file('sha256', $whole);

            $pdo = Database::pdo();
            $st = $pdo->prepare('SELECT * FROM dm_media WHERE sbu_id = ? AND sha256 = ?');
            $st->execute([$sbu, $sha]);
            $dup = $st->fetch();
            $activity = !empty($d['activity_id']) ? self::activity((int)$d['activity_id'], $sbu) : null;

            if ($dup && !$dup['deleted_at'] && is_file(self::root() . '/' . $dup['file_key'])) {
                /* A file on no post goes onto this one; a file already on another post stays there. */
                if ($activity && !$dup['activity_id']) {
                    $pdo->prepare('UPDATE dm_media SET activity_id = ? WHERE id = ?')->execute([$activity, $dup['id']]);
                }
                $item = self::item((int)$dup['id']);
                return $item + ['duplicate' => true, 'note' => $activity && $item['activity_id'] !== $activity && $item['post']
                    ? 'This file is already on "' . $item['post']['title'] . '". Take it off that post in the Media library first, or upload a different file.'
                    : 'Already in the library.'];
            }

            $key = $sbu . '/' . date('Y') . '/' . date('m') . '/' . $sha . '.' . ($ext === 'jpeg' ? 'jpg' : $ext);
            $dest = self::root() . '/' . $key;
            if (!is_dir(dirname($dest))) @mkdir(dirname($dest), 0750, true);
            if (!rename($whole, $dest)) throw new RuntimeException('The server could not file the upload.');
            $thumb = self::thumb($sbu, $sha, (string)($d['thumb'] ?? ''), $kind === 'IMAGE' ? $dest : null);

            $vals = [$activity, $kind, $key, $thumb, $name, $mime, $size,
                     self::intOrNull($d['width'] ?? null), self::intOrNull($d['height'] ?? null),
                     isset($d['duration']) && is_numeric($d['duration']) ? round((float)$d['duration'], 2) : null,
                     mb_substr(trim((string)($d['title'] ?? '')), 0, 255) ?: null, $_SESSION['user_id'] ?? null];
            $source = ($d['source'] ?? '') === 'DESIGN' ? 'DESIGN' : 'UPLOAD';
            if ($dup) {
                $pdo->prepare('UPDATE dm_media SET activity_id = ?, kind = ?, file_key = ?, thumb_key = ?, file_name = ?, mime_type = ?, size_bytes = ?,
                               width = ?, height = ?, duration_s = ?, title = ?, uploaded_by = ?, deleted_at = NULL, created_at = NOW() WHERE id = ?')
                    ->execute(array_merge($vals, [$dup['id']]));
                $id = (int)$dup['id'];
            } else {
                $pdo->prepare('INSERT INTO dm_media (activity_id, kind, file_key, thumb_key, file_name, mime_type, size_bytes, width, height, duration_s, title, uploaded_by, sbu_id, sha256)
                               VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute(array_merge($vals, [$sbu, $sha]));
                $id = (int)$pdo->lastInsertId();
            }
            self::setSource($id, $source, null);
            self::event($sbu, $source === 'DESIGN' ? 'design' : 'upload', $id, $activity, ($source === 'DESIGN' ? 'Designed ' : 'Uploaded ') . $name);
            return self::item($id);
        } finally {
            self::clearDir($dir);
            self::sweep();
        }
    }

    /**
     * What a file really is, read from its first bytes.
     *
     * Not from the name, which anyone can change, and not only from
     * PHP's fileinfo extension: cPanel installs that as a separate
     * package, and on a server without it every upload failed with
     * "Unexpected server error". The formats the library takes all
     * announce themselves in their opening bytes; fileinfo, when it is
     * there, is asked only about anything else.
     */
    public static function mimeOf(string $path): string
    {
        $h = (string)@file_get_contents($path, false, null, 0, 64);
        if (strncmp($h, "\xFF\xD8\xFF", 3) === 0) return 'image/jpeg';
        if (strncmp($h, "\x89PNG\r\n\x1A\n", 8) === 0) return 'image/png';
        if (strncmp($h, 'GIF87a', 6) === 0 || strncmp($h, 'GIF89a', 6) === 0) return 'image/gif';
        if (strncmp($h, 'RIFF', 4) === 0 && substr($h, 8, 4) === 'WEBP') return 'image/webp';
        if (strncmp($h, "\x1A\x45\xDF\xA3", 4) === 0) return 'video/webm';
        if (substr($h, 4, 4) === 'ftyp') {
            $brand = substr($h, 8, 4);
            if ($brand === 'qt  ') return 'video/quicktime';
            if (in_array(strtolower(trim($brand)), ['heic', 'heix', 'mif1', 'msf1', 'avif'], true)) return 'image/heic';
            return 'video/mp4';
        }
        if (class_exists('finfo')) {
            $m = (new finfo(FILEINFO_MIME_TYPE))->file($path);
            if (is_string($m) && $m !== '') return $m;
        }
        return 'application/octet-stream';
    }

    /** A small JPEG for the grid: the one the browser drew, or made here from the image. */
    private static function thumb(int $sbu, string $sha, string $dataUrl, ?string $image): ?string
    {
        $key = $sbu . '/thumbs/' . $sha . '.jpg';
        $path = self::root() . '/' . $key;
        if (!is_dir(dirname($path))) @mkdir(dirname($path), 0750, true);
        if (preg_match('~^data:image/(jpeg|png|webp);base64,~', $dataUrl, $m)) {
            $bin = base64_decode(substr($dataUrl, strlen($m[0])), true);
            if ($bin !== false && strlen($bin) < 1024 * 1024 && @getimagesizefromstring($bin)) {
                file_put_contents($path, $bin);
                return $key;
            }
        }
        if ($image && function_exists('imagecreatefromstring') && filesize($image) < 40 * 1024 * 1024) {
            $src = @imagecreatefromstring((string)file_get_contents($image));
            if ($src) {
                $w = imagesx($src); $h = imagesy($src); $s = min(1, 480 / max($w, $h));
                $dst = imagecreatetruecolor(max(1, (int)($w * $s)), max(1, (int)($h * $s)));
                imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
                imagecopyresampled($dst, $src, 0, 0, 0, 0, imagesx($dst), imagesy($dst), $w, $h);
                imagejpeg($dst, $path, 78);
                imagedestroy($src); imagedestroy($dst);
                return $key;
            }
        }
        return null;
    }

    private static function intOrNull(mixed $v): ?int
    {
        return is_numeric($v) && (int)$v > 0 ? (int)$v : null;
    }

    private static function clearDir(string $dir): void
    {
        foreach (glob($dir . '/*') ?: [] as $f) @unlink($f);
        @rmdir($dir);
    }

    /** Uploads abandoned half way are cleared after a day. */
    private static function sweep(): void
    {
        foreach (glob(self::root() . '/tmp/*', GLOB_ONLYDIR) ?: [] as $d) {
            if (filemtime($d) < time() - 86400) self::clearDir($d);
        }
    }

    private static function sbuForWrite(): int
    {
        $sbu = Sbu::idOrNull() ?? 0;
        if (!CementSheetDigitalService::canEdit($sbu, ['digital_media', 'digital_post'])) throw new RuntimeException('Your role does not let you add to this unit\'s media library.');
        return $sbu;
    }

    /* ============================================================
       THE PICTURE BEHIND A POST LINK

       A post already on Facebook has its picture there. The page's
       preview image (og:image -- what WhatsApp shows when the link is
       pasted) is fetched once, kept in the library and put on the post,
       so the plan and the results show it. Facebook's own preview
       links expire, which is why the picture is copied rather than
       linked. Phase 2 will take it from Meta's API instead.
    ============================================================ */

    /** Hosts a post link may point at: the pages fetched are these, never an address inside the network. */
    private const LINK_HOSTS = ['facebook.com', 'fb.com', 'fb.watch', 'instagram.com', 'youtube.com', 'youtu.be',
        'linkedin.com', 'tiktok.com', 'x.com', 'twitter.com'];
    private const LINK_MAX_PAGE = 3 * 1024 * 1024;
    private const LINK_MAX_IMAGE = 12 * 1024 * 1024;

    /**
     * Fetch pictures for the unit's posts that have a link and no image.
     * A few per call, so no request runs past the host's time limit; the
     * page calls again until none are left.
     *
     * @return array{done:int, failed:list<array{id:int,title:string,reason:string}>, left:int}
     */
    public static function fromLinks(int $sbu, string $from, string $to, int $batch = 3): array
    {
        if ($sbu !== self::sbuForWrite()) throw new RuntimeException('Only the unit\'s own team can add pictures.');
        $memo = self::memo();
        $st = Database::pdo()->prepare(
            "SELECT a.id, a.title, a.proof_link FROM activities a
               JOIN activity_types t ON t.id = a.activity_type_id AND t.category = 'DIGITAL'
              WHERE a.sbu_id = ? AND a.deleted_at IS NULL AND a.planned_date BETWEEN ? AND ?
                AND (a.proof_link LIKE 'http%' OR EXISTS (SELECT 1 FROM dm_posts p WHERE p.activity_id = a.id AND p.picture_url IS NOT NULL))
                AND NOT EXISTS (SELECT 1 FROM dm_media m WHERE m.activity_id = a.id AND m.deleted_at IS NULL)
              ORDER BY a.planned_date DESC, a.id DESC");
        $st->execute([$sbu, $from, $to]);
        $todo = array_values(array_filter($st->fetchAll(), static fn($r) =>
            !isset($memo[$r['id']]) || $memo[$r['id']]['at'] < time() - 3 * 86400 || ($memo[$r['id']]['link'] ?? null) !== $r['proof_link']));
        $done = 0; $failed = [];
        foreach (array_slice($todo, 0, $batch) as $r) {
            try {
                self::fromLink((int)$r['id']);
                unset($memo[$r['id']]);
                $done++;
            } catch (Throwable $e) {
                $memo[$r['id']] = ['at' => time(), 'link' => $r['proof_link'], 'reason' => $e->getMessage()];
                $failed[] = ['id' => (int)$r['id'], 'title' => (string)$r['title'], 'reason' => $e->getMessage()];
            }
        }
        self::memo($memo);
        return ['done' => $done, 'failed' => $failed, 'left' => max(0, count($todo) - $batch)];
    }

    /** One post: read its link, find the preview picture, keep it, put it on the post. */
    public static function fromLink(int $activityId): array
    {
        $sbu = self::sbuForWrite();
        self::activity($activityId, $sbu);
        $st = Database::pdo()->prepare('SELECT a.proof_link, p.picture_url FROM activities a
                                          LEFT JOIN dm_posts p ON p.activity_id = a.id AND p.picture_url IS NOT NULL WHERE a.id = ? LIMIT 1');
        $st->execute([$activityId]);
        [$link, $pic] = $st->fetch(PDO::FETCH_NUM) ?: [null, null];
        /* The picture Meta gave for the matched Facebook post beats reading the page. */
        if ($pic) {
            try { return self::attachImageUrl($sbu, $activityId, (string)$pic, 'FACEBOOK'); } catch (Throwable) { /* expired: read the link instead */ }
        }
        $link = trim((string)$link);
        if (!preg_match('~^https?://~i', $link)) throw new InvalidArgumentException('The post has no link to read a picture from.');

        $img = null;
        if (preg_match('~\.(jpe?g|png|webp|gif)(\?|$)~i', $link)) {
            $img = $link;
        } elseif (preg_match('~(?:youtube\.com/(?:watch\?v=|shorts/|embed/)|youtu\.be/)([\w-]{11})~', $link, $y)) {
            $img = 'https://i.ytimg.com/vi/' . $y[1] . '/hqdefault.jpg';
        } else {
            [$code0, $html] = self::fetch($link, self::LINK_MAX_PAGE, true);
            if ($code0 >= 400) throw new RuntimeException('The link answered ' . $code0 . ' -- the post may be private or deleted.');
            $img = self::ogImage($html);
            if (!$img) throw new RuntimeException('The page has no preview picture (the post may be private, or need a login to see).');
        }
        return self::attachImageUrl($sbu, $activityId, $img);
    }

    /**
     * Download a picture and put it on a post. No session needed: the
     * Facebook sync calls this for the unit it is writing for.
     */
    public static function attachImageUrl(int $sbu, int $activityId, string $img, string $source = 'LINK'): array
    {
        $st = Database::pdo()->prepare('SELECT COALESCE(legacy_id, activity_code) FROM activities WHERE id = ? AND sbu_id = ?');
        $st->execute([$activityId, $sbu]);
        $code = (string)$st->fetchColumn();
        if ($code === '') throw new RuntimeException('That post was not found.');
        [$code1, $bin] = self::fetch($img, self::LINK_MAX_IMAGE, false);
        if ($code1 >= 400 || $bin === '') throw new RuntimeException('The picture could not be downloaded (' . $code1 . ').');
        return self::storeBytes($sbu, $bin, $activityId, 'post-picture-' . preg_replace('/[^A-Za-z0-9-]+/', '', $code),
            'Picture from the post link', $source, null);
    }

    /**
     * File a picture made or fetched on the server (a post's picture, an
     * AI image) the way an upload is filed: fingerprinted, deduplicated,
     * thumbnailed. No session needed; the caller names the unit.
     */
    public static function storeBytes(int $sbu, string $bin, ?int $activityId, string $stem, string $title, string $source, ?string $prompt): array
    {
        $tmp = self::root() . '/tmp/bin-' . bin2hex(random_bytes(8));
        if (!is_dir(dirname($tmp))) @mkdir(dirname($tmp), 0750, true);
        file_put_contents($tmp, $bin);
        try {
            $mime = self::mimeOf($tmp);
            if (!str_starts_with($mime, 'image/') || $mime === 'image/heic') throw new RuntimeException('That is not a picture the library can keep (' . $mime . ').');
            $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'][$mime] ?? 'jpg';
            $sha = hash_file('sha256', $tmp);
            $size = (int)filesize($tmp);
            $dim = @getimagesize($tmp) ?: [null, null];
            $pdo = Database::pdo();
            $ex = $pdo->prepare('SELECT id, activity_id, deleted_at FROM dm_media WHERE sbu_id = ? AND sha256 = ?');
            $ex->execute([$sbu, $sha]);
            $dup = $ex->fetch();
            if ($dup && !$dup['deleted_at']) {
                if ($activityId && !$dup['activity_id']) $pdo->prepare('UPDATE dm_media SET activity_id = ? WHERE id = ?')->execute([$activityId, $dup['id']]);
                return self::itemFor((int)$dup['id']);
            }
            $key = $sbu . '/' . date('Y') . '/' . date('m') . '/' . $sha . '.' . $ext;
            $dest = self::root() . '/' . $key;
            if (!is_dir(dirname($dest))) @mkdir(dirname($dest), 0750, true);
            if (!rename($tmp, $dest)) throw new RuntimeException('The server could not file the picture.');
            $thumb = self::thumb($sbu, $sha, '', $dest);
            $name = mb_substr($stem, 0, 180) . '.' . $ext;
            $vals = [$activityId, 'IMAGE', $key, $thumb, $name, $mime, $size, $dim[0] ?: null, $dim[1] ?: null, null,
                     mb_substr($title, 0, 255), $_SESSION['user_id'] ?? null];
            if ($dup) {
                $pdo->prepare('UPDATE dm_media SET activity_id = ?, kind = ?, file_key = ?, thumb_key = ?, file_name = ?, mime_type = ?, size_bytes = ?,
                               width = ?, height = ?, duration_s = ?, title = ?, uploaded_by = ?, deleted_at = NULL, created_at = NOW() WHERE id = ?')
                    ->execute(array_merge($vals, [$dup['id']]));
                $id = (int)$dup['id'];
            } else {
                $pdo->prepare('INSERT INTO dm_media (activity_id, kind, file_key, thumb_key, file_name, mime_type, size_bytes, width, height, duration_s, title, uploaded_by, sbu_id, sha256)
                               VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute(array_merge($vals, [$sbu, $sha]));
                $id = (int)$pdo->lastInsertId();
            }
            self::setSource($id, $source, $prompt);
            return self::itemFor($id);
        } finally {
            if (is_file($tmp)) @unlink($tmp);
        }
    }

    /** Where a file came from, once the 021 columns exist. */
    private static function setSource(int $id, string $source, ?string $prompt): void
    {
        if (!self::hasSource()) return;
        Database::pdo()->prepare('UPDATE dm_media SET source = ?, ai_prompt = ? WHERE id = ?')
            ->execute([in_array($source, ['UPLOAD', 'LINK', 'FACEBOOK', 'AI', 'DESIGN'], true) ? $source : 'UPLOAD',
                       $prompt !== null ? mb_substr($prompt, 0, 1000) : null, $id]);
    }

    private static ?bool $hasSource = null;
    private static function hasSource(): bool
    {
        if (self::$hasSource === null) {
            try { self::$hasSource = (bool)Database::pdo()->query("SHOW COLUMNS FROM dm_media LIKE 'source'")->fetch(); }
            catch (Throwable $e) { self::$hasSource = false; }
        }
        return self::$hasSource;
    }

    /** A line in the studio's history, when 021 is installed. */
    private static function event(int $sbu, string $kind, int $mediaId, ?int $activityId, string $text): void
    {
        if (class_exists('CementSheetDigitalStudio') && CementSheetDigitalStudio::installed()) {
            CementSheetDigitalStudio::event($sbu, $kind, null, $mediaId, $activityId, $text);
        }
    }

    /** The preview picture a page names for itself. */
    public static function ogImage(string $html): ?string
    {
        foreach (['og:image:secure_url', 'og:image', 'twitter:image', 'twitter:image:src'] as $p) {
            $q = preg_quote($p, '~');
            if (preg_match('~<meta[^>]+(?:property|name)=["\']' . $q . '["\'][^>]*content=["\']([^"\']+)["\']~i', $html, $m)
                || preg_match('~<meta[^>]+content=["\']([^"\']+)["\'][^>]*(?:property|name)=["\']' . $q . '["\']~i', $html, $m)) {
                $u = html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                /* A login wall offers Facebook's own logo as the picture; that is not the post. */
                if (preg_match('~/rsrc\.php/|/images/fb_icon|facebook\.com/images/|/images/logos/~i', $u)) continue;
                if (preg_match('~^https?://~i', $u)) return $u;
            }
        }
        return null;
    }

    /**
     * GET a URL, following redirects one hop at a time so every hop is
     * checked: http(s) only, a public address only, and for a post page
     * one of the social sites. Nothing inside the network can be asked for.
     *
     * @return array{0:int,1:string} status, body
     */
    private static function fetch(string $url, int $max, bool $page): array
    {
        if (!function_exists('curl_init')) throw new RuntimeException('This server has no cURL, so it cannot read post links.');
        for ($hop = 0; $hop < 6; $hop++) {
            $p = parse_url($url);
            $host = strtolower((string)($p['host'] ?? ''));
            if (!in_array(strtolower((string)($p['scheme'] ?? '')), ['http', 'https'], true) || $host === '') throw new RuntimeException('Not a web link.');
            if ($page) {
                $ok = false;
                foreach (self::LINK_HOSTS as $h) if ($host === $h || str_ends_with($host, '.' . $h)) $ok = true;
                if (!$ok) throw new RuntimeException('Pictures are read only from Facebook, Instagram, YouTube, LinkedIn, TikTok or X links.');
            }
            $ips = gethostbynamel($host) ?: [];
            if (!$ips) throw new RuntimeException('The link\'s site could not be found (' . $host . ').');
            foreach ($ips as $ip) {
                if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) throw new RuntimeException('That link points inside a private network.');
            }
            $body = ''; $location = null; $tooBig = false;
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 12, CURLOPT_CONNECTTIMEOUT => 6,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_RESOLVE => [$host . ':' . (($p['scheme'] ?? '') === 'http' ? 80 : 443) . ':' . $ips[0]],
                CURLOPT_USERAGENT => $page ? 'facebookexternalhit/1.1 (+http://www.facebook.com/externalhit_uatext.php)' : 'Mozilla/5.0 (compatible; A1MarketingBot/1.0)',
                CURLOPT_HTTPHEADER => ['Accept-Language: en-US,en;q=0.8'],
                CURLOPT_ENCODING => '',
                CURLOPT_HEADERFUNCTION => static function ($c, $line) use (&$location) {
                    if (stripos($line, 'Location:') === 0) $location = trim(substr($line, 9));
                    return strlen($line);
                },
                CURLOPT_WRITEFUNCTION => static function ($c, $chunk) use (&$body, $max, &$tooBig) {
                    $body .= $chunk;
                    if (strlen($body) > $max) { $tooBig = true; return 0; }
                    return strlen($chunk);
                },
            ]);
            curl_exec($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $err = curl_error($ch);
            curl_close($ch);
            if ($tooBig) throw new RuntimeException($page ? 'The page is too large to read.' : 'The picture is larger than 12 MB.');
            if ($status >= 300 && $status < 400 && $location) {
                $url = str_starts_with($location, 'http') ? $location
                    : (str_starts_with($location, '/') ? ($p['scheme'] . '://' . $host . $location) : dirname($url) . '/' . $location);
                continue;
            }
            if ($status === 0) throw new RuntimeException('The link could not be reached' . ($err ? ' (' . $err . ')' : '') . '.');
            return [$status, $body];
        }
        throw new RuntimeException('The link redirects too many times.');
    }

    /** Links that gave no picture recently, so they are not tried on every page load. */
    private static function memo(?array $set = null): array
    {
        $file = self::root() . '/.link-pictures.json';
        if ($set !== null) { @file_put_contents($file, json_encode($set)); return $set; }
        $d = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
        return is_array($d) ? $d : [];
    }

    /** A digital post of this unit, or an error. */
    private static function activity(int $id, int $sbu): int
    {
        $st = Database::pdo()->prepare("SELECT a.id FROM activities a JOIN activity_types t ON t.id = a.activity_type_id
                                         WHERE a.id = ? AND a.sbu_id = ? AND a.deleted_at IS NULL AND t.category = 'DIGITAL'");
        $st->execute([$id, $sbu]);
        if (!$st->fetchColumn()) throw new InvalidArgumentException('That post was not found.');
        return $id;
    }

    /* ============================================================
       LIBRARY
    ============================================================ */

    public static function item(int $id): array
    {
        $m = self::fetchRow($id);
        if (!$m || (!Sbu::isGroup() && (int)$m['sbu_id'] !== Sbu::id())) throw new RuntimeException('That file was not found.');
        return self::shape($m);
    }

    /** The same, without a session's unit -- for the automation and the AI, which name the unit themselves. */
    public static function itemFor(int $id): array
    {
        $m = self::fetchRow($id);
        if (!$m) throw new RuntimeException('That file was not found.');
        return self::shape($m);
    }

    private static function fetchRow(int $id): ?array
    {
        $st = Database::pdo()->prepare(
            'SELECT m.*, a.title AS post_title, COALESCE(a.legacy_id, a.activity_code) AS post_code, a.planned_date AS post_date
               FROM dm_media m LEFT JOIN activities a ON a.id = m.activity_id AND a.deleted_at IS NULL WHERE m.id = ?');
        $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    private static function shape(array $m): array
    {
        return [
            'id' => (int)$m['id'], 'kind' => $m['kind'], 'name' => $m['file_name'], 'title' => $m['title'],
            'mime' => $m['mime_type'], 'size' => (int)$m['size_bytes'],
            'width' => $m['width'] ? (int)$m['width'] : null, 'height' => $m['height'] ? (int)$m['height'] : null,
            'duration' => $m['duration_s'] !== null ? (float)$m['duration_s'] : null,
            'url' => 'media-file.php?id=' . (int)$m['id'],
            'thumb' => $m['thumb_key'] ? 'media-file.php?id=' . (int)$m['id'] . '&thumb=1' : null,
            'activity_id' => $m['activity_id'] ? (int)$m['activity_id'] : null,
            'post' => $m['activity_id'] && $m['post_title'] !== null ? ['title' => $m['post_title'], 'code' => $m['post_code'], 'date' => $m['post_date']] : null,
            'created_at' => $m['created_at'], 'sort' => (int)$m['sort_order'],
            'source' => $m['source'] ?? 'UPLOAD', 'prompt' => $m['ai_prompt'] ?? null, 'sbu_id' => (int)$m['sbu_id'],
        ];
    }

    /** @return array{items:list<array>, total:int, bytes:int} */
    public static function library(int $sbu, array $f): array
    {
        $where = ['m.sbu_id = ?', 'm.deleted_at IS NULL'];
        $p = [$sbu];
        if (in_array($f['kind'] ?? '', ['IMAGE', 'VIDEO'], true)) { $where[] = 'm.kind = ?'; $p[] = $f['kind']; }
        if (($f['linked'] ?? '') === 'no') $where[] = 'm.activity_id IS NULL';
        if (($f['linked'] ?? '') === 'yes') $where[] = 'm.activity_id IS NOT NULL';
        if (!empty($f['activity_id'])) { $where[] = 'm.activity_id = ?'; $p[] = (int)$f['activity_id']; }
        if (in_array($f['source'] ?? '', ['UPLOAD', 'LINK', 'FACEBOOK', 'AI', 'DESIGN'], true) && self::hasSource()) { $where[] = 'm.source = ?'; $p[] = $f['source']; }
        if (trim((string)($f['q'] ?? '')) !== '') {
            $where[] = '(m.file_name LIKE ? OR m.title LIKE ? OR a.title LIKE ?)';
            $q = '%' . trim((string)$f['q']) . '%'; array_push($p, $q, $q, $q);
        }
        $w = implode(' AND ', $where);
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT COUNT(*), COALESCE(SUM(m.size_bytes), 0) FROM dm_media m LEFT JOIN activities a ON a.id = m.activity_id WHERE $w");
        $st->execute($p);
        [$total, $bytes] = $st->fetch(PDO::FETCH_NUM);
        $limit = max(12, min(120, (int)($f['limit'] ?? 60)));
        $offset = max(0, (int)($f['offset'] ?? 0));
        $st = $pdo->prepare("SELECT m.*, a.title AS post_title, COALESCE(a.legacy_id, a.activity_code) AS post_code, a.planned_date AS post_date
                               FROM dm_media m LEFT JOIN activities a ON a.id = m.activity_id AND a.deleted_at IS NULL
                              WHERE $w ORDER BY " . (!empty($f['activity_id']) ? 'm.sort_order, m.id' : 'm.created_at DESC, m.id DESC') . " LIMIT $limit OFFSET $offset");
        $st->execute($p);
        $used = $pdo->prepare('SELECT COALESCE(SUM(size_bytes), 0) FROM dm_media WHERE sbu_id = ? AND deleted_at IS NULL');
        $used->execute([$sbu]);
        return ['items' => array_map([self::class, 'shape'], $st->fetchAll()), 'total' => (int)$total,
                'bytes' => (int)$bytes, 'used' => (int)$used->fetchColumn(), 'disk_free' => function_exists('disk_free_space') ? (@disk_free_space(self::root()) ?: null) : null];
    }

    /** Attach a file to a post, or take it off (activity_id null). */
    public static function link(int $id, ?int $activityId): array
    {
        $sbu = self::sbuForWrite();
        $m = self::item($id);
        $act = $activityId ? self::activity($activityId, $sbu) : null;
        $sort = 0;
        if ($act) {
            $st = Database::pdo()->prepare('SELECT COALESCE(MAX(sort_order), -1) + 1 FROM dm_media WHERE activity_id = ? AND deleted_at IS NULL');
            $st->execute([$act]);
            $sort = (int)$st->fetchColumn();
        }
        Database::pdo()->prepare('UPDATE dm_media SET activity_id = ?, sort_order = ? WHERE id = ? AND sbu_id = ?')->execute([$act, $sort, $m['id'], $sbu]);
        return self::item($id);
    }

    /** Remove a file: the row stays as a record, the file and its thumbnail go. */
    public static function delete(int $id): void
    {
        $sbu = self::sbuForWrite();
        $st = Database::pdo()->prepare('SELECT * FROM dm_media WHERE id = ? AND sbu_id = ? AND deleted_at IS NULL');
        $st->execute([$id, $sbu]);
        $m = $st->fetch();
        if (!$m) throw new RuntimeException('That file was not found.');
        Database::pdo()->prepare('UPDATE dm_media SET deleted_at = NOW(), activity_id = NULL WHERE id = ?')->execute([$id]);
        foreach ([$m['file_key'], $m['thumb_key']] as $k) if ($k) @unlink(self::root() . '/' . $k);
    }

    /* ============================================================
       SERVING
    ============================================================ */

    private static function key(): string
    {
        $k = (string)Env::get('MEDIA_SIGNING_KEY', '');
        if (strlen($k) >= 32) return $k;
        $file = self::root() . '/.signing-key';
        if (!is_file($file)) @file_put_contents($file, bin2hex(random_bytes(32)));
        $k = trim((string)@file_get_contents($file));
        if (strlen($k) < 32) throw new RuntimeException('No key to sign media links with. Set MEDIA_SIGNING_KEY in .env.');
        return $k;
    }

    /** A link that works without a login until it expires -- for Facebook to fetch, or to share. */
    public static function signedUrl(int $id, int $ttl = 3600): array
    {
        self::item($id);
        $exp = time() + max(60, min($ttl, 7 * 86400));
        $sig = hash_hmac('sha256', $id . '|' . $exp, self::key());
        $https = Env::bool('APP_HTTPS', false) || (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
        $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
        return ['url' => ($https ? 'https://' : 'http://') . $host . '/media-file.php?id=' . $id . '&exp=' . $exp . '&sig=' . $sig,
                'expires' => date('Y-m-d H:i', $exp)];
    }

    /** A signed link from a known base address, with no session -- for n8n to hand to Facebook. */
    public static function signFor(int $id, string $base, int $ttl = 21600): string
    {
        $exp = time() + max(60, min($ttl, 7 * 86400));
        $sig = hash_hmac('sha256', $id . '|' . $exp, self::key());
        return rtrim($base, '/') . '/media-file.php?id=' . $id . '&exp=' . $exp . '&sig=' . $sig;
    }

    public static function verify(int $id, int $exp, string $sig): bool
    {
        return $exp >= time() && hash_equals(hash_hmac('sha256', $id . '|' . $exp, self::key()), $sig);
    }

    /** The row behind a file, unscoped: callers have already checked the session or the signature. */
    public static function row(int $id): ?array
    {
        $st = Database::pdo()->prepare('SELECT * FROM dm_media WHERE id = ? AND deleted_at IS NULL');
        $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    /** Send a file, honouring Range so videos can be scrubbed. */
    public static function stream(array $m, bool $thumb, bool $public): never
    {
        $key = $thumb ? $m['thumb_key'] : $m['file_key'];
        $path = $key ? self::root() . '/' . $key : '';
        if (!$path || !is_file($path)) { http_response_code(404); exit('Not found'); }
        $size = filesize($path);
        $mime = $thumb ? 'image/jpeg' : (string)$m['mime_type'];
        $start = 0; $end = $size - 1;
        header('Content-Type: ' . $mime);
        header('Accept-Ranges: bytes');
        header('Cache-Control: ' . ($public ? 'public, max-age=3600' : 'private, max-age=86400'));
        header('Content-Disposition: inline; filename="' . str_replace(['"', "\r", "\n"], '', (string)$m['file_name']) . '"');
        if (!$thumb && preg_match('/^bytes=(\d*)-(\d*)$/', (string)($_SERVER['HTTP_RANGE'] ?? ''), $r)) {
            if ($r[1] === '' && $r[2] !== '') { $start = max(0, $size - (int)$r[2]); }
            else { $start = (int)$r[1]; if ($r[2] !== '') $end = min($end, (int)$r[2]); }
            if ($start > $end || $start >= $size) { header('Content-Range: bytes */' . $size); http_response_code(416); exit; }
            http_response_code(206);
            header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
        }
        header('Content-Length: ' . ($end - $start + 1));
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') exit;
        if (function_exists('set_time_limit')) @set_time_limit(0);
        while (ob_get_level()) ob_end_clean();
        $fh = fopen($path, 'rb');
        fseek($fh, $start);
        $left = $end - $start + 1;
        while ($left > 0 && !feof($fh)) {
            $buf = fread($fh, (int)min(1024 * 1024, $left));
            echo $buf; flush();
            $left -= strlen($buf);
            if (connection_aborted()) break;
        }
        fclose($fh);
        exit;
    }
}