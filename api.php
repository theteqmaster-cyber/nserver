<?php
require_once('/var/www/html/ci_guard.php');
umask(0000);

// api.php — NServer REST API
// Mirrors core/database.py from Notak exactly.
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, DELETE");
header("Access-Control-Allow-Headers: Content-Type");

$vaultDir = (getenv('HOME') ?: '/home/mphatic') . "/StudyVault";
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
    $res = [];
    if (is_dir($vaultDir)) {
        foreach (scandir($vaultDir) as $f) {
            if ($f === '.' || $f === '..' || $f[0] === '.' || $f === '🌍 All Library') continue;
            if (is_dir($vaultDir . '/' . $f)) {
                $res[] = $f;
            }
        }
    }
    sort($res);
    json_out($res);
}

// ── FILES FOR COURSE ──────────────────────────────────────────────────────
if ($action === 'course_files') {
    $course = $_GET['course'] ?? 'all';

    // Synchronize files from filesystem to database
    $syncCourse = function($cName) use ($vaultDir, $db) {
        if ($cName === 'all' || $cName === '🌍 All Library') {
            if (is_dir($vaultDir)) {
                foreach (scandir($vaultDir) as $d) {
                    if ($d === '.' || $d === '..' || $d[0] === '.' || $d === '🌍 All Library') continue;
                    if (is_dir($vaultDir . '/' . $d)) {
                        $syncSub = function($subName) use ($vaultDir, $db) {
                            $cats = ['Notes', 'PDFs', 'Slides', 'Images', 'Other'];
                            foreach ($cats as $cat) {
                                $dir = $vaultDir . '/' . $subName . '/' . $cat;
                                if (is_dir($dir)) {
                                    foreach (scandir($dir) as $f) {
                                        if ($f === '.' || $f === '..' || $f[0] === '.') continue;
                                        $filePath = $dir . '/' . $f;
                                        if (is_file($filePath)) {
                                            $stmt = $db->prepare("SELECT count(*) FROM files WHERE path = ?");
                                            $stmt->execute([$filePath]);
                                            if ($stmt->fetchColumn() == 0) {
                                                $hash = hash_file('sha256', $filePath);
                                                $stmtInsert = $db->prepare("INSERT INTO files (path, file_hash, course, category) VALUES (?,?,?,?)");
                                                $stmtInsert->execute([$filePath, $hash, $subName, $cat]);
                                                if ($cat === 'Notes') {
                                                    $fid = $db->lastInsertId();
                                                    $content = @file_get_contents($filePath) ?: '';
                                                    $stmtSearch = $db->prepare("INSERT INTO search_index (file_id, text_content) VALUES (?,?)");
                                                    $stmtSearch->execute([$fid, $content]);
                                                }
                                            }
                                        }
                                    }
                                }
                            }
                        };
                        $syncSub($d);
                    }
                }
            }
            return;
        }

        $cats = ['Notes', 'PDFs', 'Slides', 'Images', 'Other'];
        foreach ($cats as $cat) {
            $dir = $vaultDir . '/' . $cName . '/' . $cat;
            if (is_dir($dir)) {
                foreach (scandir($dir) as $f) {
                    if ($f === '.' || $f === '..' || $f[0] === '.') continue;
                    $filePath = $dir . '/' . $f;
                    if (is_file($filePath)) {
                        $stmt = $db->prepare("SELECT count(*) FROM files WHERE path = ?");
                        $stmt->execute([$filePath]);
                        if ($stmt->fetchColumn() == 0) {
                            $hash = hash_file('sha256', $filePath);
                            $stmtInsert = $db->prepare("INSERT INTO files (path, file_hash, course, category) VALUES (?,?,?,?)");
                            $stmtInsert->execute([$filePath, $hash, $cName, $cat]);
                            if ($cat === 'Notes') {
                                $fid = $db->lastInsertId();
                                $content = @file_get_contents($filePath) ?: '';
                                $stmtSearch = $db->prepare("INSERT INTO search_index (file_id, text_content) VALUES (?,?)");
                                $stmtSearch->execute([$fid, $content]);
                            }
                        }
                    }
                }
            }
        }
    };

    $syncCourse($course);

    // Fetch files from DB
    if ($course === 'all') {
        $stmt = $db->query("SELECT id, path, course, category, created_at FROM files WHERE deleted_at IS NULL ORDER BY created_at DESC");
    } else {
        $stmt = $db->prepare("SELECT id, path, course, category, created_at FROM files WHERE course=? AND deleted_at IS NULL ORDER BY created_at DESC");
        $stmt->execute([$course]);
    }
    $files = $stmt->fetchAll();

    // Check if files exist on disk, filter out deleted ones
    $validFiles = [];
    foreach ($files as $f) {
        if (file_exists($f['path'])) {
            $f['name'] = basename($f['path']);
            $validFiles[] = $f;
        } else {
            // Mark as deleted in DB
            $stmtDel = $db->prepare("UPDATE files SET deleted_at = datetime('now') WHERE id = ?");
            $stmtDel->execute([$f['id']]);
        }
    }

    json_out($validFiles);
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
    $destDir  = $vaultDir . "/{$course}/Notes";
    if (!is_dir($destDir)) {
        mkdir($destDir, 0777, true);
        chmod($destDir, 0777);
    }
    $path = "$destDir/$filename";

    file_put_contents($path, $content);
    chmod($path, 0666);

    $hash = hash_file('sha256', $path);
    $stmt = $db->prepare("INSERT INTO files (path, file_hash, course, category) VALUES (?,?,?,?)");
    $stmt->execute([$path, $hash, $course, 'Notes']);
    $fid = $db->lastInsertId();

    $stmt = $db->prepare("INSERT INTO search_index (file_id, text_content) VALUES (?,?)");
    $stmt->execute([$fid, $content]);

    json_out(["success" => true, "id" => $fid, "path" => $path]);
}

// ── CREATE COURSE ─────────────────────────────────────────────────────────
if ($action === 'create_course' && $method === 'POST') {
    $data       = json_decode(file_get_contents('php://input'), true);
    $courseName = trim($data['name'] ?? '');
    if (empty($courseName)) json_out(["error" => "Course name required"]);

    // Sanitise: keep letters, digits, spaces, hyphens, underscores
    $safeName = preg_replace('/[^a-zA-Z0-9 \-_]/', '', $courseName);
    $safeName = trim($safeName);
    if (empty($safeName)) json_out(["error" => "Invalid course name"]);

    $courseDir = $vaultDir . '/' . $safeName;
    if (!is_dir($courseDir)) {
        mkdir($courseDir, 0777, true);
        chmod($courseDir, 0777);
    }
    $cats = ['Notes', 'PDFs', 'Slides', 'Images', 'Other'];
    foreach ($cats as $cat) {
        $d = $courseDir . '/' . $cat;
        if (!is_dir($d)) {
            mkdir($d, 0777, true);
            chmod($d, 0777);
        }
    }

    json_out(["success" => true, "name" => $safeName, "path" => $courseDir]);
}

// ── UPLOAD FILE TO VAULT ─────────────────────────────────────────────────
if ($action === 'upload_file' && $method === 'POST') {
    $course   = $_POST['course']   ?? '';
    $category = $_POST['category'] ?? '';

    if (empty($course) || empty($category)) {
        json_out(["error" => "Course and category are required"]);
    }
    if (empty($_FILES['file'])) {
        json_out(["error" => "No file uploaded"]);
    }

    $file = $_FILES['file'];
    if ($file['error'] !== UPLOAD_ERR_OK) {
        json_out(["error" => "Upload error code: " . $file['error']]);
    }

    // Determine category from MIME if not forced
    $mime = mime_content_type($file['tmp_name']) ?: '';
    if ($category === 'auto') {
        if (str_contains($mime, 'pdf'))                        $category = 'PDFs';
        elseif (str_starts_with($mime, 'image/'))              $category = 'Images';
        elseif (str_contains($mime, 'presentation') ||
                str_contains($file['name'], '.pptx') ||
                str_contains($file['name'], '.ppt'))           $category = 'Slides';
        elseif (str_starts_with($mime, 'text/'))               $category = 'Notes';
        else                                                   $category = 'Other';
    }

    $destDir = $vaultDir . '/' . $course . '/' . $category;
    if (!is_dir($destDir)) {
        mkdir($destDir, 0777, true);
        chmod($destDir, 0777);
    }

    // Avoid collisions by prefixing timestamp if name exists
    $origName = basename($file['name']);
    $safeName = preg_replace('/[^a-zA-Z0-9.\-_ ]/', '_', $origName);
    $destPath = $destDir . '/' . $safeName;
    if (file_exists($destPath)) {
        $ext      = pathinfo($safeName, PATHINFO_EXTENSION);
        $base     = pathinfo($safeName, PATHINFO_FILENAME);
        $safeName = $base . '_' . time() . ($ext ? ".$ext" : '');
        $destPath = $destDir . '/' . $safeName;
    }

    if (!move_uploaded_file($file['tmp_name'], $destPath)) {
        json_out(["error" => "Failed to save file to vault"]);
    }
    chmod($destPath, 0666);

    // Register in DB
    $hash = hash_file('sha256', $destPath);
    try {
        $stmt = $db->prepare("INSERT INTO files (path, file_hash, course, category) VALUES (?,?,?,?)");
        $stmt->execute([$destPath, $hash, $course, $category]);
        $fid = $db->lastInsertId();
    } catch (Exception $e) {
        // Duplicate hash — file already indexed
        json_out(["error" => "File already exists in vault: " . $e->getMessage()]);
    }

    json_out(["success" => true, "id" => $fid, "name" => $safeName, "path" => $destPath, "category" => $category]);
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

// ── COVER ART ──────────────────────────────────────────────────────────────
if ($action === 'cover') {
    header('Cache-Control: public, max-age=86400');
    $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
    $path = '';
    $course = $_GET['course'] ?? '';
    $title = '';
    
    if ($id > 0) {
        $stmt = $db->prepare("SELECT path, course, category FROM files WHERE id=? AND deleted_at IS NULL");
        $stmt->execute([$id]);
        $file = $stmt->fetch();
        if ($file) {
            $path = $file['path'];
            if (!$course) $course = $file['course'];
            $title = basename($path);
        }
    } elseif (!empty($_GET['path'])) {
        $path = $_GET['path'];
        $title = basename($path);
    }
    
    $type = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    
    // PDF Cover
    if ($type === 'pdf' && file_exists($path)) {
        $hash    = md5($path . filemtime($path));
        $outBase = sys_get_temp_dir() . '/nscov_' . $hash;
        $outJpg  = $outBase . '-1.jpg';

        if (!is_file($outJpg)) {
            exec('pdftoppm -f 1 -l 1 -scale-to 400 -jpeg '
               . escapeshellarg($path) . ' '
               . escapeshellarg($outBase) . ' 2>/dev/null');
        }
        if (is_file($outJpg)) {
            header('Content-Type: image/jpeg');
            header('Content-Length: ' . filesize($outJpg));
            readfile($outJpg);
            exit;
        }
    }
    
    // Office Cover
    $officeTypes = ['ppt', 'pptx', 'doc', 'docx', 'odp', 'odt', 'pps', 'ppsx'];
    if (in_array($type, $officeTypes, true) && file_exists($path)) {
        $xdg = ns_xdgThumbnail($path);
        if ($xdg) {
            header('Content-Type: image/png');
            header('Content-Length: ' . filesize($xdg));
            readfile($xdg);
            exit;
        }
        
        $lo = ns_libreOfficeCover($path, $type);
        if ($lo) {
            header('Content-Type: image/png');
            header('Content-Length: ' . filesize($lo));
            readfile($lo);
            exit;
        }
    }
    
    // SVG Fallback
    header('Content-Type: image/svg+xml; charset=UTF-8');
    echo ns_buildCoverSvg($type, $title ?: 'Document', $course ?: 'StudyVault');
    exit;
}

// ── CONVERT OFFICE DOCUMENT TO PDF ──────────────────────────────────────────
if ($action === 'convert') {
    $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
    $real = '';
    
    if ($id > 0) {
        $stmt = $db->prepare("SELECT path FROM files WHERE id=? AND deleted_at IS NULL");
        $stmt->execute([$id]);
        $file = $stmt->fetch();
        if ($file && file_exists($file['path'])) {
            $real = $file['path'];
        }
    } elseif (!empty($_GET['path'])) {
        $real = $_GET['path'];
    }
    
    if (!$real || !is_file($real)) {
        header("HTTP/1.0 404 Not Found");
        json_out(['error' => 'File not found']);
    }

    $ext = strtolower(pathinfo($real, PATHINFO_EXTENSION));
    $office_exts = ['doc','docx','odt','ppt','pptx','odp','pps','ppsx'];
    if (!in_array($ext, $office_exts, true)) {
        if ($ext === 'pdf') {
            header('Content-Type: application/pdf');
            header('Content-Length: ' . filesize($real));
            header('Content-Disposition: inline; filename="' . basename($real) . '"');
            readfile($real);
            exit;
        }
        json_out(['error' => 'Unsupported type for conversion: ' . $ext]);
    }

    $cacheDir = __DIR__ . '/.pdf_cache';
    if (!is_dir($cacheDir)) {
        @mkdir($cacheDir, 0777, true);
        @chmod($cacheDir, 0777);
    }

    $cache_key  = md5($real . filemtime($real));
    $cached_pdf = $cacheDir . '/' . $cache_key . '.pdf';

    if (!file_exists($cached_pdf)) {
        $lock_file = $cacheDir . '/' . $cache_key . '.lock';
        $lock_fp   = @fopen($lock_file, 'w');
        if ($lock_fp && flock($lock_fp, LOCK_EX)) {
            if (!file_exists($cached_pdf)) {
                $tmp_out = $cacheDir . '/tmp_' . $cache_key;
                if (!is_dir($tmp_out)) @mkdir($tmp_out, 0777, true);
                @chmod($tmp_out, 0777);

                $wrapper = '/usr/local/bin/qlibrary-convert';
                if (file_exists($wrapper)) {
                    $cmd = sprintf('sudo -n -u mphatic %s %s %s 2>&1', escapeshellarg($wrapper), escapeshellarg($real), escapeshellarg($tmp_out));
                } else {
                    $cmd = sprintf('HOME=/home/mphatic libreoffice --headless --convert-to pdf --outdir %s %s 2>&1', escapeshellarg($tmp_out), escapeshellarg($real));
                }

                exec($cmd, $stderr, $exit_code);

                $generated = glob($tmp_out . '/*.pdf');
                if (!empty($generated) && is_file($generated[0])) {
                    @rename($generated[0], $cached_pdf);
                    @chmod($cached_pdf, 0644);
                }
                
                foreach (glob($tmp_out . '/*') as $f) @unlink($f);
                @rmdir($tmp_out);
            }
            flock($lock_fp, LOCK_UN);
            fclose($lock_fp);
            @unlink($lock_file);
        }
    }

    if (file_exists($cached_pdf)) {
        $display_name = pathinfo(basename($real), PATHINFO_FILENAME) . '.pdf';
        header('Content-Type: application/pdf');
        header('Content-Length: ' . filesize($cached_pdf));
        header('Content-Disposition: inline; filename="' . $display_name . '"');
        header('Cache-Control: public, max-age=86400');
        readfile($cached_pdf);
        exit;
    }

    json_out(['error' => 'Conversion produced no output']);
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

function ns_xdgThumbnail(string $absPath): string|false {
    $uri  = 'file://' . $absPath;
    $hash = md5($uri);
    $homes = ['/home/mphatic'];
    foreach ($homes as $h) {
        foreach (['large', 'normal'] as $size) {
            $thumb = "{$h}/.cache/thumbnails/{$size}/{$hash}.png";
            if (is_readable($thumb) && filesize($thumb) > 500) return $thumb;
        }
    }
    return false;
}

function ns_libreOfficeCover(string $absPath, string $type): string|false {
    $hash   = md5($absPath . '@' . filemtime($absPath));
    $cached = sys_get_temp_dir() . '/nscov_lo_' . $hash . '.png';

    if (is_file($cached) && filesize($cached) > 1000) return $cached;

    $tmpOut  = sys_get_temp_dir() . '/nscov_work_' . $hash;
    $profile = sys_get_temp_dir() . '/lo_prof_' . $hash;
    @mkdir($tmpOut, 0770, true);
    @mkdir($profile, 0770, true);

    $cmd = 'HOME=/home/mphatic'
         . ' libreoffice --headless --norestore'
         . ' "-env:UserInstallation=file://' . $profile . '"'
         . ' --convert-to png'
         . ' --outdir ' . escapeshellarg($tmpOut)
         . ' ' . escapeshellarg($absPath)
         . ' 2>/dev/null';

    exec($cmd, $out, $code);

    $pngs = glob($tmpOut . '/*.png');
    if (!empty($pngs) && is_file($pngs[0]) && filesize($pngs[0]) > 1000) {
        if (function_exists('imagecreatefrompng')) {
            $src = @imagecreatefrompng($pngs[0]);
            if ($src) {
                $sw = imagesx($src); $sh = imagesy($src);
                $tw = 400; $th = (int)round($sh * ($tw / $sw));
                $dst = imagecreatetruecolor($tw, $th);
                $white = imagecolorallocate($dst, 255, 255, 255);
                imagefill($dst, 0, 0, $white);
                imagecopyresampled($dst, $src, 0, 0, 0, 0, $tw, $th, $sw, $sh);
                imagepng($dst, $cached, 7);
                imagedestroy($src); imagedestroy($dst);
            } else {
                copy($pngs[0], $cached);
            }
        } else {
            copy($pngs[0], $cached);
        }
    }

    foreach (glob($tmpOut . '/*') as $f) @unlink($f);
    @rmdir($tmpOut);

    return (is_file($cached) && filesize($cached) > 1000) ? $cached : false;
}

function ns_buildCoverSvg(string $type, string $title, string $folder): string {
    $theme = ns_courseTheme($folder, $type);
    $icon  = ns_fileIcon($type);
    $label = strtoupper($type ?: 'FILE');
    $short = substr(trim($title), 0, 48);
    if (strlen(trim($title)) > 48) $short .= '...';

    $words = explode(' ', $short);
    $line1 = ''; $line2 = ''; $cur = 0;
    foreach ($words as $w) {
        if ($cur === 0 && strlen($line1 . ' ' . $w) <= 20) {
            $line1 .= ($line1 ? ' ' : '') . $w;
        } elseif ($cur === 0) {
            $cur = 1; $line2 .= $w;
        } elseif (strlen($line2 . ' ' . $w) <= 22) {
            $line2 .= ($line2 ? ' ' : '') . $w;
        } else {
            $line2 = rtrim(substr($line2, 0, 20)) . '...';
            break;
        }
    }

    $c1 = $theme['c1']; $c2 = $theme['c2']; $c3 = $theme['c3'];
    $eL1 = htmlspecialchars($line1, ENT_XML1);
    $eL2 = htmlspecialchars($line2, ENT_XML1);
    $eLb = htmlspecialchars($label, ENT_XML1);
    $eFo = htmlspecialchars(substr($folder, 0, 26), ENT_XML1);

    $l2el = $line2
        ? "<text x=\"100\" y=\"198\" text-anchor=\"middle\" font-size=\"12.5\" font-weight=\"600\" fill=\"rgba(255,255,255,0.9)\" font-family=\"Inter,sans-serif\">{$eL2}</text>"
        : '';

    return <<<SVG
<svg xmlns="http://www.w3.org/2000/svg" width="200" height="280" viewBox="0 0 200 280">
  <defs>
    <linearGradient id="bg" x1="0" y1="0" x2="1" y2="1">
      <stop offset="0%" stop-color="{$c1}"/>
      <stop offset="100%" stop-color="{$c2}"/>
    </linearGradient>
    <linearGradient id="shine" x1="0" y1="0" x2="0" y2="1">
      <stop offset="0%" stop-color="rgba(255,255,255,0.15)"/>
      <stop offset="100%" stop-color="rgba(255,255,255,0)"/>
    </linearGradient>
  </defs>
  <rect width="200" height="280" rx="10" ry="10" fill="url(#bg)"/>
  <circle cx="160" cy="40" r="60" fill="{$c3}" opacity="0.18"/>
  <circle cx="20" cy="240" r="80" fill="{$c3}" opacity="0.12"/>
  <rect x="0" y="0" width="6" height="280" fill="{$c3}" opacity="0.7"/>
  <rect width="200" height="90" rx="10" fill="url(#shine)"/>
  <circle cx="100" cy="110" r="38" fill="rgba(0,0,0,0.25)"/>
  <circle cx="100" cy="110" r="34" fill="rgba(255,255,255,0.08)" stroke="rgba(255,255,255,0.2)" stroke-width="1"/>
  <text x="100" y="122" text-anchor="middle" font-size="30" font-family="serif">{$icon}</text>
  <rect x="14" y="14" width="44" height="20" rx="5" fill="rgba(0,0,0,0.4)"/>
  <text x="36" y="27" text-anchor="middle" font-size="9.5" font-weight="700" fill="{$c3}" font-family="Inter,sans-serif" letter-spacing="1">{$eLb}</text>
  <rect x="10" y="163" width="180" height="78" rx="6" fill="rgba(0,0,0,0.25)"/>
  <text x="100" y="182" text-anchor="middle" font-size="13" font-weight="700" fill="rgba(255,255,255,0.95)" font-family="Inter,sans-serif">{$eL1}</text>
  {$l2el}
  <text x="100" y="253" text-anchor="middle" font-size="9" fill="rgba(255,255,255,0.5)" font-family="Inter,sans-serif">{$eFo}</text>
  <rect x="60" y="261" width="80" height="2" rx="1" fill="{$c3}" opacity="0.5"/>
</svg>
SVG;
}

function ns_courseTheme(string $folder, string $type): array {
    $f = strtolower($folder);
    if (str_contains($f, 'research') || str_contains($f, 'scs2110')) return ['c1'=>'#0f2027','c2'=>'#1a3a4a','c3'=>'#22d3ee'];
    if (str_contains($f, 'artificial') || str_contains($f, ' ai') || str_contains($f, 'machine')) return ['c1'=>'#0d0621','c2'=>'#1e0f3c','c3'=>'#a78bfa'];
    if (str_contains($f, 'network') || str_contains($f, 'data comm') || str_contains($f, 'communicat')) return ['c1'=>'#001f3f','c2'=>'#003366','c3'=>'#38bdf8'];
    if (str_contains($f, 'web') || str_contains($f, 'html') || str_contains($f, 'css')) return ['c1'=>'#0f1f0f','c2'=>'#1a3a1a','c3'=>'#4ade80'];
    if (str_contains($f, 'java') || str_contains($f, 'program') || str_contains($f, 'brocode')) return ['c1'=>'#1a0f00','c2'=>'#3a1f00','c3'=>'#fb923c'];
    if (str_contains($f, 'statistic') || str_contains($f, 'math') || str_contains($f, 'calculus')) return ['c1'=>'#1f0a0a','c2'=>'#3d1515','c3'=>'#f87171'];
    if (str_contains($f, 'object') || str_contains($f, 'oop') || str_contains($f, 'software')) return ['c1'=>'#0a1a1f','c2'=>'#102030','c3'=>'#06b6d4'];
    return match($type) {
        'pdf'                   => ['c1'=>'#1a0a10','c2'=>'#2d1520','c3'=>'#f472b6'],
        'md'                    => ['c1'=>'#0a101a','c2'=>'#101f30','c3'=>'#38bdf8'],
        'pptx','ppt','odp','pps','ppsx' => ['c1'=>'#1a0f00','c2'=>'#331e00','c3'=>'#fb923c'],
        'docx','doc','odt'      => ['c1'=>'#001030','c2'=>'#002060','c3'=>'#60a5fa'],
        default                 => ['c1'=>'#0d1117','c2'=>'#1e2a3a','c3'=>'#6c63ff'],
    };
}

function ns_fileIcon(string $type): string {
    return match($type) {
        'pdf'                   => '&#128196;',
        'md'                    => '&#128221;',
        'pptx','ppt','odp','pps','ppsx' => '&#128202;',
        'docx','doc','odt'      => '&#128195;',
        'xlsx','xls'            => '&#128200;',
        'mp4','avi','mkv','mov' => '&#127916;',
        'mp3','wav','flac'      => '&#127925;',
        'zip','rar','7z'        => '&#128230;',
        'jpg','jpeg','png','gif','webp','svg' => '&#128444;',
        default                 => '&#128193;',
    };
}

