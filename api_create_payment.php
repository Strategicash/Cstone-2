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

$XENDIT_SECRET_KEY = 'xnd_development_NB8K7g7Irbi6Au2srSNla8FMfmZ1RA816HFH0ETshkMh9V1mDFHnRRGZfHCBgeP';

$rawBody = file_get_contents('php://input');
$payload = json_decode($rawBody, true);
if (!is_array($payload)) {
    $payload = $_POST;
}

$user_id = isset($payload['user_id']) ? (int) $payload['user_id'] : 0;
$plan_name = isset($payload['plan_name']) ? trim((string) $payload['plan_name']) : '';
$amount = isset($payload['amount']) ? (float) $payload['amount'] : 0.0;

if ($user_id <= 0 || $plan_name === '' || $amount <= 0) {
    http_response_code(422);
    echo json_encode([
        'status' => 'error',
        'message' => 'Missing or invalid required fields: user_id, plan_name, and amount.',
    ]);
    exit;
}

$invoicePayload = [
    'external_id' => 'FITX-PAY-' . $user_id . '-' . time(),
    'amount' => (float) $amount,
    'description' => 'Fitx Gym Membership: ' . $plan_name,
    'currency' => 'PHP',
];

$ch = curl_init('https://api.xendit.co/v2/invoices');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => json_encode($invoicePayload),
    CURLOPT_HTTPHEADER => [
        'Content-Type: application/json',
        'Authorization: Basic ' . base64_encode($XENDIT_SECRET_KEY . ':'),
    ],
    CURLOPT_CONNECTTIMEOUT => 15,
    CURLOPT_TIMEOUT => 30,
]);

$response = curl_exec($ch);
$curlError = curl_error($ch);
$httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

if ($response === false) {
    http_response_code(502);
    echo json_encode([
        'status' => 'error',
        'message' => 'Unable to reach Xendit: ' . $curlError,
    ]);
    exit;
}

$decoded = json_decode($response, true);

if ($httpCode < 200 || $httpCode >= 300 || !is_array($decoded)) {
    $message = 'Xendit could not create the invoice.';
    if (is_array($decoded)) {
        if (!empty($decoded['message'])) {
            $message = (string) $decoded['message'];
        } elseif (!empty($decoded['error_code'])) {
            $message = (string) $decoded['error_code'];
        }
    }

    http_response_code($httpCode >= 400 && $httpCode < 500 ? $httpCode : 502);
    echo json_encode([
        'status' => 'error',
        'message' => $message,
    ]);
    exit;
}

if (empty($decoded['invoice_url'])) {
    http_response_code(502);
    echo json_encode([
        'status' => 'error',
        'message' => 'Xendit did not return an invoice URL.',
    ]);
    exit;
}

echo json_encode([
    'status' => 'success',
    'invoice_url' => $decoded['invoice_url'],
]);
