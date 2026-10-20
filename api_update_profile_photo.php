<?php
header('Content-Type: application/json');
require_once 'config.php';

$user_id = $_POST['user_id'] ?? null;

if (empty($user_id)) {
    echo json_encode(['success' => false, 'message' => 'user_id is required']);
    exit;
}

if (!isset($_FILES['photo']) || $_FILES['photo']['error'] !== UPLOAD_ERR_OK) {
    echo json_encode(['success' => false, 'message' => 'No photo uploaded']);
    exit;
}

$ext = strtolower(pathinfo($_FILES['photo']['name'], PATHINFO_EXTENSION));
if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
    echo json_encode(['success' => false, 'message' => 'Unsupported image type']);
    exit;
}

$uploadDir = 'uploads/profile_photos/';
if (!is_dir($uploadDir)) {
    mkdir($uploadDir, 0755, true);
}

$filename = 'profile_' . $user_id . '_' . time() . '.' . $ext;
$destination = $uploadDir . $filename;

if (!move_uploaded_file($_FILES['photo']['tmp_name'], $destination)) {
    echo json_encode(['success' => false, 'message' => 'Failed to save photo']);
    exit;
}

$stmt = $conn->prepare("UPDATE users SET photo_url = ? WHERE id = ?");
$stmt->bind_param("si", $destination, $user_id);

if ($stmt->execute()) {
    echo json_encode(['success' => true, 'message' => 'Profile photo updated', 'photo_url' => $destination]);
} else {
    echo json_encode(['success' => false, 'message' => 'Failed to update profile photo']);
}

$stmt->close();
$conn->close();
