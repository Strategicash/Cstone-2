<?php
require_once __DIR__ . '/rbac.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// 🚫 Haharangin ang browser na i-cache ang admin pages (Ayos sa Back Button issue)
header("Cache-Control: no-cache, no-store, must-revalidate"); // HTTP 1.1
header("Pragma: no-cache"); // HTTP 1.0
header("Expires: 0"); // Proxies

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

// Recovery for older sessions created before the role was stored in session.
if (empty($_SESSION['role']) && isset($GLOBALS['conn']) && $GLOBALS['conn'] instanceof mysqli) {
    $stmt = $GLOBALS['conn']->prepare("SELECT role FROM users WHERE id = ? LIMIT 1");
    if ($stmt) {
        $uid = (int) $_SESSION['user_id'];
        $stmt->bind_param("i", $uid);
        $stmt->execute();
        $stmt->bind_result($session_role);
        if ($stmt->fetch() && in_array($session_role, ['admin', 'staff'], true)) {
            $_SESSION['role'] = $session_role;
        }
        $stmt->close();
    }
}

if (!in_array($_SESSION['role'] ?? '', ['admin', 'staff'], true)) {
    header('Location: login.php');
    exit;
}
