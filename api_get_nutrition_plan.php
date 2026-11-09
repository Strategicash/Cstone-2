<?php
header('Content-Type: application/json');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
require_once 'config.php';
require_once 'nutrition_helpers.php';

function nutrition_plan_input(): array
{
    $input = array_merge($_GET, $_POST);
    $rawBody = file_get_contents('php://input');
    if (is_string($rawBody) && trim($rawBody) !== '') {
        $decoded = json_decode($rawBody, true);
        if (is_array($decoded)) {
            $input = array_merge($input, $decoded);
        }
    }

    return $input;
}

$input = nutrition_plan_input();
$requestedMemberId = filter_var(
    $input['member_id'] ?? $input['user_id'] ?? null,
    FILTER_VALIDATE_INT
);
$requestedMemberId = $requestedMemberId === false ? 0 : (int) $requestedMemberId;

// A valid bearer token always wins: members can only read their own plan,
// while admins/coaches may target the requested member. Requests from older
// mobile builds that only pass member_id are still supported, but an invalid
// bearer token is rejected instead of silently falling back.
$authUser = auth_authenticate($conn);
if ($authUser !== null) {
    $member_id = auth_resolve_user_id($authUser, $requestedMemberId);
} elseif (auth_bearer_token() !== null) {
    http_response_code(401);
    echo json_encode([
        'success' => false,
        'message' => 'Unauthorized. Please log in again.',
    ]);
    exit;
} else {
    $member_id = $requestedMemberId;
}

if ($member_id <= 0) {
    http_response_code(401);
    echo json_encode([
        'success' => false,
        'message' => 'Unauthorized. Please log in again.',
    ]);
    exit;
}

nutrition_ensure_schema($conn);

$requestedPlanId = isset($input['plan_id']) ? (int) $input['plan_id'] : 0;
$selected = $requestedPlanId > 0
    ? nutrition_fetch_single_plan($conn, $requestedPlanId, $member_id)
    : null;
if (!$selected) {
    $selected = nutrition_fetch_active_plan($conn, $member_id);
}

$plan = nutrition_public_plan($selected);
$plans = nutrition_fetch_plans($conn, $member_id);
$weightData = nutrition_fetch_weight_data($conn, $member_id);
$date = nutrition_normalize_date($input['date'] ?? null);
$foodLog = nutrition_fetch_food_log($conn, $member_id, $date);
$recommendation = nutrition_build_recommendation($selected, $weightData['entries']);

echo json_encode([
    'success' => true,
    'plan' => $plan,
    'selected_plan_id' => $plan['id'] ?? null,
    'plans' => $plans,
    'recommendation' => $recommendation,
    'weight_history' => $weightData['entries'],
    'food_log' => $foodLog,
    'server_date' => $date,
    'latest_height_cm' => $weightData['latest_height_cm'],
    'latest_bmi' => $weightData['latest_bmi'],
]);

$conn->close();
