<?php
header('Content-Type: application/json');
require_once 'config.php';
require_once 'auth.php';
require_once __DIR__ . '/upload_helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed. Please use POST.']);
    exit;
}

$authUser = auth_require_user($conn);
$user_id = auth_resolve_user_id($authUser, $_POST['user_id'] ?? null);

if ($user_id <= 0) {
    echo json_encode(['success' => false, 'message' => 'Unable to identify user']);
    $conn->close();
    exit;
}

$photoFile = $_FILES['photo'] ?? null;
if (
    !is_array($photoFile)
    || is_array($photoFile['error'] ?? null)
    || (int) ($photoFile['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE
) {
    echo json_encode(['success' => false, 'message' => 'No photo uploaded']);
    $conn->close();
    exit;
}

// Remember the old photo so it can be cleaned up after a successful update.
$oldStmt = $conn->prepare("SELECT photo_url FROM users WHERE id = ? LIMIT 1");
if (!$oldStmt) {
    echo json_encode(['success' => false, 'message' => 'Failed to update profile photo']);
    $conn->close();
    exit;
}
$oldStmt->bind_param("i", $user_id);
$oldStmt->execute();
$oldRow = $oldStmt->get_result()->fetch_assoc();
$oldStmt->close();
$oldPhoto = $oldRow ? (string) ($oldRow['photo_url'] ?? '') : '';

$destination = upload_store_image($photoFile, 'profile_photos', 'profile_' . $user_id);
if ($destination === null) {
    http_response_code(422);
    echo json_encode([
        'success' => false,
        'message' => 'Invalid image. Upload a JPG, PNG, or WebP image up to 5 MB.',
    ]);
    $conn->close();
    exit;
}

$stmt = $conn->prepare("UPDATE users SET photo_url = ? WHERE id = ?");
if (!$stmt) {
    upload_delete_stored_file($destination);
    echo json_encode(['success' => false, 'message' => 'Failed to update profile photo']);
    $conn->close();
    exit;
}
$stmt->bind_param("si", $destination, $user_id);

if ($stmt->execute()) {
    if ($oldPhoto !== '' && $oldPhoto !== $destination) {
        upload_delete_stored_file($oldPhoto);
    }
    echo json_encode(['success' => true, 'message' => 'Profile photo updated', 'photo_url' => $destination]);
} else {
    upload_delete_stored_file($destination);
    echo json_encode(['success' => false, 'message' => 'Failed to update profile photo']);
}

$stmt->close();
$conn->close();
