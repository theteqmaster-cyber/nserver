<?php
/**
 * bucket_lib.php — Shared NServer / StudyVault Media Bucket storage engine.
 *
 * Strictly additive: stores metadata in `/home/mphatic/StudyVault/.metadata/media_bucket.db`
 * and files inside `/home/mphatic/StudyVault/mread_media/Images/`.
 * Never writes to `library.db` so Zwanane / iLearn Bridge stay 100% safe and read-only.
 */

if (!defined('NSERVER_VAULT_DIR'))         define('NSERVER_VAULT_DIR', '/home/mphatic/StudyVault');
if (!defined('NSERVER_BUCKET_DIR'))        define('NSERVER_BUCKET_DIR', NSERVER_VAULT_DIR . '/mread_media');
if (!defined('NSERVER_BUCKET_IMAGES_DIR')) define('NSERVER_BUCKET_IMAGES_DIR', NSERVER_BUCKET_DIR . '/Images');
if (!defined('NSERVER_BUCKET_DB'))         define('NSERVER_BUCKET_DB', NSERVER_VAULT_DIR . '/.metadata/media_bucket.db');

function nserverBucketEnsureDirs(): void {
    foreach ([NSERVER_BUCKET_DIR, NSERVER_BUCKET_IMAGES_DIR, dirname(NSERVER_BUCKET_DB)] as $dir) {
        if (!is_dir($dir)) {
            @mkdir($dir, 0777, true);
            @chmod($dir, 0777);
        }
    }
}

function nserverBucketDb(): PDO {
    static $pdo = null;
    if ($pdo !== null) return $pdo;

    nserverBucketEnsureDirs();
    $pdo = new PDO('sqlite:' . NSERVER_BUCKET_DB);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec('PRAGMA busy_timeout = 5000');

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS bucket_assets (
            id TEXT PRIMARY KEY,
            bucket TEXT NOT NULL DEFAULT 'mread_diagrams',
            course_code TEXT NOT NULL DEFAULT '',
            title TEXT NOT NULL DEFAULT '',
            tags TEXT NOT NULL DEFAULT '',
            rel_path TEXT NOT NULL UNIQUE,
            sha256 TEXT NOT NULL DEFAULT '',
            mime TEXT NOT NULL DEFAULT '',
            width INTEGER NOT NULL DEFAULT 0,
            height INTEGER NOT NULL DEFAULT 0,
            quality_score INTEGER NOT NULL DEFAULT 0,
            is_blocked INTEGER NOT NULL DEFAULT 0,
            source TEXT NOT NULL DEFAULT 'drop_in',
            source_url TEXT NOT NULL DEFAULT '',
            created_at INTEGER NOT NULL DEFAULT 0,
            updated_at INTEGER NOT NULL DEFAULT 0,
            deleted_at INTEGER DEFAULT NULL
        );
        CREATE INDEX IF NOT EXISTS idx_bucket_sha ON bucket_assets(sha256);
        CREATE INDEX IF NOT EXISTS idx_bucket_course ON bucket_assets(course_code);
    ");
    @chmod(NSERVER_BUCKET_DB, 0666);
    return $pdo;
}

function nserverBucketTokenize(string $text): array {
    static $stops = [
        'the' => 1, 'and' => 1, 'for' => 1, 'with' => 1, 'from' => 1, 'that' => 1, 'this' => 1,
        'what' => 1, 'how' => 1, 'why' => 1, 'are' => 1, 'was' => 1, 'were' => 1, 'have' => 1,
        'has' => 1, 'had' => 1, 'can' => 1, 'could' => 1, 'should' => 1, 'would' => 1, 'does' => 1,
        'did' => 1, 'about' => 1, 'into' => 1, 'over' => 1, 'under' => 1, 'between' => 1,
        'explain' => 1, 'show' => 1, 'give' => 1, 'tell' => 1, 'notes' => 1, 'please' => 1,
        'png' => 1, 'jpg' => 1, 'jpeg' => 1, 'webp' => 1, 'gif' => 1, 'img' => 1, 'image' => 1,
        'pic' => 1, 'picture' => 1, 'diagram' => 1, 'screenshot' => 1,
    ];
    $clean = strtolower((string)preg_replace('/[^a-z0-9]+/i', ' ', $text));
    $parts = preg_split('/\s+/', trim($clean)) ?: [];
    $out = [];
    foreach ($parts as $p) {
        if (strlen($p) < 2 || isset($stops[$p])) continue;
        $out[$p] = true;
    }
    return array_keys($out);
}

function nserverBucketHumanTitle(string $fileName): string {
    $base = pathinfo($fileName, PATHINFO_FILENAME);
    $base = (string)preg_replace('/[_\-]+/', ' ', $base);
    $base = trim((string)preg_replace('/\s+/', ' ', $base));
    return $base !== '' ? ucwords($base) : 'Study Visual';
}

function nserverBucketRegisterFile(string $absPath, array $meta = []): ?array {
    if (!is_file($absPath) || !is_readable($absPath)) return null;
    nserverBucketEnsureDirs();

    $realBase = realpath(NSERVER_BUCKET_IMAGES_DIR);
    $realFile = realpath($absPath);
    if (!$realBase || !$realFile || strpos($realFile, $realBase . '/') !== 0) return null;

    $ext = strtolower(pathinfo($realFile, PATHINFO_EXTENSION));
    $mimes = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp', 'gif' => 'image/gif'];
    if (!isset($mimes[$ext])) return null;

    $relPath = substr($realFile, strlen($realBase) + 1);
    $subDir = dirname($relPath);
    $autoCourse = ($subDir !== '.' && $subDir !== '') ? str_replace(['_', '/'], ' ', $subDir) : '';

    $course = trim((string)($meta['course_code'] ?? '')) ?: $autoCourse;
    $title  = trim((string)($meta['title'] ?? '')) ?: nserverBucketHumanTitle(basename($realFile));
    $bucket = trim((string)($meta['bucket'] ?? '')) ?: 'mread_diagrams';
    $tags   = trim((string)($meta['tags'] ?? ''));
    $source = trim((string)($meta['source'] ?? 'drop_in'));
    $srcUrl = trim((string)($meta['source_url'] ?? ''));

    $sha = (string)@hash_file('sha256', $realFile);
    $w = 0; $h = 0;
    if (function_exists('getimagesize')) {
        $info = @getimagesize($realFile);
        if (is_array($info)) {
            $w = (int)($info[0] ?? 0);
            $h = (int)($info[1] ?? 0);
        }
    }

    $id = 'ast_' . substr(sha1($relPath), 0, 16);
    $now = time();
    $pdo = nserverBucketDb();

    $stmt = $pdo->prepare("
        INSERT INTO bucket_assets (id, bucket, course_code, title, tags, rel_path, sha256, mime, width, height, source, source_url, created_at, updated_at, deleted_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL)
        ON CONFLICT(rel_path) DO UPDATE SET
            sha256 = excluded.sha256,
            mime = excluded.mime,
            width = excluded.width,
            height = excluded.height,
            updated_at = excluded.updated_at,
            deleted_at = NULL
    ");
    $stmt->execute([$id, $bucket, $course, $title, $tags, $relPath, $sha, $mimes[$ext], $w, $h, $source, $srcUrl, $now, $now]);

    return [
        'id'          => $id,
        'bucket'      => $bucket,
        'course_code' => $course,
        'title'       => $title,
        'tags'        => $tags,
        'rel_path'    => $relPath,
        'mime'        => $mimes[$ext],
        'width'       => $w,
        'height'      => $h,
        'source'      => $source,
    ];
}

function nserverBucketSync(): array {
    nserverBucketEnsureDirs();
    $pdo = nserverBucketDb();
    $allowed = ['png', 'jpg', 'jpeg', 'webp', 'gif'];

    $foundRel = [];
    $added = 0;
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator(NSERVER_BUCKET_IMAGES_DIR, FilesystemIterator::SKIP_DOTS)
    );
    $realBase = realpath(NSERVER_BUCKET_IMAGES_DIR);

    $existing = [];
    foreach ($pdo->query("SELECT rel_path, sha256, deleted_at FROM bucket_assets")->fetchAll() as $r) {
        $existing[(string)$r['rel_path']] = $r;
    }

    foreach ($it as $fileInfo) {
        if (!$fileInfo->isFile()) continue;
        $name = $fileInfo->getFilename();
        if ($name === '' || $name[0] === '.') continue;
        $ext = strtolower($fileInfo->getExtension());
        if (!in_array($ext, $allowed, true)) continue;
        $realFile = $fileInfo->getRealPath();
        if (!$realBase || !$realFile || strpos($realFile, $realBase . '/') !== 0) continue;
        $rel = substr($realFile, strlen($realBase) + 1);
        $foundRel[$rel] = true;

        if (!isset($existing[$rel]) || $existing[$rel]['deleted_at'] !== null) {
            if (nserverBucketRegisterFile($realFile, ['source' => 'drop_in']) !== null) {
                $added++;
            }
        }
    }

    // Soft-delete entries whose physical file was removed from disk
    $removed = 0;
    $now = time();
    $delStmt = $pdo->prepare("UPDATE bucket_assets SET deleted_at = ?, updated_at = ? WHERE rel_path = ? AND deleted_at IS NULL");
    foreach ($existing as $rel => $row) {
        if (!isset($foundRel[$rel]) && $row['deleted_at'] === null) {
            $delStmt->execute([$now, $now, $rel]);
            $removed++;
        }
    }

    return ['scanned' => count($foundRel), 'added' => $added, 'removed' => $removed];
}

function nserverBucketNormalizeCourse(string $course): string {
    return trim((string)preg_replace('/[^a-z0-9]+/', '', strtolower($course)));
}

function nserverBucketSearch(array $queryTerms, string $courseHint = '', int $limit = 2, string $bucketFilter = ''): array {
    nserverBucketSync();
    if (empty($queryTerms)) return [];

    $pdo = nserverBucketDb();
    $sql = "SELECT * FROM bucket_assets WHERE deleted_at IS NULL AND is_blocked = 0";
    $params = [];
    if ($bucketFilter !== '') {
        $sql .= " AND bucket = ?";
        $params[] = $bucketFilter;
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();
    if (empty($rows)) return [];

    $normHint = nserverBucketNormalizeCourse($courseHint);
    $scored = [];

    foreach ($rows as $row) {
        $hay = strtolower(
            ($row['title'] ?? '') . ' ' .
            ($row['tags'] ?? '') . ' ' .
            ($row['rel_path'] ?? '') . ' ' .
            ($row['course_code'] ?? '')
        );
        $hits = 0;
        $score = 0;
        foreach ($queryTerms as $t) {
            if (strpos($hay, $t) !== false) {
                $hits++;
                $score += 18;
            }
        }
        if ($hits === 0) continue;
        if ($hits > 1) $score += $hits * 8;

        $normRowCourse = nserverBucketNormalizeCourse((string)($row['course_code'] ?? ''));
        if ($normHint !== '' && $normRowCourse !== '' && (strpos($normHint, $normRowCourse) !== false || strpos($normRowCourse, $normHint) !== false)) {
            $score += 14;
        }
        $score += max(-10, min(15, (int)($row['quality_score'] ?? 0) * 3));

        $abs = NSERVER_BUCKET_IMAGES_DIR . '/' . ltrim((string)$row['rel_path'], '/');
        if (!is_file($abs) || !is_readable($abs)) continue;

        $row['abs_path'] = $abs;
        $row['match_score'] = $score;
        $scored[] = $row;
    }

    usort($scored, fn($a, $b) => $b['match_score'] <=> $a['match_score']);
    return array_slice($scored, 0, max(1, $limit));
}
