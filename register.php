<?php
require_once 'config.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: register_page.php');
    exit;
}

$full_name        = trim($_POST['full_name'] ?? '');
$email            = trim($_POST['email'] ?? '');
$fitness_level    = trim($_POST['fitness_level'] ?? '');
$password         = trim($_POST['password'] ?? '');
$confirm_password = trim($_POST['confirm_password'] ?? '');
$access_code      = trim($_POST['access_code'] ?? '');

unset($_POST['role'], $_POST['is_admin'], $_POST['tier'], $_POST['user_type'], $_POST['selected_tier'], $_POST['payment_method']);

$ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';

$throttle_available = false;
$table_check = $conn->query("SHOW TABLES LIKE 'login_attempts'");
if ($table_check) {
    $throttle_available = $table_check->num_rows > 0;
    $table_check->close();
}

function registration_fail($message, $full_name, $email, $fitness_level) {
    $params = [
        'error'         => $message,
        'full_name'     => $full_name,
        'email'         => $email,
        'fitness_level' => $fitness_level,
    ];
    header('Location: register_page.php?' . http_build_query($params));
    exit;
}

function record_failed_code_attempt($conn, $ip, $throttle_available) {
    if (!$throttle_available) {
        return;
    }
    $ins = $conn->prepare("INSERT INTO login_attempts (ip, attempted_at) VALUES (?, NOW())");
    if ($ins) {
        $ins->bind_param("s", $ip);
        $ins->execute();
        $ins->close();
    }
}

// ── Validation ────────────────────────────────────────────────────────────────
if ($full_name === '' || $email === '' || $password === '' || $confirm_password === '' || $access_code === '') {
    registration_fail('Please fill in all required fields', $full_name, $email, $fitness_level);
}

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    registration_fail('Invalid email address', $full_name, $email, $fitness_level);
}

if ($password !== $confirm_password) {
    registration_fail('Passwords do not match', $full_name, $email, $fitness_level);
}

if (strlen($password) < 8) {
    registration_fail('Password must be at least 8 characters', $full_name, $email, $fitness_level);
}

// ── Throttle failed access-code attempts per IP ───────────────────────────────
if ($throttle_available) {
    $stmt = $conn->prepare("SELECT COUNT(*) AS c FROM login_attempts WHERE ip = ? AND attempted_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)");
    $stmt->bind_param("s", $ip);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if ($row && (int)$row['c'] >= 5) {
        registration_fail('Too many failed attempts. Please try again in 15 minutes.', $full_name, $email, $fitness_level);
    }
}

// ── Validate fitness level against the values the column actually allows ──────
$allowed_levels = [];
$default_level  = 'beginner';

$colRes = $conn->query("SHOW COLUMNS FROM users LIKE 'fitness_level'");
if ($colRes && ($col = $colRes->fetch_assoc())) {
    if (preg_match('/^enum\((.*)\)$/i', $col['Type'], $m)) {
        preg_match_all("/'((?:[^'\\\\]|\\\\.)*)'/", $m[1], $vals);
        foreach ($vals[1] as $v) {
            $allowed_levels[] = str_replace(["\\\\", "\\'"], ["\\", "'"], $v);
        }
    }
    if ($col['Default'] !== null) {
        $default_level = $col['Default'];
    }
}

if ($allowed_levels) {
    if (!in_array($fitness_level, $allowed_levels, true)) {
        $fitness_level = $default_level;
    }
} elseif ($fitness_level === '') {
    $fitness_level = $default_level;
}

// ── Create the account and consume the access code atomically ─────────────────
$conn->begin_transaction();

try {
    // 1. Lock and verify the access code
    $codeStmt = $conn->prepare("SELECT id, status FROM access_codes WHERE code = ? FOR UPDATE");
    $codeStmt->bind_param("s", $access_code);
    $codeStmt->execute();
    $codeRow = $codeStmt->get_result()->fetch_assoc();
    $codeStmt->close();

    if (!$codeRow || $codeRow['status'] !== 'active') {
        $conn->rollback();
        record_failed_code_attempt($conn, $ip, $throttle_available);
        registration_fail('Invalid or already used access code', $full_name, $email, $fitness_level);
    }

    $access_code_id = (int)$codeRow['id'];

    // 2. Check if the email is already registered
    $checkStmt = $conn->prepare("SELECT id FROM users WHERE email = ?");
    $checkStmt->bind_param("s", $email);
    $checkStmt->execute();
    $checkResult = $checkStmt->get_result();

    if ($checkResult->num_rows > 0) {
        $checkStmt->close();
        $conn->rollback();
        registration_fail('Email is already registered', $full_name, $email, $fitness_level);
    }
    $checkStmt->close();

    // 3. Insert the new member with the forced basic tier
    $hashed_password = password_hash($password, PASSWORD_BCRYPT);

    $stmt = $conn->prepare("
        INSERT INTO users
        (full_name, email, password, role, fitness_level, tier)
        VALUES (?, ?, ?, 'member', ?, 'basic')
    ");
    $stmt->bind_param("ssss", $full_name, $email, $hashed_password, $fitness_level);
    $stmt->execute();
    $new_user_id = (int)$conn->insert_id;
    $stmt->close();

    // 4. Consume the code only if it is still active, tied to the new user
    $markUsed = $conn->prepare("UPDATE access_codes SET status = 'used', used_at = NOW(), used_by_user_id = ? WHERE id = ? AND status = 'active'");
    $markUsed->bind_param("ii", $new_user_id, $access_code_id);
    $markUsed->execute();

    if ($markUsed->affected_rows !== 1) {
        $markUsed->close();
        $conn->rollback();
        record_failed_code_attempt($conn, $ip, $throttle_available);
        registration_fail('Invalid or already used access code', $full_name, $email, $fitness_level);
    }
    $markUsed->close();

    $conn->commit();
} catch (Throwable $e) {
    try {
        $conn->rollback();
    } catch (Throwable $e2) {
        // Ignore rollback failure
    }
    error_log('Registration failed: ' . $e->getMessage());
    registration_fail('Unable to create your account. Please try again.', $full_name, $email, $fitness_level);
}

header('Location: register_page.php?registered=1');
exit;
?>
