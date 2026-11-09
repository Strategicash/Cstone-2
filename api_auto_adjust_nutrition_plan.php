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

if ($member_id <= 0) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Unable to identify member']);
    exit;
}

nutrition_ensure_schema($conn);

$plan = $planId > 0
    ? nutrition_fetch_single_plan($conn, $planId, $member_id)
    : nutrition_fetch_active_plan($conn, $member_id);

if (!$plan) {
    http_response_code(404);
    echo json_encode(['success' => false, 'message' => 'No nutrition plan found']);
    exit;
}

$weights = nutrition_fetch_weight_data($conn, $member_id);
$recommendation = nutrition_build_recommendation($plan, $weights['entries']);

if (empty($recommendation['eligible'])) {
    echo json_encode([
        'success' => false,
        'message' => $recommendation['message'] ?: 'No adjustment is needed right now.',
        'recommendation' => $recommendation,
    ]);
    $conn->close();
    exit;
}

$suggested = $recommendation['suggested'];
$calories = nutrition_num($suggested['daily_calories'] ?? null);
$protein = nutrition_num($suggested['protein_g'] ?? null);
$carbs = nutrition_num($suggested['carbs_g'] ?? null);
$fats = nutrition_num($suggested['fats_g'] ?? null);

if ($calories === null || $protein === null || $carbs === null || $fats === null) {
    echo json_encode([
        'success' => false,
        'message' => 'Not enough data to calculate new targets.',
        'recommendation' => $recommendation,
    ]);
    $conn->close();
    exit;
}

$planId = (int) $plan['id'];
$note = (string) ($recommendation['message'] ?? 'Smart adjustment applied');
$stmt = $conn->prepare(
    "UPDATE nutrition_plans
     SET calories = ?, protein_g = ?, carbs_g = ?, fats_g = ?,
         last_adjusted_at = NOW(), adjustment_note = ?, updated_at = NOW()
     WHERE id = ? AND member_id = ?"
);
if (!$stmt) {
    echo json_encode(['success' => false, 'message' => 'Failed to prepare smart adjustment']);
    exit;
}
$stmt->bind_param('ddddsii', $calories, $protein, $carbs, $fats, $note, $planId, $member_id);
$stmt->execute();
$stmt->close();

$saved = nutrition_fetch_single_plan($conn, $planId, $member_id);
$recommendation['status'] = 'applied';
$recommendation['eligible'] = false;
$recommendation['message'] = 'Targets updated. Log a new weigh-in before the next adjustment.';

echo json_encode([
    'success' => true,
    'message' => 'Smart targets applied',
    'plan' => nutrition_public_plan($saved),
    'recommendation' => $recommendation,
]);

$conn->close();
