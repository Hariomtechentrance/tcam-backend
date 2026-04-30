<?php
/**
 * Admin API — TCAM
 * RESTful JSON API for admin AJAX operations
 */
session_start();

// Check auth
if (empty($_SESSION['admin_logged_in'])) {
    http_response_code(401);
    echo json_encode(['status' => 'error', 'message' => 'Unauthorized']);
    exit;
}

header('Content-Type: application/json; charset=UTF-8');

$dbPath = __DIR__ . '/tcam_bookings.db';
$db = new PDO('sqlite:' . $dbPath);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

// Auto-migrate
$db->exec("CREATE TABLE IF NOT EXISTS tournaments (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    tournament_id TEXT UNIQUE,
    name TEXT NOT NULL,
    start_date TEXT, end_date TEXT, venue TEXT, city TEXT,
    state TEXT DEFAULT 'Maharashtra', participants INTEGER DEFAULT 0,
    status TEXT DEFAULT 'upcoming', winner TEXT DEFAULT '', runner_up TEXT DEFAULT '',
    organizer TEXT DEFAULT '', contact_person TEXT DEFAULT '', contact_mobile TEXT DEFAULT '',
    prize_money TEXT DEFAULT '', description TEXT DEFAULT '', image_path TEXT DEFAULT '',
    featured INTEGER DEFAULT 0, created_at DATETIME DEFAULT CURRENT_TIMESTAMP
)");
$db->exec("CREATE TABLE IF NOT EXISTS gallery_images (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    filename TEXT NOT NULL, original_name TEXT, category TEXT DEFAULT 'general',
    tournament_id INTEGER DEFAULT NULL, caption TEXT DEFAULT '',
    uploaded_at DATETIME DEFAULT CURRENT_TIMESTAMP
)");
try { $db->exec("ALTER TABLE registrations ADD COLUMN status TEXT DEFAULT 'active'"); } catch (PDOException $e) {}
try { $db->exec("ALTER TABLE registrations ADD COLUMN date_of_birth TEXT DEFAULT ''"); } catch (PDOException $e) {}
$db->exec("CREATE TABLE IF NOT EXISTS contact_messages (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL, email TEXT NOT NULL, phone TEXT DEFAULT '',
    message TEXT NOT NULL, is_read INTEGER DEFAULT 0,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
)");

$action = $_GET['action'] ?? $_POST['action'] ?? '';
$method = $_SERVER['REQUEST_METHOD'];

switch ($action) {

    // ── DASHBOARD STATS ─────────────────────
    case 'stats':
        $total = $db->query("SELECT COUNT(*) FROM registrations")->fetchColumn();
        $today = $db->query("SELECT COUNT(*) FROM registrations WHERE DATE(created_at) = DATE('now')")->fetchColumn();
        $active = $db->query("SELECT COUNT(*) FROM registrations WHERE status = 'active' OR status IS NULL OR status = ''")->fetchColumn();
        $tournaments = $db->query("SELECT COUNT(*) FROM tournaments")->fetchColumn();
        $gallery = $db->query("SELECT COUNT(*) FROM gallery_images")->fetchColumn();
        $upcoming = $db->query("SELECT COUNT(*) FROM tournaments WHERE status = 'upcoming'")->fetchColumn();
        $ongoing = $db->query("SELECT COUNT(*) FROM tournaments WHERE status = 'ongoing'")->fetchColumn();
        $completed = $db->query("SELECT COUNT(*) FROM tournaments WHERE status = 'completed'")->fetchColumn();
        $contacts = $db->query("SELECT COUNT(*) FROM contact_messages")->fetchColumn();
        $unread = $db->query("SELECT COUNT(*) FROM contact_messages WHERE is_read = 0")->fetchColumn();
        echo json_encode([
            'status' => 'success',
            'data' => compact('total', 'today', 'active', 'tournaments', 'gallery', 'upcoming', 'ongoing', 'completed', 'contacts', 'unread')
        ]);
        break;

    // ── REGISTRATIONS ────────────────────────
    case 'registrations':
        if ($method === 'GET') {
            $where = [];
            $params = [];

            if (!empty($_GET['name'])) { $where[] = "r.name LIKE ?"; $params[] = '%' . $_GET['name'] . '%'; }
            if (!empty($_GET['mobile'])) { $where[] = "r.mobile LIKE ?"; $params[] = '%' . $_GET['mobile'] . '%'; }
            if (!empty($_GET['reg_id'])) { $where[] = "r.reg_id = ?"; $params[] = $_GET['reg_id']; }
            if (!empty($_GET['document_number'])) { $where[] = "(r.document_number LIKE ? OR r.document_number_normalized LIKE ?)"; $params[] = '%'.$_GET['document_number'].'%'; $params[] = '%'.$_GET['document_number'].'%'; }
            if (!empty($_GET['document_type'])) { $where[] = "r.document_type = ?"; $params[] = $_GET['document_type']; }
            if (!empty($_GET['city'])) { $where[] = "r.city LIKE ?"; $params[] = '%'.$_GET['city'].'%'; }
            if (!empty($_GET['status'])) { $where[] = "(r.status = ? " . ($_GET['status'] === 'active' ? "OR r.status IS NULL OR r.status = ''" : '') . ")"; $params[] = $_GET['status']; }
            if (!empty($_GET['date_from'])) { $where[] = "DATE(r.created_at) >= ?"; $params[] = $_GET['date_from']; }
            if (!empty($_GET['date_to'])) { $where[] = "DATE(r.created_at) <= ?"; $params[] = $_GET['date_to']; }
            if (!empty($_GET['dob'])) { $where[] = "r.date_of_birth = ?"; $params[] = $_GET['dob']; }

            $sql = "SELECT r.* FROM registrations r";
            if (!empty($where)) $sql .= " WHERE " . implode(" AND ", $where);
            $sql .= " ORDER BY r.created_at DESC LIMIT 500";

            $stmt = $db->prepare($sql);
            $stmt->execute($params);
            $results = $stmt->fetchAll();

            // Attach events for each
            foreach ($results as &$row) {
                $evStmt = $db->prepare("SELECT event_name, created_at FROM event_registrations WHERE registration_id = ? ORDER BY created_at DESC");
                $evStmt->execute([$row['id']]);
                $row['events'] = $evStmt->fetchAll();
            }

            echo json_encode(['status' => 'success', 'data' => $results, 'count' => count($results)]);
        }
        break;

    case 'registration_detail':
        $id = (int)($_GET['id'] ?? 0);
        $stmt = $db->prepare("SELECT * FROM registrations WHERE id = ?");
        $stmt->execute([$id]);
        $reg = $stmt->fetch();
        if (!$reg) { echo json_encode(['status'=>'error','message'=>'Not found']); break; }
        $evStmt = $db->prepare("SELECT * FROM event_registrations WHERE registration_id = ? ORDER BY created_at DESC");
        $evStmt->execute([$id]);
        $reg['events'] = $evStmt->fetchAll();
        echo json_encode(['status'=>'success','data'=>$reg]);
        break;

    case 'update_registration':
        if ($method === 'POST') {
            $id = (int)($_POST['id'] ?? 0);
            $fields = ['name','mobile','email','city','state','document_type','document_number','address','parent_name','emergency_contact','blood_group','status','date_of_birth'];
            $set = []; $params = [];
            foreach ($fields as $f) {
                if (isset($_POST[$f])) { $set[] = "$f = ?"; $params[] = $_POST[$f]; }
            }
            if (empty($set)) { echo json_encode(['status'=>'error','message'=>'No data']); break; }
            $params[] = $id;
            $db->prepare("UPDATE registrations SET " . implode(', ', $set) . " WHERE id = ?")->execute($params);
            echo json_encode(['status'=>'success','message'=>'Registration updated']);
        }
        break;

    case 'delete_registration':
        if ($method === 'POST') {
            $id = (int)($_POST['id'] ?? 0);
            $db->prepare("DELETE FROM event_registrations WHERE registration_id = ?")->execute([$id]);
            $db->prepare("DELETE FROM registrations WHERE id = ?")->execute([$id]);
            echo json_encode(['status'=>'success','message'=>'Registration deleted']);
        }
        break;

    // ── TOURNAMENTS ──────────────────────────
    case 'tournaments':
        if ($method === 'GET') {
            $rows = $db->query("SELECT * FROM tournaments ORDER BY created_at DESC")->fetchAll();
            echo json_encode(['status'=>'success','data'=>$rows]);
        }
        break;

    case 'add_tournament':
        if ($method === 'POST') {
            $tid = 'T' . str_pad((string)rand(100,9999), 4, '0', STR_PAD_LEFT);
            $stmt = $db->prepare("INSERT INTO tournaments (tournament_id, name, start_date, end_date, venue, city, state, participants, status, winner, runner_up, organizer, contact_person, contact_mobile, prize_money, description, featured) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
            $stmt->execute([
                $tid,
                $_POST['name'] ?? '',
                $_POST['start_date'] ?? '',
                $_POST['end_date'] ?? '',
                $_POST['venue'] ?? '',
                $_POST['city'] ?? '',
                $_POST['state'] ?? 'Maharashtra',
                (int)($_POST['participants'] ?? 0),
                $_POST['status'] ?? 'upcoming',
                $_POST['winner'] ?? '',
                $_POST['runner_up'] ?? '',
                $_POST['organizer'] ?? '',
                $_POST['contact_person'] ?? '',
                $_POST['contact_mobile'] ?? '',
                $_POST['prize_money'] ?? '',
                $_POST['description'] ?? '',
                (int)($_POST['featured'] ?? 0)
            ]);

            // Handle image upload
            if (!empty($_FILES['image']) && $_FILES['image']['error'] === UPLOAD_ERR_OK) {
                $ext = strtolower(pathinfo($_FILES['image']['name'], PATHINFO_EXTENSION));
                $fname = 'tournament_' . $tid . '_' . time() . '.' . $ext;
                $dir = __DIR__ . '/uploads/tournaments/';
                if (!is_dir($dir)) mkdir($dir, 0755, true);
                move_uploaded_file($_FILES['image']['tmp_name'], $dir . $fname);
                $db->prepare("UPDATE tournaments SET image_path = ? WHERE tournament_id = ?")->execute(['uploads/tournaments/' . $fname, $tid]);
            }

            echo json_encode(['status'=>'success','message'=>'Tournament added','tournament_id'=>$tid]);
        }
        break;

    case 'update_tournament':
        if ($method === 'POST') {
            $id = (int)($_POST['id'] ?? 0);
            $fields = ['name','start_date','end_date','venue','city','state','participants','status','winner','runner_up','organizer','contact_person','contact_mobile','prize_money','description','featured'];
            $set = []; $params = [];
            foreach ($fields as $f) {
                if (isset($_POST[$f])) {
                    $set[] = "$f = ?";
                    $params[] = ($f === 'participants' || $f === 'featured') ? (int)$_POST[$f] : $_POST[$f];
                }
            }
            if (empty($set)) { echo json_encode(['status'=>'error','message'=>'No data']); break; }
            $params[] = $id;
            $db->prepare("UPDATE tournaments SET " . implode(', ', $set) . " WHERE id = ?")->execute($params);

            // Image update
            if (!empty($_FILES['image']) && $_FILES['image']['error'] === UPLOAD_ERR_OK) {
                $ext = strtolower(pathinfo($_FILES['image']['name'], PATHINFO_EXTENSION));
                $fname = 'tournament_' . $id . '_' . time() . '.' . $ext;
                $dir = __DIR__ . '/uploads/tournaments/';
                if (!is_dir($dir)) mkdir($dir, 0755, true);
                move_uploaded_file($_FILES['image']['tmp_name'], $dir . $fname);
                $db->prepare("UPDATE tournaments SET image_path = ? WHERE id = ?")->execute(['uploads/tournaments/' . $fname, $id]);
            }

            echo json_encode(['status'=>'success','message'=>'Tournament updated']);
        }
        break;

    case 'delete_tournament':
        if ($method === 'POST') {
            $id = (int)($_POST['id'] ?? 0);
            $db->prepare("DELETE FROM tournaments WHERE id = ?")->execute([$id]);
            echo json_encode(['status'=>'success','message'=>'Tournament deleted']);
        }
        break;

    // ── GALLERY ──────────────────────────────
    case 'gallery':
        if ($method === 'GET') {
            $sql = "SELECT * FROM gallery_images";
            $params = [];
            if (!empty($_GET['category'])) {
                $sql .= " WHERE category = ?";
                $params[] = $_GET['category'];
            }
            $sql .= " ORDER BY uploaded_at DESC";
            $stmt = $db->prepare($sql);
            $stmt->execute($params);
            echo json_encode(['status'=>'success','data'=>$stmt->fetchAll()]);
        }
        break;

    case 'upload_gallery':
        if ($method === 'POST') {
            $category = $_POST['category'] ?? 'general';
            $caption = $_POST['caption'] ?? '';
            $tournament_id = !empty($_POST['tournament_id']) ? (int)$_POST['tournament_id'] : null;
            $uploaded = [];

            $dir = __DIR__ . '/uploads/gallery/';
            if (!is_dir($dir)) mkdir($dir, 0755, true);

            // Handle multiple files
            $files = $_FILES['images'] ?? null;
            if ($files && is_array($files['name'])) {
                for ($i = 0; $i < count($files['name']); $i++) {
                    if ($files['error'][$i] === UPLOAD_ERR_OK) {
                        $ext = strtolower(pathinfo($files['name'][$i], PATHINFO_EXTENSION));
                        if (!in_array($ext, ['jpg','jpeg','png','gif','webp'])) continue;
                        $fname = $category . '_' . time() . '_' . $i . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
                        if (move_uploaded_file($files['tmp_name'][$i], $dir . $fname)) {
                            $stmt = $db->prepare("INSERT INTO gallery_images (filename, original_name, category, tournament_id, caption) VALUES (?,?,?,?,?)");
                            $stmt->execute([$fname, $files['name'][$i], $category, $tournament_id, $caption]);
                            $uploaded[] = $fname;
                        }
                    }
                }
            }
            echo json_encode(['status'=>'success','message'=>count($uploaded).' image(s) uploaded','files'=>$uploaded]);
        }
        break;

    case 'delete_gallery':
        if ($method === 'POST') {
            $id = (int)($_POST['id'] ?? 0);
            $stmt = $db->prepare("SELECT filename FROM gallery_images WHERE id = ?");
            $stmt->execute([$id]);
            $img = $stmt->fetch();
            if ($img) {
                $path = __DIR__ . '/uploads/gallery/' . $img['filename'];
                if (file_exists($path)) unlink($path);
                $db->prepare("DELETE FROM gallery_images WHERE id = ?")->execute([$id]);
            }
            echo json_encode(['status'=>'success','message'=>'Image deleted']);
        }
        break;

    // ── EXPORT CSV ────────────────────────────
    case 'export_csv':
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="tcam_registrations_' . date('Y-m-d') . '.csv"');

        $where = []; $params = [];
        if (!empty($_GET['name'])) { $where[] = "name LIKE ?"; $params[] = '%'.$_GET['name'].'%'; }
        if (!empty($_GET['mobile'])) { $where[] = "mobile LIKE ?"; $params[] = '%'.$_GET['mobile'].'%'; }
        if (!empty($_GET['date_from'])) { $where[] = "DATE(created_at) >= ?"; $params[] = $_GET['date_from']; }
        if (!empty($_GET['date_to'])) { $where[] = "DATE(created_at) <= ?"; $params[] = $_GET['date_to']; }
        if (!empty($_GET['document_type'])) { $where[] = "document_type = ?"; $params[] = $_GET['document_type']; }
        if (!empty($_GET['status'])) { $where[] = "status = ?"; $params[] = $_GET['status']; }

        $sql = "SELECT * FROM registrations";
        if (!empty($where)) $sql .= " WHERE " . implode(" AND ", $where);
        $sql .= " ORDER BY created_at DESC";

        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        $out = fopen('php://output', 'w');
        fputcsv($out, ['TCAM ID','Name','Mobile','Email','City','State','DOB','Document Type','Document Number','Status','Registered Date']);
        foreach ($rows as $r) {
            fputcsv($out, [
                $r['reg_id'] ?? '', $r['name'] ?? '', $r['mobile'] ?? '', $r['email'] ?? '',
                $r['city'] ?? '', $r['state'] ?? '', $r['date_of_birth'] ?? '',
                $r['document_type'] ?? '', $r['document_number'] ?? '',
                $r['status'] ?? 'active', $r['created_at'] ?? ''
            ]);
        }
        fclose($out);
        exit;

    // ── CHANGE PASSWORD ──────────────────────
    case 'change_password':
        if ($method === 'POST') {
            $current = $_POST['current_password'] ?? '';
            $newPass = $_POST['new_password'] ?? '';
            if (strlen($newPass) < 6) {
                echo json_encode(['status'=>'error','message'=>'Password must be at least 6 characters']);
                break;
            }
            $uid = $_SESSION['admin_user_id'] ?? 0;
            $stmt = $db->prepare("SELECT password_hash FROM admin_users WHERE id = ?");
            $stmt->execute([$uid]);
            $user = $stmt->fetch();
            if (!$user || !password_verify($current, $user['password_hash'])) {
                echo json_encode(['status'=>'error','message'=>'Current password is incorrect']);
                break;
            }
            $hash = password_hash($newPass, PASSWORD_DEFAULT);
            $db->prepare("UPDATE admin_users SET password_hash = ? WHERE id = ?")->execute([$hash, $uid]);
            echo json_encode(['status'=>'success','message'=>'Password changed successfully']);
        }
        break;

    // ── CONTACT MESSAGES ─────────────────────
    case 'contacts':
        if ($method === 'GET') {
            $rows = $db->query("SELECT * FROM contact_messages ORDER BY created_at DESC LIMIT 200")->fetchAll();
            echo json_encode(['status'=>'success','data'=>$rows]);
        }
        break;

    case 'mark_contact_read':
        if ($method === 'POST') {
            $id = (int)($_POST['id'] ?? 0);
            $db->prepare("UPDATE contact_messages SET is_read = 1 WHERE id = ?")->execute([$id]);
            echo json_encode(['status'=>'success','message'=>'Marked as read']);
        }
        break;

    case 'delete_contact':
        if ($method === 'POST') {
            $id = (int)($_POST['id'] ?? 0);
            $db->prepare("DELETE FROM contact_messages WHERE id = ?")->execute([$id]);
            echo json_encode(['status'=>'success','message'=>'Message deleted']);
        }
        break;

    default:
        echo json_encode(['status' => 'error', 'message' => 'Unknown action: ' . $action]);
}
