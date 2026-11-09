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
if ($member_id <= 0) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Unable to identify member']);
    exit;
}

nutrition_ensure_schema($conn);

$planId = (int) ($data['id'] ?? 0);
$existing = null;
if ($planId > 0) {
    $existing = nutrition_fetch_single_plan($conn, $planId, $member_id);
    if (!$existing) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Nutrition plan not found']);
        exit;
    }
}

$plan_name = trim((string) ($data['plan_name'] ?? $existing['plan_name'] ?? 'My Nutrition Plan'));
if ($plan_name === '') {
    $plan_name = 'My Nutrition Plan';
}
if (mb_strlen($plan_name) > 120) {
    $plan_name = mb_substr($plan_name, 0, 120);
}

$goal = nutrition_normalize_goal($data['goal'] ?? $existing['goal'] ?? 'Maintenance');
$goal_weight_kg = array_key_exists('goal_weight_kg', $data)
    ? nutrition_num($data['goal_weight_kg'])
    : nutrition_num($existing['goal_weight_kg'] ?? null);
$calories = array_key_exists('daily_calories', $data)
    ? nutrition_num($data['daily_calories'])
    : (array_key_exists('calories', $data)
        ? nutrition_num($data['calories'])
        : nutrition_num($existing['calories'] ?? null));
$protein_g = array_key_exists('protein_g', $data)
    ? nutrition_num($data['protein_g'])
    : nutrition_num($existing['protein_g'] ?? null);
$carbs_g = array_key_exists('carbs_g', $data)
    ? nutrition_num($data['carbs_g'])
    : nutrition_num($existing['carbs_g'] ?? null);
$fats_g = array_key_exists('fats_g', $data)
    ? nutrition_num($data['fats_g'])
    : nutrition_num($existing['fats_g'] ?? null);
$meals_per_day = array_key_exists('meals_per_day', $data)
    ? (int) $data['meals_per_day']
    : (int) ($existing['meals_per_day'] ?? 3);
$notes = array_key_exists('notes', $data)
    ? trim((string) ($data['notes'] ?? ''))
    : trim((string) ($existing['notes'] ?? ''));
$notes = $notes === '' ? null : $notes;

$activity_level = strtolower(trim((string) ($data['activity_level'] ?? $existing['activity_level'] ?? 'moderate')));
$allowedActivity = ['sedentary', 'light', 'moderate', 'active', 'very_active'];
if (!in_array($activity_level, $allowedActivity, true)) {
    $activity_level = 'moderate';
}

$auto_adjust = array_key_exists('auto_adjust', $data)
    ? (int) filter_var($data['auto_adjust'], FILTER_VALIDATE_BOOLEAN)
    : (int) ($existing['auto_adjust'] ?? 1);

if ($calories !== null && ($calories < 0 || $calories > 10000)) {
    echo json_encode(['success' => false, 'message' => 'Daily calories must be between 0 and 10,000.']);
    exit;
}
foreach (['protein_g' => $protein_g, 'carbs_g' => $carbs_g, 'fats_g' => $fats_g] as $key => $value) {
    if ($value !== null && ($value < 0 || $value > 2000)) {
        echo json_encode(['success' => false, 'message' => 'Macro values must be between 0 and 2,000 grams.']);
        exit;
    }
}
if ($goal_weight_kg !== null && ($goal_weight_kg < 20 || $goal_weight_kg > 500)) {
    echo json_encode(['success' => false, 'message' => 'Goal weight must be between 20 and 500 kg.']);
    exit;
}
if ($meals_per_day < 1 || $meals_per_day > 12) {
    $meals_per_day = 3;
}

if ($existing) {
    $stmt = $conn->prepare(
        "UPDATE nutrition_plans
         SET plan_name = ?, goal = ?, goal_weight_kg = ?, calories = ?, protein_g = ?,
             carbs_g = ?, fats_g = ?, meals_per_day = ?, notes = ?, activity_level = ?,
             auto_adjust = ?, updated_at = NOW(), last_adjusted_at = NULL, adjustment_note = NULL
         WHERE id = ? AND member_id = ?"
    );
    if (!$stmt) {
        echo json_encode(['success' => false, 'message' => 'Failed to prepare nutrition plan update']);
        exit;
    }
    $stmt->bind_param(
        'ssdddddissiii',
        $plan_name,
        $goal,
        $goal_weight_kg,
        $calories,
        $protein_g,
        $carbs_g,
        $fats_g,
        $meals_per_day,
        $notes,
        $activity_level,
        $auto_adjust,
        $planId,
        $member_id
    );
} else {
    $conn->query("UPDATE nutrition_plans SET is_active = 0 WHERE member_id = " . (int) $member_id);

    $stmt = $conn->prepare(
        "INSERT INTO nutrition_plans
            (member_id, plan_name, goal, goal_weight_kg, calories, protein_g, carbs_g,
             fats_g, meals_per_day, notes, is_active, auto_adjust, activity_level, created_at, updated_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?, NOW(), NOW())"
    );
    if (!$stmt) {
        echo json_encode(['success' => false, 'message' => 'Failed to prepare nutrition plan save']);
        exit;
    }
    $stmt->bind_param(
        'issdddddisis',
        $member_id,
        $plan_name,
        $goal,
        $goal_weight_kg,
        $calories,
        $protein_g,
        $carbs_g,
        $fats_g,
        $meals_per_day,
        $notes,
        $auto_adjust,
        $activity_level
    );
}

if (!$stmt->execute()) {
    echo json_encode(['success' => false, 'message' => 'Failed to save nutrition plan']);
    $stmt->close();
    $conn->close();
    exit;
}

$savedPlanId = $existing ? $planId : (int) $conn->insert_id;
$stmt->close();

$saved = nutrition_fetch_single_plan($conn, $savedPlanId, $member_id);
$weights = nutrition_fetch_weight_data($conn, $member_id);

echo json_encode([
    'success' => true,
    'message' => $existing ? 'Nutrition plan updated' : 'Nutrition plan created',
    'plan' => nutrition_public_plan($saved),
    'recommendation' => nutrition_build_recommendation($saved, $weights['entries']),
]);

$conn->close();
