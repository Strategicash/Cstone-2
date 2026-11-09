<?php
header('Content-Type: application/json');
require_once 'config.php';
require_once 'auth.php';
require_once __DIR__ . '/membership_helpers.php';
require_once __DIR__ . '/upload_helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed. Please use POST.']);
    exit;
}

$authUser = auth_require_user($conn);
ensure_membership_schema($conn);

$user_id = auth_resolve_user_id($authUser, $_POST['user_id'] ?? null);
$plan_id = (int) ($_POST['plan_id'] ?? 0);
$reference_number = trim((string) ($_POST['reference_number'] ?? ''));
$payment_method = trim((string) ($_POST['payment_method'] ?? ''));

if ($user_id <= 0 || $reference_number === '') {
    echo json_encode(['success' => false, 'message' => 'Missing required fields, including reference number']);
    $conn->close();
    exit;
}

if (strlen($reference_number) > 100) {
    echo json_encode(['success' => false, 'message' => 'Reference number is too long.']);
    $conn->close();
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
$proofFile = $_FILES['proof'] ?? null;
if (is_array($proofFile) && !is_array($proofFile['error'] ?? null)) {
    $proofError = (int) ($proofFile['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($proofError !== UPLOAD_ERR_NO_FILE) {
        $proof_path = upload_store_image($proofFile, 'payment_proofs', 'payment_' . $user_id);
        if ($proof_path === null) {
            http_response_code(422);
            echo json_encode([
                'success' => false,
                'message' => 'Invalid proof of payment. Upload a JPG, PNG, or WebP image up to 5 MB.',
            ]);
            $conn->close();
            exit;
        }
    }
}

$plan_id_param = $plan_id;
$stmt = $conn->prepare("INSERT INTO payments (user_id, description, amount, status, proof_file, reference_number, plan_id, plan_duration_days) VALUES (?, ?, ?, 'pending', ?, ?, ?, ?)");
if (!$stmt) {
    if ($proof_path !== null) {
        upload_delete_stored_file($proof_path);
    }
    echo json_encode(['success' => false, 'message' => 'Failed to submit payment']);
    $conn->close();
    exit;
}
$stmt->bind_param("issssii", $user_id, $description, $amount, $proof_path, $reference_number, $plan_id_param, $plan_duration_days);

if ($stmt->execute()) {
    echo json_encode(['success' => true, 'message' => 'Payment submitted, pending confirmation']);
} else {
    // Do not leave an orphaned proof image behind when the insert fails.
    if ($proof_path !== null) {
        upload_delete_stored_file($proof_path);
    }
    echo json_encode(['success' => false, 'message' => 'Failed to submit payment']);
}

$stmt->close();
$conn->close();
