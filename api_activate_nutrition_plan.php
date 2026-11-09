<?php
header('Content-Type: application/json');
require_once 'config.php';
require_once 'nutrition_helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed. Please use POST.']);
    exit;
}

$authUser = auth_require_user($conn);
$data = json_decode(file_get_contents('php://input'), true);
if (!is_array($data)) {
    $data = [];
}

$member_id = auth_resolve_user_id($authUser, $data['member_id'] ?? null);
$planId = (int) ($data['plan_id'] ?? $data['id'] ?? 0);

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

$conn->query("UPDATE nutrition_plans SET is_active = 0 WHERE member_id = " . (int) $member_id);

$stmt = $conn->prepare(
    "UPDATE nutrition_plans
     SET is_active = 1, updated_at = NOW()
     WHERE id = ? AND member_id = ?"
);
if (!$stmt) {
    echo json_encode(['success' => false, 'message' => 'Failed to activate plan']);
    exit;
}
$stmt->bind_param('ii', $planId, $member_id);
$stmt->execute();
$stmt->close();

$saved = nutrition_fetch_single_plan($conn, $planId, $member_id);
$weights = nutrition_fetch_weight_data($conn, $member_id);

echo json_encode([
    'success' => true,
    'message' => 'Active nutrition plan updated',
    'plan' => nutrition_public_plan($saved),
    'recommendation' => nutrition_build_recommendation($saved, $weights['entries']),
]);

$conn->close();
