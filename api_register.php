<?php
header('Content-Type: application/json');
require_once 'config.php';
require_once 'auth.php';

$data = json_decode(file_get_contents('php://input'), true);
if (!is_array($data)) {
    $data = [];
}

$fullName   = $data['full_name'] ?? '';
$email      = $data['email'] ?? '';
$password   = $data['password'] ?? '';
$accessCode = trim($data['access_code'] ?? '');

if (empty($fullName) || empty($email) || empty($password) || empty($accessCode)) {
    echo json_encode(['success' => false, 'message' => 'All fields, including the gym access code, are required']);
    exit;
}

if (strlen($password) < 8) {
    echo json_encode(['success' => false, 'message' => 'Password must be at least 8 characters']);
    exit;
}

$conn->begin_transaction();

try {
    // 0. Lock the access code and verify it exists and is still active (not yet used)
    $codeStmt = $conn->prepare("SELECT id, status FROM access_codes WHERE code = ? FOR UPDATE");
    $codeStmt->bind_param("s", $accessCode);
    $codeStmt->execute();
    $codeResult = $codeStmt->get_result();
    $codeRow = $codeResult->fetch_assoc();
    $codeStmt->close();

    if (!$codeRow) {
        $conn->rollback();
        echo json_encode(['success' => false, 'message' => 'Invalid access code. Please check with FitX staff.']);
        $conn->close();
        exit;
    }

    if ($codeRow['status'] !== 'active') {
        $conn->rollback();
        echo json_encode(['success' => false, 'message' => 'This access code has already been used. Please request a new one from FitX staff.']);
        $conn->close();
        exit;
    }

    $accessCodeId = (int)$codeRow['id'];

    // 1. Check if the email is already registered
    $checkStmt = $conn->prepare("SELECT id FROM users WHERE email = ?");
    $checkStmt->bind_param("s", $email);
    $checkStmt->execute();
    $checkResult = $checkStmt->get_result();

    if ($checkResult->num_rows > 0) {
        $checkStmt->close();
        $conn->rollback();
        echo json_encode(['success' => false, 'message' => 'Email is already registered']);
        $conn->close();
        exit;
    }
    $checkStmt->close();

    // 2. Hash the password for secure storage
    $hashedPassword = password_hash($password, PASSWORD_BCRYPT);

    // 3. Insert the new user
    $stmt = $conn->prepare("INSERT INTO users (full_name, email, password, role, tier) VALUES (?, ?, ?, 'member', 'basic')");
    $stmt->bind_param("sss", $fullName, $email, $hashedPassword);
    $stmt->execute();
    $newUserId = (int)$conn->insert_id;
    $stmt->close();

    // 4. Mark the access code as used only if it is still active, tied to this new user
    $markUsed = $conn->prepare("UPDATE access_codes SET status = 'used', used_at = NOW(), used_by_user_id = ? WHERE id = ? AND status = 'active'");
    $markUsed->bind_param("ii", $newUserId, $accessCodeId);
    $markUsed->execute();

    if ($markUsed->affected_rows !== 1) {
        $markUsed->close();
        $conn->rollback();
        echo json_encode(['success' => false, 'message' => 'Invalid or already used access code']);
        $conn->close();
        exit;
    }
    $markUsed->close();

    $conn->commit();
} catch (Throwable $e) {
    try {
        $conn->rollback();
    } catch (Throwable $e2) {
        // Ignore rollback failure
    }
    error_log('API registration failed: ' . $e->getMessage());
    echo json_encode(['success' => false, 'message' => 'Failed to create account']);
    $conn->close();
    exit;
}

// 5. Fetch the newly created user so the app can log them in immediately
$userStmt = $conn->prepare("SELECT id, full_name, email, role FROM users WHERE id = ?");
$userStmt->bind_param("i", $newUserId);
$userStmt->execute();
$newUser = $userStmt->get_result()->fetch_assoc();
$userStmt->close();

echo json_encode(['success' => true, 'message' => 'Account created successfully', 'token' => auth_issue_token($conn, $newUserId, (string) $newUser['role']), 'user' => $newUser]);

$conn->close();
