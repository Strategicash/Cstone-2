<?php
header('Content-Type: application/json');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode([
        'status' => 'error',
        'message' => 'Method not allowed. Please use POST.',
    ]);
    exit;
}

require_once 'config.php';
require_once 'auth.php';
require_once __DIR__ . '/membership_helpers.php';

$authUser = auth_require_user($conn);

$rawBody = file_get_contents('php://input');
$payload = json_decode($rawBody, true);
if (!is_array($payload)) {
    $payload = $_POST;
}

$user_id = auth_resolve_user_id($authUser, $payload['user_id'] ?? null);
$plan_id = (int) ($payload['plan_id'] ?? 0);

if ($user_id <= 0 || $plan_id <= 0) {
    http_response_code(422);
    echo json_encode([
        'status' => 'error',
        'message' => 'A valid user and plan_id are required.',
    ]);
    exit;
}

// The server owns pricing: look up the plan by id and ignore any amount or
// plan name supplied by the client.
ensure_membership_schema($conn);
$planStmt = $conn->prepare("SELECT plan_name, duration_days, price FROM membership_plans WHERE id = ? AND is_active = 1 LIMIT 1");
if (!$planStmt) {
    http_response_code(500);
    echo json_encode([
        'status' => 'error',
        'message' => 'Unable to load the selected plan.',
    ]);
    exit;
}
$planStmt->bind_param("i", $plan_id);
$planStmt->execute();
$plan = $planStmt->get_result()->fetch_assoc();
$planStmt->close();

if (!$plan) {
    http_response_code(422);
    echo json_encode([
        'status' => 'error',
        'message' => 'The selected membership plan is not available.',
    ]);
    exit;
}

$plan_name = (string) $plan['plan_name'];
$plan_duration_days = (int) $plan['duration_days'];
$amount = round((float) $plan['price'], 2);

if ($plan_name === '' || $plan_duration_days <= 0 || $amount <= 0) {
    http_response_code(422);
    echo json_encode([
        'status' => 'error',
        'message' => 'This membership plan has no valid price configured.',
    ]);
    exit;
}

if (!defined('XENDIT_SECRET_KEY') || XENDIT_SECRET_KEY === '') {
    http_response_code(500);
    echo json_encode([
        'status' => 'error',
        'message' => 'Payment processing is not configured. Please contact the gym.',
    ]);
    exit;
}

// Keep the numeric FITX-PAY-{user_id}-{reference} shape expected by
// api_payment_webhook.php, but add a random suffix so two invoices created in
// the same second cannot collide.
try {
    $externalReference = time() . random_int(1000, 9999);
} catch (Throwable $e) {
    $externalReference = (string) time();
}
$externalId = 'FITX-PAY-' . $user_id . '-' . $externalReference;

$invoicePayload = [
    'external_id' => $externalId,
    'amount' => $amount,
    'description' => 'Fitx Gym Membership: ' . $plan_name,
    'currency' => 'PHP',
    'metadata' => [
        'user_id' => $user_id,
        'plan_id' => $plan_id,
        'plan_name' => $plan_name,
        'plan_duration_days' => $plan_duration_days,
        'amount' => $amount,
    ],
];

$requestBody = json_encode($invoicePayload);
if (!is_string($requestBody)) {
    http_response_code(500);
    echo json_encode([
        'status' => 'error',
        'message' => 'Unable to prepare the payment request.',
    ]);
    exit;
}

$ch = curl_init('https://api.xendit.co/v2/invoices');
if ($ch === false) {
    http_response_code(500);
    echo json_encode([
        'status' => 'error',
        'message' => 'Payment processing is unavailable. Please try again.',
    ]);
    exit;
}

curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => $requestBody,
    CURLOPT_HTTPHEADER => [
        'Content-Type: application/json',
        'Authorization: Basic ' . base64_encode(XENDIT_SECRET_KEY . ':'),
    ],
    CURLOPT_CONNECTTIMEOUT => 15,
    CURLOPT_TIMEOUT => 30,
    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_SSL_VERIFYHOST => 2,
]);

$response = curl_exec($ch);
$curlError = curl_error($ch);
$httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

if ($response === false) {
    error_log('Xendit invoice request failed: ' . $curlError);
    http_response_code(502);
    echo json_encode([
        'status' => 'error',
        'message' => 'Unable to reach the payment provider. Please try again.',
    ]);
    exit;
}

$decoded = json_decode($response, true);

if ($httpCode < 200 || $httpCode >= 300 || !is_array($decoded)) {
    $detail = 'HTTP ' . $httpCode;
    if (is_array($decoded)) {
        if (!empty($decoded['message'])) {
            $detail .= ' - ' . (string) $decoded['message'];
        } elseif (!empty($decoded['error_code'])) {
            $detail .= ' - ' . (string) $decoded['error_code'];
        }
    }
    error_log('Xendit invoice error: ' . $detail);

    http_response_code(502);
    echo json_encode([
        'status' => 'error',
        'message' => 'The payment provider could not create the invoice. Please try again.',
    ]);
    exit;
}

$invoiceUrl = (string) ($decoded['invoice_url'] ?? '');
$invoiceParts = parse_url($invoiceUrl);
$invoiceHost = is_array($invoiceParts) ? strtolower((string) ($invoiceParts['host'] ?? '')) : '';
$invoiceHostAllowed = $invoiceHost === 'xendit.co' || str_ends_with($invoiceHost, '.xendit.co');

if (
    $invoiceUrl === ''
    || filter_var($invoiceUrl, FILTER_VALIDATE_URL) === false
    || !is_array($invoiceParts)
    || strtolower((string) ($invoiceParts['scheme'] ?? '')) !== 'https'
    || !$invoiceHostAllowed
) {
    error_log('Xendit returned an invalid invoice URL.');
    http_response_code(502);
    echo json_encode([
        'status' => 'error',
        'message' => 'The payment provider returned an invalid checkout link. Please try again.',
    ]);
    exit;
}

echo json_encode([
    'status' => 'success',
    'invoice_url' => $invoiceUrl,
]);
