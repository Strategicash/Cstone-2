<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// 🚫 Haharangin ang browser na i-cache ang admin pages (Ayos sa Back Button issue)
header("Cache-Control: no-cache, no-store, must-revalidate"); // HTTP 1.1
header("Pragma: no-cache"); // HTTP 1.0
header("Expires: 0"); // Proxies

// Check kung naka-login at kung ang role ay admin
if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'admin') {
    header('Location: login.php');
    exit;
}
?>