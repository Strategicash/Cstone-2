<?php
// Log errors server-side, but never render them in HTTP responses.
ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);
ini_set('log_errors', 1);
error_reporting(E_ALL);

session_start();

// 1. Set Philippine Timezone para sa PHP functions
date_default_timezone_set('Asia/Manila');

// Check kung local ba o live server sa Hostinger
$__isLocal = (PHP_OS_FAMILY === 'Windows') || (stripos(__DIR__, 'xampp') !== false);

if ($__isLocal) {
    // ---- LOCAL XAMPP ----
    $conn = new mysqli('localhost', 'root', '', 'red iron');
} else {
    // ---- HOSTINGER LIVE SERVER ----
    $conn = new mysqli('localhost', 'u441471371_admin', 'Herrickseli03', 'u441471371_rediron');
}

if ($conn->connect_error) {
    error_log('Database connection failed: ' . $conn->connect_error);
    http_response_code(500);
    exit('Service temporarily unavailable.');
}

// 2. Set MySQL Timezone to Philippine Time (GMT+8) para sa NOW() at timestamps
$conn->query("SET time_zone = '+08:00'");

// ==========================================
// XENDIT API CONFIGURATION
// ==========================================
define('XENDIT_SECRET_KEY', 'xnd_development_hVmcj1coaJuZdgV4Arw8XifID7R408nVEOY447RcieFeJ80h9j638AXnvfUA4D7');

// Webhook verification token. Set the same value in the Xendit dashboard, or
// define XENDIT_CALLBACK_TOKEN in the server environment. When it is empty,
// api_payment_webhook.php rejects every callback with HTTP 403.
// define('XENDIT_CALLBACK_TOKEN', 'replace-with-a-strong-random-token');

// One-time: message read tracking (for unread notifications)
$__t = @$conn->query("SHOW TABLES LIKE 'messages'");
if ($__t && $__t->num_rows > 0) {
    $__t->close();
    $__c = $conn->query("SHOW COLUMNS FROM messages LIKE 'read_at'");
    if ($__c && $__c->num_rows === 0) {
        $conn->query("ALTER TABLE messages ADD COLUMN read_at TIMESTAMP NULL DEFAULT NULL");
        $conn->query("UPDATE messages SET read_at = sent_at WHERE read_at IS NULL");
    }
    if ($__c) {
        $__c->close();
    }
} elseif ($__t) {
    $__t->close();
}
?>