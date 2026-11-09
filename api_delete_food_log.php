<?php
header('Content-Type: application/json');
require_once 'config.php';
require_once 'nutrition_helpers.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'POST';
if (!in_array($method, ['DELETE', 'POST'], true)) {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
    exit;
}

$authUser = auth_require_user($conn);
$data = json_decode(file_get_contents('php://input'), true);
if (!is_array($data)) {
    $data = [];
}

$user_id = auth_resolve_user_id($authUser, $data['user_id'] ?? $data['member_id'] ?? $_GET['user_id'] ?? null);
$entryId = (int) ($data['id'] ?? $data['entry_id'] ?? $_GET['id'] ?? 0);

if ($user_id <= 0 || $entryId <= 0) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'A valid food log entry is required']);
    exit;
}

nutrition_ensure_schema($conn);

$stmt = $conn->prepare("DELETE FROM food_logs WHERE id = ? AND user_id = ?");
if (!$stmt) {
    echo json_encode(['success' => false, 'message' => 'Failed to prepare food log deletion']);
    exit;
}
$stmt->bind_param('ii', $entryId, $user_id);
$stmt->execute();
$deleted = $stmt->affected_rows > 0;
$stmt->close();

echo json_encode([
    'success' => $deleted,
    'message' => $deleted ? 'Food entry deleted' : 'Food log entry not found',
]);

$conn->close();
