<?php
// api.php — NServer REST API
// Mirrors core/database.py from Notak exactly.
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, DELETE");
header("Access-Control-Allow-Headers: Content-Type");

$vaultDir = getenv('HOME') . "/StudyVault";
$dbPath   = $vaultDir . "/.metadata/library.db";

if (!file_exists($dbPath)) {
    json_out(["error" => "Database not found at $dbPath"]);
}

try {
    $db = new PDO("sqlite:" . $dbPath);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    json_out(["error" => "DB connection failed: " . $e->getMessage()]);
}

$action = $_GET['action'] ?? '';
$method = $_SERVER['REQUEST_METHOD'];

// ── STATS ──────────────────────────────────────────────────────────────────
if ($action === 'stats') {
    $total   = $db->query("SELECT count(*) FROM files WHERE deleted_at IS NULL")->fetchColumn();
    $courses = $db->query("SELECT count(DISTINCT course) FROM files WHERE deleted_at IS NULL AND course != 'Notei'")->fetchColumn();
    $notes   = $db->query("SELECT count(*) FROM files WHERE category='Notes' AND deleted_at IS NULL")->fetchColumn();
    json_out(["total_files" => (int)$total, "course_count" => (int)$courses, "notei_count" => (int)$notes]);
}

// ── COURSES ────────────────────────────────────────────────────────────────
if ($action === 'courses') {
    $rows = $db->query("SELECT DISTINCT course FROM files WHERE deleted_at IS NULL ORDER BY course")->fetchAll(PDO::FETCH_COLUMN);
    json_out($rows);
}

// ── FILES FOR COURSE ──────────────────────────────────────────────────────
if ($action === 'course_files') {
    $course = $_GET['course'] ?? 'all';
    if ($course === 'all') {
        $stmt = $db->query("SELECT id, path, course, category, created_at FROM files WHERE deleted_at IS NULL ORDER BY created_at DESC");
    } else {
        $stmt = $db->prepare("SELECT id, path, course, category, created_at FROM files WHERE course=? AND deleted_at IS NULL ORDER BY created_at DESC");
        $stmt->execute([$course]);
    }
    $files = $stmt->fetchAll();
    foreach ($files as &$f) $f['name'] = basename($f['path']);
    json_out($files);
}

// ── RECENT FILES ──────────────────────────────────────────────────────────
if ($action === 'recent') {
    $limit = (int)($_GET['limit'] ?? 10);
    $stmt  = $db->prepare("SELECT id, path, course, category, created_at FROM files WHERE deleted_at IS NULL ORDER BY created_at DESC LIMIT ?");
    $stmt->execute([$limit]);
    $files = $stmt->fetchAll();
    foreach ($files as &$f) $f['name'] = basename($f['path']);
    json_out($files);
}

// ── SEARCH (FTS5) ─────────────────────────────────────────────────────────
if ($action === 'search') {
    $q = trim($_GET['q'] ?? '');
    if (empty($q)) json_out([]);
    try {
        $stmt = $db->prepare("
            SELECT f.id, f.path, f.course, f.category,
                   snippet(search_index, 1, '<mark>', '</mark>', '…', 20) as snippet
            FROM search_index
            JOIN files f ON search_index.file_id = f.id
            WHERE search_index MATCH ? AND f.deleted_at IS NULL
            ORDER BY rank LIMIT 50
        ");
        $stmt->execute([$q]);
        $results = $stmt->fetchAll();
        foreach ($results as &$r) $r['name'] = basename($r['path']);
        json_out($results);
    } catch (Exception $e) {
        json_out(["error" => $e->getMessage()]);
    }
}

// ── CALENDAR: get events for date ─────────────────────────────────────────
if ($action === 'events') {
    $date = $_GET['date'] ?? date('Y-m-d');
    $stmt = $db->prepare("SELECT * FROM calendar_events WHERE event_date=? ORDER BY id ASC");
    $stmt->execute([$date]);
    json_out($stmt->fetchAll());
}

// ── CALENDAR: upcoming events ─────────────────────────────────────────────
if ($action === 'upcoming_events') {
    $limit = (int)($_GET['limit'] ?? 10);
    $stmt  = $db->prepare("SELECT * FROM calendar_events WHERE event_date >= date('now') ORDER BY event_date ASC, id ASC LIMIT ?");
    $stmt->execute([$limit]);
    json_out($stmt->fetchAll());
}

// ── CALENDAR: add event ───────────────────────────────────────────────────
if ($action === 'add_event' && $method === 'POST') {
    $data = json_decode(file_get_contents('php://input'), true);
    $date  = $data['date']  ?? date('Y-m-d');
    $title = $data['title'] ?? '';
    $desc  = $data['description'] ?? '';
    if (empty($title)) json_out(["error" => "Title required"]);
    $stmt = $db->prepare("INSERT INTO calendar_events (event_date, title, description) VALUES (?,?,?)");
    $stmt->execute([$date, $title, $desc]);
    json_out(["success" => true, "id" => $db->lastInsertId()]);
}

// ── CALENDAR: delete event ────────────────────────────────────────────────
if ($action === 'delete_event' && $method === 'DELETE') {
    $id = (int)($_GET['id'] ?? 0);
    $stmt = $db->prepare("DELETE FROM calendar_events WHERE id=?");
    $stmt->execute([$id]);
    json_out(["success" => true]);
}

// ── SESSIONS: history ─────────────────────────────────────────────────────
if ($action === 'sessions') {
    $days = isset($_GET['days']) ? (int)$_GET['days'] : null;
    if ($days) {
        $stmt = $db->prepare("SELECT * FROM sessions WHERE created_at >= datetime('now', ?) ORDER BY created_at DESC");
        $stmt->execute(["-$days days"]);
    } else {
        $stmt = $db->query("SELECT * FROM sessions ORDER BY created_at DESC");
    }
    json_out($stmt->fetchAll());
}

// ── SESSIONS: log new session ─────────────────────────────────────────────
if ($action === 'log_session' && $method === 'POST') {
    $data   = json_decode(file_get_contents('php://input'), true);
    $intent = $data['intent']   ?? '';
    $mins   = (int)($data['duration_minutes'] ?? 0);
    $status = $data['status']   ?? 'finished';
    if (empty($intent)) json_out(["error" => "Intent required"]);
    $stmt = $db->prepare("INSERT INTO sessions (intent, duration_minutes, status) VALUES (?,?,?)");
    $stmt->execute([$intent, $mins, $status]);
    json_out(["success" => true, "id" => $db->lastInsertId()]);
}

// ── RECYCLE BIN: list ─────────────────────────────────────────────────────
if ($action === 'bin') {
    $stmt = $db->query("SELECT * FROM files WHERE deleted_at IS NOT NULL ORDER BY deleted_at DESC");
    $files = $stmt->fetchAll();
    foreach ($files as &$f) $f['name'] = basename($f['path']);
    json_out($files);
}

// ── RECYCLE BIN: restore ──────────────────────────────────────────────────
if ($action === 'restore' && $method === 'POST') {
    $data = json_decode(file_get_contents('php://input'), true);
    $path = $data['path'] ?? '';
    if (!$path) json_out(["error" => "Path required"]);
    $stmt = $db->prepare("UPDATE files SET deleted_at=NULL WHERE path=?");
    $stmt->execute([$path]);
    json_out(["success" => true]);
}

// ── RECYCLE BIN: empty ────────────────────────────────────────────────────
if ($action === 'empty_bin' && $method === 'POST') {
    $stmt = $db->query("SELECT path FROM files WHERE deleted_at IS NOT NULL");
    $paths = $stmt->fetchAll(PDO::FETCH_COLUMN);
    foreach ($paths as $p) {
        if (file_exists($p)) @unlink($p);
    }
    $db->exec("DELETE FROM search_index WHERE file_id IN (SELECT id FROM files WHERE deleted_at IS NOT NULL)");
    $db->exec("DELETE FROM files WHERE deleted_at IS NOT NULL");
    json_out(["success" => true, "deleted" => count($paths)]);
}

// ── NOTES: list ───────────────────────────────────────────────────────────
if ($action === 'notes') {
    $stmt = $db->query("SELECT f.id, f.path, f.course, f.created_at, si.text_content FROM files f LEFT JOIN search_index si ON si.file_id = f.id WHERE f.category='Notes' AND f.deleted_at IS NULL ORDER BY f.id DESC");
    $notes = $stmt->fetchAll();
    foreach ($notes as &$n) $n['name'] = basename($n['path']);
    json_out($notes);
}

// ── NOTES: get content ────────────────────────────────────────────────────
if ($action === 'note_content') {
    $id   = (int)($_GET['id'] ?? 0);
    $stmt = $db->prepare("SELECT f.path FROM files f WHERE f.id=? AND f.deleted_at IS NULL");
    $stmt->execute([$id]);
    $file = $stmt->fetch();
    if (!$file || !file_exists($file['path'])) json_out(["error" => "Note not found"]);
    json_out(["content" => file_get_contents($file['path'])]);
}

// ── NOTES: save ──────────────────────────────────────────────────────────
if ($action === 'save_note' && $method === 'POST') {
    $data    = json_decode(file_get_contents('php://input'), true);
    $id      = (int)($data['id'] ?? 0);
    $content = $data['content'] ?? '';

    $stmt = $db->prepare("SELECT path FROM files WHERE id=? AND deleted_at IS NULL");
    $stmt->execute([$id]);
    $file = $stmt->fetch();
    if (!$file) json_out(["error" => "Note not found"]);

    file_put_contents($file['path'], $content);

    // Update search index
    $stmt = $db->prepare("UPDATE search_index SET text_content=? WHERE file_id=?");
    $stmt->execute([$content, $id]);

    json_out(["success" => true]);
}

// ── NOTES: create new ────────────────────────────────────────────────────
if ($action === 'create_note' && $method === 'POST') {
    $data    = json_decode(file_get_contents('php://input'), true);
    $course  = $data['course']  ?? 'General';
    $content = $data['content'] ?? '';
    $title   = preg_replace('/[^a-zA-Z0-9_\-]/', '_', $data['title'] ?? 'note');

    $date     = date('d_M_y');
    $filename = strtolower("{$title}_{$date}_sf26.md");
    $destDir  = getenv('HOME') . "/StudyVault/{$course}/Notes";
    if (!is_dir($destDir)) mkdir($destDir, 0755, true);
    $path = "$destDir/$filename";

    file_put_contents($path, $content);

    $hash = hash_file('sha256', $path);
    $stmt = $db->prepare("INSERT INTO files (path, file_hash, course, category) VALUES (?,?,?,?)");
    $stmt->execute([$path, $hash, $course, 'Notes']);
    $fid = $db->lastInsertId();

    $stmt = $db->prepare("INSERT INTO search_index (file_id, text_content) VALUES (?,?)");
    $stmt->execute([$fid, $content]);

    json_out(["success" => true, "id" => $fid, "path" => $path]);
}

// ── MOVE TO BIN ───────────────────────────────────────────────────────────
if ($action === 'delete_file' && $method === 'POST') {
    $data = json_decode(file_get_contents('php://input'), true);
    $id   = (int)($data['id'] ?? 0);
    $stmt = $db->prepare("UPDATE files SET deleted_at=CURRENT_TIMESTAMP WHERE id=?");
    $stmt->execute([$id]);
    json_out(["success" => true]);
}

// ── SERVE FILE (with range support) ──────────────────────────────────────
if ($action === 'serve_file') {
    $id   = (int)($_GET['id'] ?? 0);
    $stmt = $db->prepare("SELECT path FROM files WHERE id=? AND deleted_at IS NULL");
    $stmt->execute([$id]);
    $file = $stmt->fetch();

    if (!$file || !file_exists($file['path'])) {
        header("HTTP/1.0 404 Not Found");
        echo "File not found."; exit;
    }

    $path = $file['path'];
    $mime = mime_content_type($path) ?: 'application/octet-stream';
    $size = filesize($path);
    $start = 0; $end = $size - 1; $length = $size;

    header("Content-Type: $mime");
    header("Accept-Ranges: bytes");
    header("Content-Disposition: inline; filename=\"" . basename($path) . "\"");

    if (isset($_SERVER['HTTP_RANGE'])) {
        [, $range] = explode('=', $_SERVER['HTTP_RANGE'], 2);
        if (strpos($range, ',') !== false) {
            header('HTTP/1.1 416 Requested Range Not Satisfiable');
            exit;
        }
        [$c_start, $c_end] = explode('-', $range);
        $c_start = (int)$c_start;
        $c_end   = $c_end !== '' ? (int)$c_end : $size - 1;
        if ($c_end >= $size) $c_end = $size - 1;
        $start = $c_start; $end = $c_end;
        $length = $end - $start + 1;
        header("HTTP/1.1 206 Partial Content");
    }
    header("Content-Range: bytes $start-$end/$size");
    header("Content-Length: $length");

    $fp = fopen($path, 'rb');
    fseek($fp, $start);
    $buf = 1024 * 8;
    while (!feof($fp) && ftell($fp) <= $end) {
        $chunk = min($buf, $end - ftell($fp) + 1);
        echo fread($fp, $chunk);
        flush();
    }
    fclose($fp);
    exit;
}

// ── WEATHER (proxy wttr.in) ───────────────────────────────────────────────
if ($action === 'weather') {
    $ctx = stream_context_create(['http' => ['timeout' => 5, 'header' => 'User-Agent: Mozilla/5.0']]);
    $raw = @file_get_contents("https://wttr.in/Bulawayo?format=j1", false, $ctx);
    if ($raw) {
        $data = json_decode($raw, true);
        $c    = $data['current_condition'][0];
        json_out(["temp" => $c['temp_C'] . "°C", "desc" => $c['weatherDesc'][0]['value']]);
    } else {
        json_out(["temp" => "--°C", "desc" => "Unavailable"]);
    }
}

json_out(["error" => "Invalid action"]);

function json_out($data) {
    header("Content-Type: application/json");
    echo json_encode($data);
    exit;
}
