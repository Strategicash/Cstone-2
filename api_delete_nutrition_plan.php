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

$member_id = auth_resolve_user_id($authUser, $data['member_id'] ?? $_GET['member_id'] ?? null);
$planId = (int) ($data['id'] ?? $data['plan_id'] ?? $_GET['id'] ?? 0);

if ($member_id <= 0 || $planId <= 0) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'A valid plan is required']);
    exit;
}

nutrition_ensure_schema($conn);

$plan = nutrition_fetch_single_plan($conn, $planId, $member_id);
if (!$plan) {
    http_response_code(404);
    echo json_encode(['success' => false, 'message' => 'Nutrition plan not found']);
    exit;
}

$stmt = $conn->prepare("DELETE FROM nutrition_plans WHERE id = ? AND member_id = ?");
if (!$stmt) {
    echo json_encode(['success' => false, 'message' => 'Failed to prepare plan deletion']);
    exit;
}
$stmt->bind_param('ii', $planId, $member_id);
$stmt->execute();
$deleted = $stmt->affected_rows > 0;
$stmt->close();

if ($deleted && (int) ($plan['is_active'] ?? 0) === 1) {
    $find = $conn->prepare(
        "SELECT id FROM nutrition_plans
         WHERE member_id = ?
         ORDER BY COALESCE(updated_at, created_at) DESC, id DESC
         LIMIT 1"
    );
    if ($find) {
        $find->bind_param('i', $member_id);
        $find->execute();
        $next = $find->get_result()->fetch_assoc();
        $find->close();
        if ($next) {
            $nextId = (int) $next['id'];
            $activate = $conn->prepare("UPDATE nutrition_plans SET is_active = 1 WHERE id = ? AND member_id = ?");
            if ($activate) {
                $activate->bind_param('ii', $nextId, $member_id);
                $activate->execute();
                $activate->close();
            }
        }
    }
}

echo json_encode([
    'success' => $deleted,
    'message' => $deleted ? 'Nutrition plan deleted' : 'Unable to delete nutrition plan',
]);

$conn->close();
