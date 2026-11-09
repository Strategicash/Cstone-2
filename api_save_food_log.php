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

$user_id = auth_resolve_user_id($authUser, $data['user_id'] ?? $data['member_id'] ?? null);
if ($user_id <= 0) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Unable to identify member']);
    exit;
}

nutrition_ensure_schema($conn);

$entryId = (int) ($data['id'] ?? 0);
$foodName = trim((string) ($data['food_name'] ?? ''));
if ($foodName === '') {
    echo json_encode(['success' => false, 'message' => 'Food name is required.']);
    exit;
}
if (mb_strlen($foodName) > 255) {
    $foodName = mb_substr($foodName, 0, 255);
}

$brand = trim((string) ($data['brand'] ?? ''));
$barcode = trim((string) ($data['barcode'] ?? ''));
$mealType = nutrition_valid_meal_type($data['meal_type'] ?? 'snack');
$servingGrams = nutrition_num($data['serving_grams'] ?? null);
$servings = nutrition_num($data['servings'] ?? 1) ?? 1;
$calories = nutrition_num($data['calories'] ?? 0) ?? 0;
$protein = nutrition_num($data['protein_g'] ?? 0) ?? 0;
$carbs = nutrition_num($data['carbs_g'] ?? 0) ?? 0;
$fats = nutrition_num($data['fats_g'] ?? 0) ?? 0;
$imageUrl = trim((string) ($data['image_url'] ?? ''));
$date = nutrition_normalize_date($data['date'] ?? null);
$loggedAt = nutrition_normalize_datetime($data['logged_at'] ?? null, $date);

$planId = (int) ($data['plan_id'] ?? 0);
if ($planId > 0 && !nutrition_fetch_single_plan($conn, $planId, $user_id)) {
    $planId = 0;
}
$planId = $planId > 0 ? $planId : null;

if ($servings <= 0 || $servings > 100) {
    $servings = 1;
}
if ($servingGrams !== null && ($servingGrams <= 0 || $servingGrams > 10000)) {
    $servingGrams = null;
}
$calories = max(0, min(20000, $calories));
foreach ([$protein, $carbs, $fats] as $index => $value) {
    $value = max(0, min(2000, $value));
    if ($index === 0) {
        $protein = $value;
    } elseif ($index === 1) {
        $carbs = $value;
    } else {
        $fats = $value;
    }
}

if ($entryId > 0) {
    $check = $conn->prepare("SELECT id FROM food_logs WHERE id = ? AND user_id = ? LIMIT 1");
    if (!$check) {
        echo json_encode(['success' => false, 'message' => 'Failed to prepare food log update']);
        exit;
    }
    $check->bind_param('ii', $entryId, $user_id);
    $check->execute();
    $owned = (bool) $check->get_result()->fetch_assoc();
    $check->close();
    if (!$owned) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Food log entry not found']);
        exit;
    }

    $stmt = $conn->prepare(
        "UPDATE food_logs
         SET plan_id = ?, food_name = ?, brand = ?, barcode = ?, meal_type = ?,
             serving_grams = ?, servings = ?, calories = ?, protein_g = ?, carbs_g = ?,
             fats_g = ?, image_url = ?, logged_at = ?
         WHERE id = ? AND user_id = ?"
    );
    if (!$stmt) {
        echo json_encode(['success' => false, 'message' => 'Failed to prepare food log update']);
        exit;
    }
    $stmt->bind_param(
        'issssddddddssii',
        $planId,
        $foodName,
        $brand,
        $barcode,
        $mealType,
        $servingGrams,
        $servings,
        $calories,
        $protein,
        $carbs,
        $fats,
        $imageUrl,
        $loggedAt,
        $entryId,
        $user_id
    );
} else {
    $stmt = $conn->prepare(
        "INSERT INTO food_logs
            (user_id, plan_id, food_name, brand, barcode, meal_type, serving_grams,
             servings, calories, protein_g, carbs_g, fats_g, image_url, logged_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );
    if (!$stmt) {
        echo json_encode(['success' => false, 'message' => 'Failed to prepare food log save']);
        exit;
    }
    $stmt->bind_param(
        'iissssddddddss',
        $user_id,
        $planId,
        $foodName,
        $brand,
        $barcode,
        $mealType,
        $servingGrams,
        $servings,
        $calories,
        $protein,
        $carbs,
        $fats,
        $imageUrl,
        $loggedAt
    );
}

if (!$stmt->execute()) {
    echo json_encode(['success' => false, 'message' => 'Failed to save food log']);
    $stmt->close();
    $conn->close();
    exit;
}

$savedId = $entryId > 0 ? $entryId : (int) $conn->insert_id;
$stmt->close();

$find = $conn->prepare(
    "SELECT id, plan_id, food_name, brand, barcode, meal_type, serving_grams, servings,
            calories, protein_g, carbs_g, fats_g, image_url, logged_at
     FROM food_logs WHERE id = ? AND user_id = ? LIMIT 1"
);
$entry = null;
if ($find) {
    $find->bind_param('ii', $savedId, $user_id);
    $find->execute();
    $row = $find->get_result()->fetch_assoc();
    $find->close();
    $entry = $row ? nutrition_public_food_row($row) : null;
}

echo json_encode([
    'success' => true,
    'message' => $entryId > 0 ? 'Food entry updated' : 'Food logged',
    'entry' => $entry,
]);

$conn->close();
