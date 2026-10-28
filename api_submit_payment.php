<?php
header('Content-Type: application/json');
require_once 'config.php';
require_once __DIR__ . '/membership_helpers.php';

ensure_membership_schema($conn);

$user_id = (int) ($_POST['user_id'] ?? 0);
$plan_id = (int) ($_POST['plan_id'] ?? 0);
$reference_number = trim($_POST['reference_number'] ?? '');
$payment_method = trim($_POST['payment_method'] ?? '');

if ($user_id <= 0 || $reference_number === '') {
    echo json_encode(['success' => false, 'message' => 'Missing required fields, including reference number']);
    exit;
}

if ($plan_id <= 0) {
    echo json_encode(['success' => false, 'message' => 'A valid membership plan is required. Please refresh and try again.']);
    $conn->close();
    exit;
}

$stmt = $conn->prepare("SELECT plan_name, duration_days, price FROM membership_plans WHERE id = ? AND is_active = 1 LIMIT 1");
if (!$stmt) {
    echo json_encode(['success' => false, 'message' => 'Failed to prepare payment']);
    $conn->close();
    exit;
}
$stmt->bind_param("i", $plan_id);
$stmt->execute();
$plan = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$plan) {
    echo json_encode(['success' => false, 'message' => 'The selected membership plan is no longer available. Please refresh and try again.']);
    $conn->close();
    exit;
}

$plan_duration_days = (int) $plan['duration_days'];
$plan_price = (float) $plan['price'];
if ($plan_duration_days <= 0 || $plan_price <= 0) {
    echo json_encode(['success' => false, 'message' => 'This plan has no valid price configured. Please contact the gym.']);
    $conn->close();
    exit;
}

$method_labels = ['gcash' => 'GCash', 'bank transfer' => 'Bank Transfer', 'cash' => 'Cash'];
$method_label = $method_labels[strtolower($payment_method)] ?? '';
$method_suffix = $method_label !== '' ? ' (' . $method_label . ')' : '';

$amount = number_format($plan_price, 2, '.', '');
$description = $plan['plan_name'] . ' Membership — ' . date('F Y') . $method_suffix;

$proof_path = null;
if (isset($_FILES['proof']) && $_FILES['proof']['error'] === UPLOAD_ERR_OK) {
    $uploadDir = 'uploads/payment_proofs/';
    if (!is_dir($uploadDir)) {
        mkdir($uploadDir, 0755, true);
    }
    $ext = pathinfo($_FILES['proof']['name'], PATHINFO_EXTENSION);
    $filename = 'payment_' . $user_id . '_' . time() . '.' . $ext;
    $destination = $uploadDir . $filename;
    if (move_uploaded_file($_FILES['proof']['tmp_name'], $destination)) {
        $proof_path = $destination;
    }
}

$plan_id_param = $plan_id;
$stmt = $conn->prepare("INSERT INTO payments (user_id, description, amount, status, proof_file, reference_number, plan_id, plan_duration_days) VALUES (?, ?, ?, 'pending', ?, ?, ?, ?)");
if (!$stmt) {
    echo json_encode(['success' => false, 'message' => 'Failed to submit payment']);
    $conn->close();
    exit;
}
$stmt->bind_param("isdssii", $user_id, $description, $amount, $proof_path, $reference_number, $plan_id_param, $plan_duration_days);

if ($stmt->execute()) {
    echo json_encode(['success' => true, 'message' => 'Payment submitted, pending confirmation']);
} else {
    echo json_encode(['success' => false, 'message' => 'Failed to submit payment']);
}

$stmt->close();
$conn->close();
