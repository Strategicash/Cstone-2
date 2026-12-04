<?php

/**
 * Role-based access control for the staff panel.
 *
 * Admins always have full access. Staff accounts only see the modules the
 * administrator has switched on in the Staff Permissions tab. Permission
 * values live in the existing gym_settings table.
 */

require_once __DIR__ . '/../membership_helpers.php';

function staff_permission_defaults(): array
{
    return [
        'staff_allow_payments' => '0',
        'staff_allow_members'  => '1',
        'staff_allow_checkins' => '1',
        'staff_allow_workouts' => '1',
        'staff_allow_messages' => '1',
        'staff_allow_reports'  => '0',
        'staff_allow_settings' => '0',
    ];
}

function staff_permission_modules(): array
{
    return [
        'payments' => 'staff_allow_payments',
        'members'  => 'staff_allow_members',
        'checkins' => 'staff_allow_checkins',
        'workouts' => 'staff_allow_workouts',
        'messages' => 'staff_allow_messages',
        'reports'  => 'staff_allow_reports',
        'settings' => 'staff_allow_settings',
    ];
}

function staff_permission_labels(): array
{
    return [
        'payments' => [
            'label' => 'Payments & Billing',
            'desc'  => 'Payment records, approvals, billing screens, and the pending-payments card.',
        ],
        'reports' => [
            'label' => 'Financial Reports',
            'desc'  => 'Revenue summaries and the analytics dashboard.',
        ],
        'members' => [
            'label' => 'Member Management',
            'desc'  => 'Member list, member profiles, and the members dashboard table.',
        ],
        'checkins' => [
            'label' => 'Check-ins & Access',
            'desc'  => 'Check-in kiosk, access codes, RFID enrollment, and live check-in widgets.',
        ],
        'workouts' => [
            'label' => 'Workouts',
            'desc'  => 'Workout-related staff modules.',
        ],
        'messages' => [
            'label' => 'Messages',
            'desc'  => 'Member and coach messaging modules.',
        ],
        'settings' => [
            'label' => 'Gym & System Settings',
            'desc'  => 'Basic gym information and website settings. Financial, bank, GCash, pricing, and staff-permission fields stay admin-only.',
        ],
    ];
}

function staff_is_admin(): bool
{
    return ($_SESSION['role'] ?? '') === 'admin';
}

function staff_is_staff(): bool
{
    return ($_SESSION['role'] ?? '') === 'staff';
}

/**
 * Create the staff role and seed the permission defaults without overwriting
 * values the administrator has already saved.
 */
function staff_ensure_schema(mysqli $conn): void
{
    if (defined('FITX_LIVE_POLL') && FITX_LIVE_POLL) {
        return;
    }
    static $ensured = false;
    if ($ensured) {
        return;
    }
    $ensured = true;

    $conn->query("CREATE TABLE IF NOT EXISTS gym_settings (
        id INT AUTO_INCREMENT PRIMARY KEY,
        skey VARCHAR(100) NOT NULL UNIQUE,
        sval TEXT DEFAULT NULL,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $column = $conn->query("SHOW COLUMNS FROM users LIKE 'role'");
    if ($column && ($row = $column->fetch_assoc())) {
        $type = strtolower((string) ($row['Type'] ?? ''));
        if (strpos($type, "'staff'") === false) {
            $conn->query("ALTER TABLE users MODIFY COLUMN role ENUM('member','coach','admin','staff') NULL DEFAULT 'member'");
        }
    }
    if ($column) {
        $column->close();
    }

    $stmt = $conn->prepare("INSERT IGNORE INTO gym_settings (skey, sval) VALUES (?, ?)");
    if (!$stmt) {
        return;
    }
    foreach (staff_permission_defaults() as $key => $value) {
        $stmt->bind_param("ss", $key, $value);
        $stmt->execute();
    }
    $stmt->close();
}

function staff_permission_value(mysqli $conn, string $module): bool
{
    $modules = staff_permission_modules();
    if (!isset($modules[$module])) {
        return false;
    }

    $defaults = staff_permission_defaults();
    $key = $modules[$module];
    $value = membership_get_setting($conn, $key, $defaults[$key] ?? '0');

    return $value === '1';
}

function staff_can_access(string $module, ?mysqli $conn = null): bool
{
    if (staff_is_admin()) {
        return true;
    }
    if (!staff_is_staff()) {
        return false;
    }
    if ($conn === null) {
        $conn = $GLOBALS['conn'] ?? null;
    }
    if (!($conn instanceof mysqli)) {
        return false;
    }

    return staff_permission_value($conn, $module);
}

function staff_require_access(string $module): void
{
    if (staff_can_access($module)) {
        return;
    }

    header('Location: admin.php?restricted=' . urlencode($module));
    exit;
}

function staff_role_label(): string
{
    return staff_is_admin() ? 'Administrator' : 'Staff';
}
