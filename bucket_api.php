<?php
/**
 * bucket_api.php — NServer / StudyVault Shared Media Bucket & MCP-Style Tool API.
 *
 * Uses a dedicated SQLite metadata index (`/home/mphatic/StudyVault/.metadata/media_bucket.db`)
 * alongside `/home/mphatic/StudyVault/mread_media/Images/` so legacy read-only consumers
 * of `library.db` (iLearn Bridge, gateway dashboard) remain 100% untouched.
 *
 * Drop-in friendly: any image uploaded via NServer UI or copied straight into
 * `StudyVault/mread_media/Images/` (including subfolders like `SCS 2210/`) is auto-indexed
 * live with zero manual DB edits.
 *
 * Supported actions (`?action=...`):
 *   - list_buckets   : List logical buckets / course subfolders with counts
 *   - sync           : Rescan `StudyVault/mread_media/Images/` and register new/removed files
 *   - search_assets  : Ranked keyword/tag/course search (`q`, `course`, `bucket`, `limit`)
 *   - put_asset      : Upload an image (multipart `file` or JSON `local_path`) with sha256 dedupe
 *   - vote_asset     : Update quality score (`id`, `vote`: up|down|block|unblock)
 *   - get_asset      : Stream image bytes cleanly by `id`
 *   - delete_asset   : Soft-delete an asset entry (`id`)
 */

require_once __DIR__ . '/bucket_lib.php';
require_once '/var/www/html/mobile_cloud_guard.php';

if (!isStrictLocalLanClient()) {
    require_once '/var/www/html/ci_guard.php';
}

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
header('X-Content-Type-Options: nosniff');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

function nserverBucketJson(array $payload, int $status = 200): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function nserverBucketReadBody(): array {
    $raw = (string)file_get_contents('php://input');
    if ($raw !== '') {
        $parsed = @json_decode($raw, true);
        if (is_array($parsed)) return $parsed;
    }
    return $_POST ?: [];
}

$action = strtolower(trim((string)($_GET['action'] ?? 'list_buckets')));

try {
    if ($action === 'sync') {
        $stats = nserverBucketSync();
        nserverBucketJson(['ok' => true, 'sync' => $stats]);
    }

    if ($action === 'list_buckets') {
        nserverBucketSync();
        $pdo = nserverBucketDb();
        $rows = $pdo->query("
            SELECT bucket, course_code, COUNT(*) AS asset_count, SUM(CASE WHEN is_blocked = 1 THEN 1 ELSE 0 END) AS blocked_count
            FROM bucket_assets
            WHERE deleted_at IS NULL
            GROUP BY bucket, course_code
            ORDER BY bucket ASC, course_code ASC
        ")->fetchAll();
        $total = (int)$pdo->query("SELECT COUNT(*) FROM bucket_assets WHERE deleted_at IS NULL AND is_blocked = 0")->fetchColumn();
        nserverBucketJson([
            'ok'          => true,
            'root_dir'    => NSERVER_BUCKET_IMAGES_DIR,
            'total_live'  => $total,
            'buckets'     => $rows,
        ]);
    }

    if ($action === 'search_assets') {
        $body = (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') ? nserverBucketReadBody() : $_GET;
        $q = trim((string)($body['q'] ?? $body['query'] ?? ''));
        $course = trim((string)($body['course'] ?? ''));
        $bucket = trim((string)($body['bucket'] ?? ''));
        $limit = max(1, min(20, (int)($body['limit'] ?? 6)));

        $tokens = nserverBucketTokenize($q);
        $hits = nserverBucketSearch($tokens, $course, $limit, $bucket);
        nserverBucketJson([
            'ok'      => true,
            'query'   => $q,
            'tokens'  => $tokens,
            'count'   => count($hits),
            'assets'  => array_map(function ($a) {
                $a['url'] = '/nserver/bucket_api.php?action=get_asset&id=' . rawurlencode((string)$a['id']);
                unset($a['abs_path']);
                return $a;
            }, $hits),
        ]);
    }

    if ($action === 'get_asset') {
        $id = trim((string)($_GET['id'] ?? ''));
        if ($id === '' || !preg_match('/^[a-zA-Z0-9_-]{6,64}$/', $id)) {
            http_response_code(400);
            exit('Invalid asset id');
        }
        $pdo = nserverBucketDb();
        $stmt = $pdo->prepare("SELECT rel_path, mime FROM bucket_assets WHERE id = ? AND deleted_at IS NULL LIMIT 1");
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) {
            http_response_code(404);
            exit('Asset not found');
        }
        $abs = NSERVER_BUCKET_IMAGES_DIR . '/' . ltrim((string)$row['rel_path'], '/');
        $realBase = realpath(NSERVER_BUCKET_IMAGES_DIR);
        $realFile = realpath($abs);
        if (!$realBase || !$realFile || strpos($realFile, $realBase . '/') !== 0 || !is_readable($realFile)) {
            http_response_code(404);
            exit('Asset file missing');
        }
        header('Content-Type: ' . ((string)$row['mime'] ?: 'application/octet-stream'));
        header('Content-Length: ' . (string)filesize($realFile));
        header('Cache-Control: public, max-age=86400');
        readfile($realFile);
        exit;
    }

    if ($action === 'put_asset' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        $bucket = preg_replace('/[^a-zA-Z0-9_\-]/', '_', trim((string)($_POST['bucket'] ?? 'mread_diagrams'))) ?: 'mread_diagrams';
        $course = trim((string)($_POST['course'] ?? $_POST['course_code'] ?? ''));
        $title  = trim((string)($_POST['title'] ?? ''));
        $tags   = trim((string)($_POST['tags'] ?? ''));
        $source = trim((string)($_POST['source'] ?? 'upload'));
        $srcUrl = trim((string)($_POST['source_url'] ?? ''));

        $allowedExts = ['png', 'jpg', 'jpeg', 'webp', 'gif'];
        $subDir = $course !== '' ? preg_replace('/[^a-zA-Z0-9_\- ]/', '_', $course) : '';
        $destDir = NSERVER_BUCKET_IMAGES_DIR . ($subDir !== '' ? '/' . $subDir : '');
        if (!is_dir($destDir)) {
            @mkdir($destDir, 0777, true);
            @chmod($destDir, 0777);
        }

        if (!empty($_FILES['file']) && ($_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
            $origName = basename((string)$_FILES['file']['name']);
            $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
            if (!in_array($ext, $allowedExts, true)) {
                nserverBucketJson(['ok' => false, 'error' => 'Only png, jpg, jpeg, webp, gif images allowed'], 400);
            }
            $tmp = (string)$_FILES['file']['tmp_name'];
            $hash = hash_file('sha256', $tmp);

            $pdo = nserverBucketDb();
            $dup = $pdo->prepare("SELECT id, rel_path, title FROM bucket_assets WHERE sha256 = ? AND deleted_at IS NULL LIMIT 1");
            $dup->execute([$hash]);
            if ($existing = $dup->fetch()) {
                nserverBucketJson(['ok' => true, 'deduped' => true, 'asset' => $existing]);
            }

            $base = preg_replace('/[^a-zA-Z0-9.\-_ ]/', '_', pathinfo($origName, PATHINFO_FILENAME));
            $safeName = $base . '.' . ($ext === 'jpeg' ? 'jpg' : $ext);
            $destPath = $destDir . '/' . $safeName;
            if (file_exists($destPath)) {
                $safeName = $base . '_' . substr($hash, 0, 6) . '.' . ($ext === 'jpeg' ? 'jpg' : $ext);
                $destPath = $destDir . '/' . $safeName;
            }
            if (!move_uploaded_file($tmp, $destPath)) {
                nserverBucketJson(['ok' => false, 'error' => 'Failed to save uploaded image'], 500);
            }
            @chmod($destPath, 0666);

            $asset = nserverBucketRegisterFile($destPath, [
                'bucket'      => $bucket,
                'course_code' => $course,
                'title'       => $title,
                'tags'        => $tags,
                'source'      => $source,
                'source_url'  => $srcUrl,
            ]);
            nserverBucketJson(['ok' => true, 'deduped' => false, 'asset' => $asset]);
        }

        nserverBucketJson(['ok' => false, 'error' => 'No image file provided (multipart field: file)'], 400);
    }

    if ($action === 'vote_asset' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        $body = nserverBucketReadBody();
        $id = trim((string)($body['id'] ?? ''));
        $vote = strtolower(trim((string)($body['vote'] ?? 'up')));
        if ($id === '') {
            nserverBucketJson(['ok' => false, 'error' => 'Missing asset id'], 400);
        }
        $pdo = nserverBucketDb();
        if ($vote === 'up') {
            $pdo->prepare("UPDATE bucket_assets SET quality_score = quality_score + 1, updated_at = ? WHERE id = ?")->execute([time(), $id]);
        } elseif ($vote === 'down') {
            $pdo->prepare("UPDATE bucket_assets SET quality_score = quality_score - 1, updated_at = ? WHERE id = ?")->execute([time(), $id]);
        } elseif ($vote === 'block') {
            $pdo->prepare("UPDATE bucket_assets SET is_blocked = 1, updated_at = ? WHERE id = ?")->execute([time(), $id]);
        } elseif ($vote === 'unblock') {
            $pdo->prepare("UPDATE bucket_assets SET is_blocked = 0, updated_at = ? WHERE id = ?")->execute([time(), $id]);
        } else {
            nserverBucketJson(['ok' => false, 'error' => 'vote must be up|down|block|unblock'], 400);
        }
        nserverBucketJson(['ok' => true, 'id' => $id, 'vote' => $vote]);
    }

    if ($action === 'delete_asset' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        $body = nserverBucketReadBody();
        $id = trim((string)($body['id'] ?? ''));
        if ($id === '') {
            nserverBucketJson(['ok' => false, 'error' => 'Missing asset id'], 400);
        }
        $pdo = nserverBucketDb();
        $pdo->prepare("UPDATE bucket_assets SET deleted_at = ?, updated_at = ? WHERE id = ?")->execute([time(), time(), $id]);
        nserverBucketJson(['ok' => true, 'deleted' => $id]);
    }

    nserverBucketJson(['ok' => false, 'error' => 'Unknown action: ' . $action], 400);
} catch (Throwable $e) {
    nserverBucketJson(['ok' => false, 'error' => $e->getMessage()], 500);
}
