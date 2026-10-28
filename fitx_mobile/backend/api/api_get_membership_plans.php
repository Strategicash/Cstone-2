<?php
// Version-controlled mirror of the deployed endpoint.
// Deploy to: htdocs/Capstone Project1/api_get_membership_plans.php
// Requires config.php and membership_helpers.php alongside it on the server.
header('Content-Type: application/json');
require_once 'config.php';
require_once __DIR__ . '/membership_helpers.php';

ensure_membership_schema($conn);
$settingPrices = membership_prices_from_settings($conn);

$stmt = $conn->prepare("SELECT id, plan_name, duration_days, price FROM membership_plans WHERE is_active = 1 ORDER BY sort_order ASC, duration_days ASC");
if (!$stmt) {
    echo json_encode(['success' => false, 'message' => 'Failed to prepare query']);
    $conn->close();
    exit;
}

$stmt->execute();
$result = $stmt->get_result();

$plans = [];
while ($row = $result->fetch_assoc()) {
    $days = (int) $row['duration_days'];
    $plans[] = [
        'id' => (int) $row['id'],
        'plan_name' => $row['plan_name'],
        'duration_days' => $days,
        'price' => $settingPrices[$days] ?? (float) $row['price'],
    ];
}

echo json_encode([
    'success' => true,
    'currency' => 'PHP',
    'plans' => $plans,
]);

$stmt->close();
$conn->close();
