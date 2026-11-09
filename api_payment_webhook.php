<?php
/**
 * Xendit invoice webhook for FitX membership payments.
 *
 * Configure this URL in the Xendit Dashboard:
 *   https://<host>/api_payment_webhook.php
 *
 * Deploy alongside config.php on Hostinger.
 *
 * Optional webhook verification (recommended, set in config.php):
 *   XENDIT_CALLBACK_TOKEN
 *
 * Xendit sends invoice callbacks whose external_id follows:
 *   FITX-PAY-{user_id}-{timestamp}
 */

ini_set('display_errors', '0');
error_reporting(E_ALL);

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, x-callback-token');

function fitx_xendit_respond(int $httpStatus, array $payload): void
{
    http_response_code($httpStatus);
    echo json_encode(
        array_merge(['success' => false], $payload),
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
    );
    exit;
}

function fitx_xendit_config_value(array $names): string
{
    foreach ($names as $name) {
        if (defined($name)) {
            $value = constant($name);
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        $value = getenv($name);
        if (is_string($value) && trim($value) !== '') {
            return trim($value);
        }

        if (isset($GLOBALS[$name]) && is_string($GLOBALS[$name]) && trim($GLOBALS[$name]) !== '') {
            return trim($GLOBALS[$name]);
        }
    }

    return '';
}

function fitx_xendit_table_columns(mysqli $conn, string $table): array
{
    $columns = [];
    $result = $conn->query("SHOW COLUMNS FROM `$table`");
    if ($result) {
        while ($row = $result->fetch_assoc()) {
            if (isset($row['Field'])) {
                $columns[(string) $row['Field']] = true;
            }
        }
        $result->close();
    }
    return $columns;
}

function fitx_xendit_plan_duration_from_text(string $text, float $amount): int
{
    $value = strtolower($text);

    if (strpos($value, 'daily') !== false || strpos($value, '1 day') !== false) {
        return 1;
    }
    if (strpos($value, 'weekly') !== false || strpos($value, '1 week') !== false) {
        return 7;
    }
    if (strpos($value, '3 month') !== false || strpos($value, 'quarter') !== false) {
        return 90;
    }
    if (strpos($value, 'annual') !== false || strpos($value, 'year') !== false) {
        return 365;
    }
    if (strpos($value, 'month') !== false) {
        return 30;
    }

    if ($amount > 0) {
        if ($amount <= 100) {
            return 1;
        }
        if ($amount <= 500) {
            return 7;
        }
        if ($amount >= 15000) {
            return 365;
        }
        if ($amount >= 4000) {
            return 90;
        }
    }

    return 30;
}

function fitx_xendit_resolve_duration(
    mysqli $conn,
    int $planId,
    int $metadataDuration,
    string $planName,
    string $description,
    float $amount
): int {
    if ($metadataDuration > 0) {
        return $metadataDuration;
    }

    if ($planId > 0) {
        $stmt = $conn->prepare('SELECT duration_days FROM membership_plans WHERE id = ? LIMIT 1');
        if ($stmt) {
            $stmt->bind_param('i', $planId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($row && (int) $row['duration_days'] > 0) {
                return (int) $row['duration_days'];
            }
        }
    }

    if (trim($planName) !== '') {
        $duration = fitx_xendit_plan_duration_from_text($planName, $amount);
        if ($duration > 0) {
            return $duration;
        }
    }

    return fitx_xendit_plan_duration_from_text($description, $amount);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    fitx_xendit_respond(405, ['message' => 'Method not allowed. Use POST.']);
}

$configPath = __DIR__ . '/config.php';
if (!is_file($configPath)) {
    error_log('api_payment_webhook.php: config.php is missing');
    fitx_xendit_respond(500, ['message' => 'Webhook service is temporarily unavailable.']);
}

try {
    require_once $configPath;
} catch (Throwable $e) {
    error_log('api_payment_webhook.php: config load failed: ' . $e->getMessage());
    fitx_xendit_respond(500, ['message' => 'Webhook service is temporarily unavailable.']);
}

if (!isset($conn) || !($conn instanceof mysqli)) {
    error_log('api_payment_webhook.php: config.php did not provide a mysqli $conn');
    fitx_xendit_respond(500, ['message' => 'Webhook service is temporarily unavailable.']);
}

$expectedToken = fitx_xendit_config_value([
    'XENDIT_CALLBACK_TOKEN',
    'XENDIT_WEBHOOK_TOKEN',
    'xendit_callback_token',
    'xendit_webhook_token',
]);

if ($expectedToken === '') {
    error_log('api_payment_webhook.php: XENDIT_CALLBACK_TOKEN is not configured; rejecting callback.');
    fitx_xendit_respond(403, ['message' => 'Webhook verification is not configured.']);
}

$providedToken = (string) ($_SERVER['HTTP_X_CALLBACK_TOKEN'] ?? '');
if ($providedToken === '' || !hash_equals($expectedToken, $providedToken)) {
    fitx_xendit_respond(401, ['message' => 'Invalid callback token.']);
}

$rawBody = file_get_contents('php://input');
$payload = json_decode((string) $rawBody, true);

if (!is_array($payload)) {
    fitx_xendit_respond(400, ['message' => 'Invalid JSON payload.']);
}

// Only authenticated callbacks may touch membership/payment data.
$membershipHelpers = __DIR__ . '/membership_helpers.php';
if (is_file($membershipHelpers)) {
    try {
        require_once $membershipHelpers;
        if (function_exists('ensure_membership_schema')) {
            ensure_membership_schema($conn);
        }
    } catch (Throwable $e) {
        error_log('api_payment_webhook.php: membership schema check failed: ' . $e->getMessage());
    }
}

$data = (isset($payload['data']) && is_array($payload['data'])) ? $payload['data'] : $payload;

$event = strtolower(trim((string) ($payload['event'] ?? $data['event'] ?? '')));
$status = strtoupper(trim((string) ($data['status'] ?? $payload['status'] ?? '')));

$isPaid = $status === 'PAID'
    || $status === 'SETTLED'
    || strpos($event, 'invoice.paid') !== false
    || strpos($event, 'invoice.settled') !== false;

if (!$isPaid) {
    fitx_xendit_respond(200, [
        'success' => true,
        'status' => 'ignored',
        'message' => 'Invoice event is not a successful payment.',
    ]);
}

$externalId = trim((string) (
    $data['external_id']
    ?? $payload['external_id']
    ?? $data['reference_id']
    ?? ''
));

if ($externalId === '') {
    error_log('api_payment_webhook.php: paid callback has no external_id');
    fitx_xendit_respond(200, [
        'success' => true,
        'status' => 'ignored',
        'message' => 'Missing external_id.',
    ]);
}

if (!preg_match('/^FITX-PAY-(\d+)-(\d+)$/i', $externalId, $matches)) {
    error_log('api_payment_webhook.php: unrecognised external_id: ' . $externalId);
    fitx_xendit_respond(200, [
        'success' => true,
        'status' => 'ignored',
        'message' => 'Not a FitX membership payment.',
    ]);
}

$userId = (int) $matches[1];
if ($userId <= 0) {
    fitx_xendit_respond(200, [
        'success' => true,
        'status' => 'ignored',
        'message' => 'Invalid user reference.',
    ]);
}

$metadata = [];
if (isset($data['metadata']) && is_array($data['metadata'])) {
    $metadata = $data['metadata'];
} elseif (isset($payload['metadata']) && is_array($payload['metadata'])) {
    $metadata = $payload['metadata'];
}

$planId = (int) ($metadata['plan_id'] ?? 0);
$metadataDuration = (int) ($metadata['plan_duration_days'] ?? 0);
$planName = trim((string) ($metadata['plan_name'] ?? ''));
$invoiceDescription = trim((string) ($data['description'] ?? $payload['description'] ?? ''));

if ($planName === '' && $invoiceDescription !== '') {
    $membershipPosition = stripos($invoiceDescription, ' membership');
    $planName = $membershipPosition !== false
        ? trim(substr($invoiceDescription, 0, $membershipPosition))
        : $invoiceDescription;
}

$paidAmount = 0.0;
foreach ([
    $data['paid_amount'] ?? null,
    $data['amount'] ?? null,
    $payload['paid_amount'] ?? null,
    $payload['amount'] ?? null,
    $metadata['amount'] ?? null,
] as $candidate) {
    if (is_numeric($candidate) && (float) $candidate > 0) {
        $paidAmount = round((float) $candidate, 2);
        break;
    }
}

try {
    $conn->set_charset('utf8mb4');
    $conn->begin_transaction();
} catch (Throwable $e) {
    error_log('api_payment_webhook.php: transaction start failed: ' . $e->getMessage());
    fitx_xendit_respond(500, ['message' => 'Could not start payment processing.']);
}

$payment = null;
$paymentId = 0;

try {
    $stmt = $conn->prepare(
        "SELECT id, user_id, description, amount, status, plan_id, plan_duration_days "
        . 'FROM payments WHERE reference_number = ? ORDER BY id DESC LIMIT 1 FOR UPDATE'
    );
    if ($stmt) {
        $stmt->bind_param('s', $externalId);
        $stmt->execute();
        $payment = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    }

    if ($payment) {
        $paymentId = (int) $payment['id'];

        if (strtolower((string) $payment['status']) === 'paid') {
            $conn->rollback();
            try {
                $conn->close();
            } catch (Throwable $e) {
                error_log('api_payment_webhook.php: close failed: ' . $e->getMessage());
            }
            fitx_xendit_respond(200, [
                'success' => true,
                'status' => 'already_processed',
                'user_id' => $userId,
                'external_id' => $externalId,
            ]);
        }

        $description = trim((string) ($payment['description'] ?? ''));
        if ($description === '') {
            $description = $planName !== '' ? $planName . ' Membership (Xendit)' : 'Membership payment (Xendit)';
        }

        if ($paidAmount <= 0 && (float) $payment['amount'] > 0) {
            $paidAmount = round((float) $payment['amount'], 2);
        }

        if ($planId <= 0) {
            $planId = (int) ($payment['plan_id'] ?? 0);
        }
        if ($metadataDuration <= 0) {
            $metadataDuration = (int) ($payment['plan_duration_days'] ?? 0);
        }
    } else {
        $description = $planName !== '' ? $planName . ' Membership (Xendit)' : 'Membership payment (Xendit)';
    }

    $durationDays = fitx_xendit_resolve_duration(
        $conn,
        $planId,
        $metadataDuration,
        $planName,
        $description,
        $paidAmount
    );
    if ($durationDays <= 0) {
        $durationDays = 30;
    }

    $stmt = $conn->prepare(
        "SELECT MAX(expires_at) AS current_expiry "
        . "FROM payments WHERE user_id = ? AND status = 'paid'"
    );
    if (!$stmt) {
        throw new RuntimeException('Failed to prepare expiry lookup');
    }
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $expiryRow = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $baseDate = new DateTimeImmutable('today');
    $currentExpiry = $expiryRow['current_expiry'] ?? null;
    if (is_string($currentExpiry) && trim($currentExpiry) !== '') {
        $currentTimestamp = strtotime($currentExpiry);
        if ($currentTimestamp !== false) {
            $currentDate = new DateTimeImmutable(date('Y-m-d', $currentTimestamp));
            if ($currentDate > $baseDate) {
                $baseDate = $currentDate;
            }
        }
    }

    $expiresAt = $baseDate->modify('+' . $durationDays . ' day')->format('Y-m-d');

    if ($paymentId > 0) {
        if ($planId > 0) {
            $update = $conn->prepare(
                "UPDATE payments SET status = 'paid', paid_at = COALESCE(paid_at, NOW()), "
                . 'expires_at = ?, plan_duration_days = ?, plan_id = COALESCE(plan_id, ?) '
                . 'WHERE id = ?'
            );
            if (!$update) {
                throw new RuntimeException('Failed to prepare payment update');
            }
            $update->bind_param('siii', $expiresAt, $durationDays, $planId, $paymentId);
        } else {
            $update = $conn->prepare(
                "UPDATE payments SET status = 'paid', paid_at = COALESCE(paid_at, NOW()), "
                . 'expires_at = ?, plan_duration_days = ? WHERE id = ?'
            );
            if (!$update) {
                throw new RuntimeException('Failed to prepare payment update');
            }
            $update->bind_param('sii', $expiresAt, $durationDays, $paymentId);
        }
        $update->execute();
        $update->close();
    } else {
        if ($paidAmount <= 0) {
            throw new RuntimeException('Paid invoice has no usable amount');
        }

        $stmt = $conn->prepare(
            "INSERT INTO payments "
            . '(user_id, description, amount, status, reference_number, plan_id, plan_duration_days, paid_at, expires_at) '
            . "VALUES (?, ?, ?, 'paid', ?, ?, ?, NOW(), ?)"
        );
        if (!$stmt) {
            throw new RuntimeException('Failed to prepare payment insert');
        }
        $nullablePlanId = $planId > 0 ? $planId : null;
        $stmt->bind_param(
            'isdsiis',
            $userId,
            $description,
            $paidAmount,
            $externalId,
            $nullablePlanId,
            $durationDays,
            $expiresAt
        );
        $stmt->execute();
        $stmt->close();
    }

    $userColumns = fitx_xendit_table_columns($conn, 'users');
    $userUpdates = [];

    if (isset($userColumns['tier'])) {
        $userUpdates['tier'] = 'premium';
    }
    if (isset($userColumns['membership_status'])) {
        $userUpdates['membership_status'] = 'active';
    }

    if ($planName !== '') {
        foreach (['membership_type', 'membership_plan', 'plan'] as $column) {
            if (isset($userColumns[$column])) {
                $userUpdates[$column] = $planName;
            }
        }
    }

    foreach ([
        'membership_start',
        'membership_start_date',
        'membership_starts_at',
        'membership_valid_from',
    ] as $column) {
        if (isset($userColumns[$column])) {
            $userUpdates[$column] = date('Y-m-d');
        }
    }

    foreach ([
        'membership_end',
        'membership_end_date',
        'membership_expires_at',
        'membership_expiry',
        'membership_expiration',
        'membership_valid_until',
    ] as $column) {
        if (isset($userColumns[$column])) {
            $userUpdates[$column] = $expiresAt;
        }
    }

    foreach ($userUpdates as $column => $value) {
        $update = $conn->prepare("UPDATE users SET `$column` = ? WHERE id = ?");
        if (!$update) {
            throw new RuntimeException('Failed to prepare user update for ' . $column);
        }
        $update->bind_param('si', $value, $userId);
        $update->execute();
        $update->close();
    }

    $conn->commit();
} catch (Throwable $e) {
    try {
        $conn->rollback();
    } catch (Throwable $rollbackError) {
        error_log('api_payment_webhook.php: rollback failed: ' . $rollbackError->getMessage());
    }
    error_log('api_payment_webhook.php: payment processing failed: ' . $e->getMessage());
    try {
        $conn->close();
    } catch (Throwable $closeError) {
        error_log('api_payment_webhook.php: close failed: ' . $closeError->getMessage());
    }
    fitx_xendit_respond(500, ['message' => 'Could not record the payment. Please retry.']);
}

try {
    $conn->close();
} catch (Throwable $e) {
    error_log('api_payment_webhook.php: close failed: ' . $e->getMessage());
}

fitx_xendit_respond(200, [
    'success' => true,
    'status' => 'ok',
    'message' => 'Payment recorded and membership activated.',
    'user_id' => $userId,
    'external_id' => $externalId,
    'expires_at' => $expiresAt,
]);
