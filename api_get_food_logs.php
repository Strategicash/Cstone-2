<?php
header('Content-Type: application/json');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
require_once 'config.php';
require_once 'nutrition_helpers.php';

$authUser = auth_require_user($conn);
$user_id = auth_resolve_user_id($authUser, $_GET['user_id'] ?? $_GET['member_id'] ?? null);

if ($user_id <= 0) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Unable to identify member']);
    exit;
}

nutrition_ensure_schema($conn);
$date = nutrition_normalize_date($_GET['date'] ?? null);

echo json_encode([
    'success' => true,
    'food_log' => nutrition_fetch_food_log($conn, $user_id, $date),
]);

$conn->close();
