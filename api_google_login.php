<?php
header('Content-Type: application/json');
require_once 'config.php';

// Google Sign-In exchange: Flutter sends the verified Google email + name.
// Existing users get a session. Unknown users must supply a valid gym access
// code, which creates a Google-only account without a password.
$raw = file_get_contents('php://input');
$data = json_decode($raw, true);
if (!is_array($data)) {
    $data = $_POST;
}

$email = trim($data['email'] ?? '');
$fullName = trim($data['full_name'] ?? $data['name'] ?? $data['display_name'] ?? '');
$accessCode = trim($data['access_code'] ?? '');
$photoUrl = trim($data['photo_url'] ?? '');

if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    echo json_encode(['success' => false, 'message' => 'Valid email required']);
    exit;
}

if ($fullName === '') {
    $atPos = strpos($email, '@');
    $fullName = ($atPos !== false && $atPos > 0) ? substr($email, 0, $atPos) : $email;
}

// 1. Existing user? Return the canonical row (id = backend user_id).
$stmt = $conn->prepare("SELECT id, full_name, email, role, photo_url FROM users WHERE email = ?");
$stmt->bind_param("s", $email);
$stmt->execute();
$result = $stmt->get_result();

function attachMembership($conn, &$user) {
    $payStmt = $conn->prepare("SELECT expires_at FROM payments WHERE user_id = ? AND status = 'paid' ORDER BY expires_at DESC LIMIT 1");
    $payStmt->bind_param("i", $user['id']);
    $payStmt->execute();
    $payRow = $payStmt->get_result()->fetch_assoc();
    $payStmt->close();

    if ($payRow && $payRow['expires_at']) {
        $user['expires_at'] = $payRow['expires_at'];
        $today = new DateTime();
        $expiry = new DateTime($payRow['expires_at']);
        $diff = $today->diff($expiry);
        $daysUntil = (int)$diff->format('%r%a');
        $user['days_until_payment'] = $daysUntil;
        $user['membership_status'] = $daysUntil < 0 ? 'Expired' : 'Active';
    }
}

if ($result->num_rows > 0) {
    $user = $result->fetch_assoc();

    // Fill in a missing profile photo from Google without clobbering an
    // uploaded custom photo.
    if ($photoUrl !== '' && empty($user['photo_url'])) {
        $photoStmt = $conn->prepare("UPDATE users SET photo_url = ? WHERE id = ?");
        $photoStmt->bind_param("si", $photoUrl, $user['id']);
        $photoStmt->execute();
        $photoStmt->close();
        $user['photo_url'] = $photoUrl;
    }

    attachMembership($conn, $user);
    echo json_encode(['success' => true, 'user' => $user, 'is_new' => false]);
    $stmt->close();
    $conn->close();
    exit;
}
$stmt->close();

// 2. Unknown Google account without an access code: force first-time signup.
if ($accessCode === '') {
    http_response_code(403);
    echo json_encode([
        'success' => false,
        'requires_registration' => true,
        'message' => 'Account not registered. Please register using a valid access code.',
    ]);
    $conn->close();
    exit;
}

// 3. Unknown Google account with an access code: verify and create the
// Google-only account atomically, consuming the code exactly once.
$conn->begin_transaction();
$newUserId = 0;

try {
    $codeStmt = $conn->prepare("SELECT id, status FROM access_codes WHERE code = ? FOR UPDATE");
    $codeStmt->bind_param("s", $accessCode);
    $codeStmt->execute();
    $codeRow = $codeStmt->get_result()->fetch_assoc();
    $codeStmt->close();

    if (!$codeRow) {
        $conn->rollback();
        http_response_code(422);
        echo json_encode([
            'success' => false,
            'requires_registration' => true,
            'message' => 'Invalid access code. Please check with FitX staff.',
        ]);
        $conn->close();
        exit;
    }

    if ($codeRow['status'] !== 'active') {
        $conn->rollback();
        http_response_code(422);
        echo json_encode([
            'success' => false,
            'requires_registration' => true,
            'message' => 'This access code has already been used. Please request a new one from FitX staff.',
        ]);
        $conn->close();
        exit;
    }

    $accessCodeId = (int)$codeRow['id'];

    // Re-check inside the transaction in case another request registered the
    // same email or consumed the code while this request was in flight.
    $checkStmt = $conn->prepare("SELECT id, full_name, email, role, photo_url FROM users WHERE email = ?");
    $checkStmt->bind_param("s", $email);
    $checkStmt->execute();
    $checkResult = $checkStmt->get_result();

    if ($checkResult->num_rows > 0) {
        $user = $checkResult->fetch_assoc();
        $checkStmt->close();
        $conn->rollback();
        attachMembership($conn, $user);
        echo json_encode(['success' => true, 'user' => $user, 'is_new' => false]);
        $conn->close();
        exit;
    }
    $checkStmt->close();

    $randomPassword = password_hash(bin2hex(random_bytes(16)), PASSWORD_BCRYPT);
    $photoValue = $photoUrl !== '' ? $photoUrl : null;

    $insert = $conn->prepare("INSERT INTO users (full_name, email, password, role, tier, photo_url) VALUES (?, ?, ?, 'member', 'basic', ?)");
    $insert->bind_param("ssss", $fullName, $email, $randomPassword, $photoValue);
    $insert->execute();
    $newUserId = (int)$conn->insert_id;
    $insert->close();

    $markUsed = $conn->prepare("UPDATE access_codes SET status = 'used', used_at = NOW(), used_by_user_id = ? WHERE id = ? AND status = 'active'");
    $markUsed->bind_param("ii", $newUserId, $accessCodeId);
    $markUsed->execute();

    if ($markUsed->affected_rows !== 1) {
        $markUsed->close();
        throw new RuntimeException('Access code could not be consumed');
    }
    $markUsed->close();

    $conn->commit();
} catch (Throwable $e) {
    try {
        $conn->rollback();
    } catch (Throwable $e2) {
        // Ignore rollback failure
    }
    error_log('API Google registration failed: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Failed to create account. Please try again.',
    ]);
    $conn->close();
    exit;
}

$userStmt = $conn->prepare("SELECT id, full_name, email, role, photo_url FROM users WHERE id = ?");
$userStmt->bind_param("i", $newUserId);
$userStmt->execute();
$user = $userStmt->get_result()->fetch_assoc();
$userStmt->close();
attachMembership($conn, $user);

echo json_encode(['success' => true, 'user' => $user, 'is_new' => true]);

$conn->close();
