<?php
header('Content-Type: application/json');
require_once 'config.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'admin') {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

// A second tap closes the visit, but only after this many minutes inside.
const MIN_STAY_MINUTES = 60;

// Auto check-out for forgotten visits (needs visit_helpers.php; skipped safely if missing)
if (file_exists(__DIR__ . '/visit_helpers.php')) {
    try {
        require_once __DIR__ . '/visit_helpers.php';
        auto_close_stale_visits($conn);
    } catch (Throwable $e) { /* never block a tap because of cleanup */ }
}

$data = json_decode(file_get_contents('php://input'), true);
$card_id = trim($data['rfid_card_id'] ?? '');

if ($card_id === '') {
    echo json_encode(['success' => false, 'message' => 'No card scanned']);
    exit;
}

// 1. Who owns this card?
$stmt = $conn->prepare("SELECT id, full_name FROM users WHERE rfid_card_id = ?");
$stmt->bind_param("s", $card_id);
$stmt->execute();
$user = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$user) {
    echo json_encode(['success' => false, 'message' => 'Card not recognized', 'status' => 'unknown_card']);
    exit;
}

// 2. Is the membership valid right now?
$payStmt = $conn->prepare("SELECT expires_at FROM payments WHERE user_id = ? AND status = 'paid' AND expires_at >= NOW() ORDER BY expires_at DESC LIMIT 1");
$payStmt->bind_param("i", $user['id']);
$payStmt->execute();
$membership = $payStmt->get_result()->fetch_assoc();
$payStmt->close();

// 3. Is this member already inside (an open check-in)?
$openStmt = $conn->prepare("
    SELECT id, checked_in_at, TIMESTAMPDIFF(MINUTE, checked_in_at, NOW()) AS minutes_inside
    FROM access_logs
    WHERE user_id = ? AND access_granted = 1 AND checked_out_at IS NULL
    ORDER BY checked_in_at DESC LIMIT 1
");
$openStmt->bind_param("i", $user['id']);
$openStmt->execute();
$open = $openStmt->get_result()->fetch_assoc();
$openStmt->close();

if ($open) {
    // Membership expired while inside: close the visit and show EXPIRED, never "goodbye".
    if (!$membership) {
        $close = $conn->prepare("UPDATE access_logs SET checked_out_at = NOW() WHERE user_id = ? AND access_granted = 1 AND checked_out_at IS NULL");
        $close->bind_param("i", $user['id']);
        $close->execute();
        $close->close();
        echo json_encode([
            'success' => true,
            'status'  => 'denied',
            'name'    => $user['full_name'],
            'message' => $user['full_name'] . ' — membership expired',
        ]);
        $conn->close();
        exit;
    }

    $mins = (int)$open['minutes_inside'];

    // Too soon to check out: show a countdown, write nothing.
    if ($mins < MIN_STAY_MINUTES) {
        $left = MIN_STAY_MINUTES - $mins;
        echo json_encode([
            'success' => true,
            'status'  => 'too_early',
            'name'    => $user['full_name'],
            'message' => 'Already checked in. You can check out in ' . $left . ' min.',
        ]);
        $conn->close();
        exit;
    }

    // Check out (close every open row for this member).
    $close = $conn->prepare("UPDATE access_logs SET checked_out_at = NOW() WHERE user_id = ? AND access_granted = 1 AND checked_out_at IS NULL");
    $close->bind_param("i", $user['id']);
    $close->execute();
    $close->close();

    $h = intdiv($mins, 60); $m = $mins % 60;
    $stayed = $h > 0 ? "{$h}h {$m}m" : "{$m}m";
    echo json_encode([
        'success' => true,
        'status'  => 'checked_out',
        'name'    => $user['full_name'],
        'message' => 'Checked out. You stayed ' . $stayed . '. See you next time!',
    ]);
    $conn->close();
    exit;
}

// 4. Not inside yet: normal check-in (granted or denied).
$granted = $membership ? 1 : 0;

$logStmt = $conn->prepare("INSERT INTO access_logs (user_id, method, access_granted) VALUES (?, 'rfid', ?)");
$logStmt->bind_param("ii", $user['id'], $granted);
$logStmt->execute();
$logStmt->close();

if ($granted) {
    echo json_encode([
        'success'    => true,
        'status'     => 'granted',
        'name'       => $user['full_name'],
        'message'    => 'Welcome, ' . $user['full_name'] . '!',
        'expires_at' => $membership['expires_at'],
    ]);
} else {
    echo json_encode([
        'success' => true,
        'status'  => 'denied',
        'name'    => $user['full_name'],
        'message' => $user['full_name'] . ' — membership expired',
    ]);
}

$conn->close();