<?php
header('Content-Type: application/json');
require_once 'config.php';
require_once 'auth.php';

// Google Sign-In exchange: Flutter sends the Google ID token returned by the
// Google SDK. The token MUST be verified with Google before we trust its
// email or mint a bearer token. Existing users get a token; unknown users must
// supply a valid gym access code, which creates a Google-only account.
$raw = file_get_contents('php://input');
$data = json_decode($raw, true);
if (!is_array($data)) {
    $data = $_POST;
}

function google_allowed_client_ids(): array
{
    $ids = [];

    if (defined('GOOGLE_OAUTH_CLIENT_IDS')) {
        $configured = constant('GOOGLE_OAUTH_CLIENT_IDS');
        if (is_array($configured)) {
            $ids = $configured;
        } elseif (is_string($configured)) {
            $ids = explode(',', $configured);
        }
    }

    if (defined('GOOGLE_OAUTH_CLIENT_ID')) {
        $ids[] = constant('GOOGLE_OAUTH_CLIENT_ID');
    }

    // Fallback: the Android serverClientId configured in the Flutter app.
    $ids[] = '34344699875-uha53979akadbaaufru02d9dq0mga6s7.apps.googleusercontent.com';

    $clean = [];
    foreach ($ids as $id) {
        $id = trim((string) $id);
        if ($id !== '') {
            $clean[] = $id;
        }
    }

    return array_values(array_unique($clean));
}

/**
 * Verify a Google OpenID Connect ID token with Google and return its claims.
 * Returns null when the token is missing, expired, invalid, or not issued for
 * one of our OAuth client IDs.
 */
function verify_google_id_token(string $idToken): ?array
{
    $url = 'https://oauth2.googleapis.com/tokeninfo?id_token=' . rawurlencode($idToken);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
    ]);
    $response = curl_exec($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);

    if ($response === false || $httpCode !== 200) {
        error_log('Google ID token verification failed: HTTP ' . $httpCode . ' ' . $curlError);
        return null;
    }

    $claims = json_decode($response, true);
    if (!is_array($claims)) {
        return null;
    }

    $audience = $claims['aud'] ?? '';
    if (!is_string($audience) || !in_array($audience, google_allowed_client_ids(), true)) {
        error_log('Google ID token audience mismatch: ' . (is_string($audience) ? $audience : json_encode($audience)));
        return null;
    }

    $issuer = (string) ($claims['iss'] ?? '');
    if ($issuer !== 'accounts.google.com' && $issuer !== 'https://accounts.google.com') {
        error_log('Google ID token issuer mismatch: ' . $issuer);
        return null;
    }

    $emailVerified = $claims['email_verified'] ?? false;
    if (!($emailVerified === true || $emailVerified === 'true' || $emailVerified === 1 || $emailVerified === '1')) {
        return null;
    }

    if ((int) ($claims['exp'] ?? 0) <= time()) {
        return null;
    }

    $verifiedEmail = trim((string) ($claims['email'] ?? ''));
    if ($verifiedEmail === '' || !filter_var($verifiedEmail, FILTER_VALIDATE_EMAIL)) {
        return null;
    }

    return $claims;
}

$idToken = trim((string) ($data['id_token'] ?? $data['idToken'] ?? $data['credential'] ?? ''));
$accessCode = trim($data['access_code'] ?? '');
$clientPhotoUrl = trim($data['photo_url'] ?? '');

if ($idToken === '') {
    http_response_code(401);
    echo json_encode([
        'success' => false,
        'message' => 'A Google ID token is required. Please sign in with Google again.',
    ]);
    exit;
}

$claims = verify_google_id_token($idToken);
if ($claims === null) {
    http_response_code(401);
    echo json_encode([
        'success' => false,
        'message' => 'Google sign-in could not be verified. Please try again.',
    ]);
    exit;
}

$email = strtolower(trim((string) $claims['email']));
$fullName = trim((string) ($claims['name'] ?? ''));
$photoUrl = trim((string) ($claims['picture'] ?? ''));
if ($photoUrl === '') {
    $photoUrl = $clientPhotoUrl;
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

    // Admin accounts must use the staff portal (same rule as api_login.php),
    // so a Google login can never mint an admin bearer token.
    if (($user['role'] ?? '') === 'admin') {
        $stmt->close();
        http_response_code(403);
        echo json_encode([
            'success' => false,
            'message' => 'Admin accounts must sign in through the staff portal.',
        ]);
        $conn->close();
        exit;
    }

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
    $token = auth_issue_token($conn, (int) $user['id'], (string) $user['role']);
    echo json_encode(['success' => true, 'token' => $token, 'user' => $user, 'is_new' => false]);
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
        if (($user['role'] ?? '') === 'admin') {
            http_response_code(403);
            echo json_encode([
                'success' => false,
                'message' => 'Admin accounts must sign in through the staff portal.',
            ]);
            $conn->close();
            exit;
        }
        attachMembership($conn, $user);
        $token = auth_issue_token($conn, (int) $user['id'], (string) $user['role']);
        echo json_encode(['success' => true, 'token' => $token, 'user' => $user, 'is_new' => false]);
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

$token = auth_issue_token($conn, (int) $user['id'], (string) $user['role']);
echo json_encode(['success' => true, 'token' => $token, 'user' => $user, 'is_new' => true]);

$conn->close();
