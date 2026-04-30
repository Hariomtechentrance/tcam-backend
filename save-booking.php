<?php
// TCAM Booking Handler - Production Ready
require_once 'config.php';

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['status' => 'error', 'message' => 'POST request required']);
    exit;
}

// Handle multipart/form-data POST (file uploads)
if (!isset($_POST['name'])) {
    echo json_encode(['status' => 'error', 'message' => 'Invalid or missing data']);
    exit;
}

// File upload handling with security checks
function saveUploadedFile($fileField, $prefix = '') {
    if (!isset($_FILES[$fileField]) || $_FILES[$fileField]['error'] !== UPLOAD_ERR_OK) return '';
    
    $file = $_FILES[$fileField];
    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    
    // Security checks
    if ($fileField === 'photo') {
        if ($file['size'] > MAX_PHOTO_SIZE) {
            throw new Exception('Photo size exceeds 2MB limit');
        }
        if (!in_array($ext, ALLOWED_IMAGE_TYPES)) {
            throw new Exception('Invalid photo format. Only JPG, PNG, GIF, WEBP allowed');
        }
    } else {
        if ($file['size'] > MAX_FILE_SIZE) {
            throw new Exception('File size exceeds 10MB limit');
        }
        if (!in_array($ext, array_merge(ALLOWED_IMAGE_TYPES, ALLOWED_DOCUMENT_TYPES))) {
            throw new Exception('Invalid file format');
        }
    }
    
    $filename = $prefix . uniqid('_', true) . '.' . $ext;
    $targetPath = UPLOAD_DIR . '/' . $filename;
    
    if (move_uploaded_file($file['tmp_name'], $targetPath)) {
        return UPLOAD_URL . $filename;
    }
    return '';
}

try {
    $proof_file_path = saveUploadedFile('proof_file', 'proof_');
    $photo_path = saveUploadedFile('photo', 'photo_');
} catch (Exception $e) {
    echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
    exit;
}

$db = new SQLite3(DB_PATH);
$db->exec('CREATE TABLE IF NOT EXISTS bookings (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    bookingId TEXT,
    name TEXT,
    dob TEXT,
    district TEXT,
    email TEXT,
    phone TEXT,
    proof TEXT,
    proof_file TEXT,
    photo TEXT,
    message TEXT,
    created_at TEXT
)');
$bookingId = uniqid('TCAM-');
$stmt = $db->prepare('INSERT INTO bookings (bookingId, name, dob, district, email, phone, proof, proof_file, photo, message, created_at)
    VALUES (:bookingId, :name, :dob, :district, :email, :phone, :proof, :proof_file, :photo, :message, :created_at)');
$stmt->bindValue(':bookingId', $bookingId, SQLITE3_TEXT);
$stmt->bindValue(':name', $_POST['name'], SQLITE3_TEXT);
$stmt->bindValue(':dob', isset($_POST['dob']) ? $_POST['dob'] : '', SQLITE3_TEXT);
$stmt->bindValue(':district', $_POST['district'], SQLITE3_TEXT);
$stmt->bindValue(':email', isset($_POST['email']) ? $_POST['email'] : '', SQLITE3_TEXT);
$stmt->bindValue(':phone', $_POST['phone'], SQLITE3_TEXT);
$stmt->bindValue(':proof', isset($_POST['proof']) ? $_POST['proof'] : '', SQLITE3_TEXT);
$stmt->bindValue(':proof_file', $proof_file_path, SQLITE3_TEXT);
$stmt->bindValue(':photo', $photo_path, SQLITE3_TEXT);
$stmt->bindValue(':message', isset($_POST['message']) ? $_POST['message'] : '', SQLITE3_TEXT);
$stmt->bindValue(':created_at', date('Y-m-d H:i:s'), SQLITE3_TEXT);
$result = $stmt->execute();
if ($result) {
    echo json_encode([
        'status' => 'success',
        'data' => [
            'bookingId' => $bookingId,
            'name' => $_POST['name'],
            'dob' => isset($_POST['dob']) ? $_POST['dob'] : '',
            'district' => $_POST['district'],
            'proof' => isset($_POST['proof']) ? $_POST['proof'] : '',
            'proof_file' => $proof_file_path,
            'photo' => $photo_path
        ]
    ]);
} else {
    echo json_encode(['status' => 'error', 'message' => 'Database insert failed']);
}
exit;
?>

