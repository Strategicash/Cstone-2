<?php
// Log errors server-side, but never render them in HTTP responses.
ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);
ini_set('log_errors', 1);
error_reporting(E_ALL);

session_start();

// Requests made by assets/js/live_polling.js are read-only refreshes. They must
// never trigger schema changes or write-side effects on the server.
if (!defined('FITX_LIVE_POLL')) {
    $__fitx_is_live_poll = isset($_SERVER['HTTP_X_FITX_LIVE_POLL']) && $_SERVER['HTTP_X_FITX_LIVE_POLL'] === '1';
    define('FITX_LIVE_POLL', $__fitx_is_live_poll);
}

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

// One-time: message read tracking (for unread notifications).
// Live polling requests are strictly read-only, so they skip legacy patches.
if (!FITX_LIVE_POLL) {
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
}

// Load the lightweight live-polling helper on every HTML view (not on JSON
// API endpoints, CLI runs, or the polling fetches themselves).
if (!FITX_LIVE_POLL && PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_NAME'])) {
    $__fitx_script = str_replace('\\', '/', (string) $_SERVER['SCRIPT_NAME']);
    $__fitx_is_api = preg_match('~(^|/)api_[^/]+\.php$~i', $__fitx_script)
        || stripos($__fitx_script, '/fitx_mobile/backend/api/') !== false;

    if (!$__fitx_is_api) {
        $__fitx_root = str_replace('\\', '/', (string) realpath(__DIR__));
        $__fitx_file = isset($_SERVER['SCRIPT_FILENAME'])
            ? str_replace('\\', '/', (string) realpath($_SERVER['SCRIPT_FILENAME']))
            : '';
        $__fitx_src = '';

        if ($__fitx_root !== '' && $__fitx_file !== '' && strpos($__fitx_file, $__fitx_root) === 0) {
            $__fitx_rel = substr($__fitx_file, strlen($__fitx_root));
            $__fitx_dir = str_replace('\\', '/', dirname($__fitx_rel));
            $__fitx_parts = array_values(array_filter(explode('/', trim($__fitx_dir, '/')), 'strlen'));
            $__fitx_depth = ($__fitx_dir === '.' || $__fitx_dir === '/') ? 0 : count($__fitx_parts);
            $__fitx_src = str_repeat('../', $__fitx_depth) . 'assets/js/live_polling.js';
        }

        if ($__fitx_src !== '') {
            $__fitx_ver = @filemtime(__DIR__ . '/assets/js/live_polling.js');
            if (!$__fitx_ver) {
                $__fitx_ver = '1';
            }
            $__fitx_tag = '<script src="'
                . htmlspecialchars($__fitx_src . '?v=' . $__fitx_ver, ENT_QUOTES, 'UTF-8')
                . '" defer></script>';

            ob_start(function ($buffer) use ($__fitx_tag) {
                if (stripos($buffer, '</body>') === false || stripos($buffer, '<html') === false) {
                    return $buffer;
                }
                foreach (headers_list() as $header) {
                    if (stripos($header, 'content-type:') === 0 && stripos($header, 'text/html') === false) {
                        return $buffer;
                    }
                }
                return preg_replace('~</body>~i', $__fitx_tag . '</body>', $buffer, 1);
            });
        }
    }
}
?>