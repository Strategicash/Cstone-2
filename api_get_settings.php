<?php
header('Content-Type: application/json');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');
require_once 'config.php';
require_once __DIR__ . '/membership_helpers.php';

ensure_membership_schema($conn);

$stmt = $conn->prepare("SELECT id, plan_name, duration_days, price FROM membership_plans WHERE is_active = 1 ORDER BY sort_order ASC, duration_days ASC");
if (!$stmt) {
    echo json_encode(['success' => false, 'message' => 'Failed to prepare query']);
    $conn->close();
    exit;
}

$stmt->execute();
$result = $stmt->get_result();

$plans = [];
$pricesByDuration = [];
while ($row = $result->fetch_assoc()) {
    $days = (int) $row['duration_days'];
    $price = (float) $row['price'];
    $plans[] = [
        'id' => (int) $row['id'],
        'plan_name' => $row['plan_name'],
        'duration_days' => $days,
        'price' => $price,
    ];
    if (!isset($pricesByDuration[$days])) {
        $pricesByDuration[$days] = $price;
    }
}
$stmt->close();

if (!$plans) {
    echo json_encode([
        'success' => false,
        'message' => 'Membership prices are not configured. Please contact the gym.',
    ]);
    $conn->close();
    exit;
}

$prices = [];
foreach (membership_price_setting_keys() as $days => $key) {
    $prices[$key] = $pricesByDuration[$days] ?? 0.0;
}
$prices['premium_price'] = $prices['monthly_price'];

echo json_encode([
    'success' => true,
    'currency' => 'PHP',
    'prices' => $prices,
    'plans' => $plans,
]);

$conn->close();
