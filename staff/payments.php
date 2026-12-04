<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../membership_helpers.php';
require_once __DIR__ . '/guard.php';
staff_require_access('payments');
$admin_name = $_SESSION['full_name'] ?? 'Admin';
$can_members = staff_can_access('members');
$can_checkins = staff_can_access('checkins');
$can_reports = staff_can_access('reports');
$can_settings = staff_can_access('settings');

ensure_membership_schema($conn);

// CSRF token for the manual walk-in payment form.
if (empty($_SESSION['csrf'])) { $_SESSION['csrf'] = bin2hex(random_bytes(32)); }

$payments_flash = null;
if (!empty($_SESSION['payments_flash'])) {
    $payments_flash = $_SESSION['payments_flash'];
    unset($_SESSION['payments_flash']);
}
$manual_open = $payments_flash && ($payments_flash['type'] ?? '') === 'error';

// ---- Record a walk-in payment (approved immediately) -----------------------
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['record_walkin_payment'])) {
    if (!hash_equals($_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) {
        http_response_code(403); exit('Invalid request.');
    }

    $user_id = (int)($_POST['user_id'] ?? 0);
    $plan_key = trim((string)($_POST['plan_key'] ?? ''));
    $payment_method = trim((string)($_POST['payment_method'] ?? 'Cash'));
    $allowed_methods = ['Cash', 'GCash', 'Bank Transfer', 'Maya', 'Other'];
    if (!in_array($payment_method, $allowed_methods, true)) {
        $payment_method = 'Cash';
    }

    $plan = null;
    $plan_id_for_insert = null;
    $plan_name = '';
    $plan_duration_days = 0;
    $amount = 0.0;
    $error = '';

    if ($user_id <= 0) {
        $error = 'Please select a member.';
    }
    if ($error === '') {
        $s = payments_prepare($conn, "SELECT id FROM users WHERE id = ? AND role = 'member' LIMIT 1", 'i', [$user_id]);
        $member = $s ? payments_fetch_one($s) : null;
        if ($s) {
            $s->close();
        }
        if (!$member) {
            $error = 'That member could not be found.';
        }
    }

    if ($error === '' && preg_match('/^id:(\d+)$/', $plan_key, $m)) {
        $plan_id = (int)$m[1];
        $s = payments_prepare($conn, "SELECT id, plan_name, duration_days, price FROM membership_plans WHERE id = ? AND is_active = 1 LIMIT 1", 'i', [$plan_id]);
        $plan = $s ? payments_fetch_one($s) : null;
        if ($s) {
            $s->close();
        }
        if (!$plan) {
            $error = 'The selected membership preset is no longer available.';
        } else {
            $plan_id_for_insert = (int)$plan['id'];
            $plan_name = (string)$plan['plan_name'];
            $plan_duration_days = (int)$plan['duration_days'];
            $amount = round((float)$plan['price'], 2);
        }
    } elseif ($error === '' && preg_match('/^days:(\d+)$/', $plan_key, $m)) {
        $fallback_days = (int)$m[1];
        $setting_keys = membership_price_setting_keys();
        $labels = membership_plan_labels();
        if (!isset($setting_keys[$fallback_days])) {
            $error = 'The selected membership preset is not valid.';
        } else {
            $raw_price = membership_get_setting($conn, $setting_keys[$fallback_days], null);
            if ($raw_price === null || (float)$raw_price <= 0) {
                $error = 'This membership preset has no configured price.';
            } else {
                $plan_name = $labels[$fallback_days] ?? ($fallback_days . '-Day Pass');
                $plan_duration_days = $fallback_days;
                $amount = round((float)$raw_price, 2);
            }
        }
    } elseif ($error === '') {
        $error = 'Please choose a membership preset.';
    }

    if ($error === '' && ($amount <= 0 || $plan_duration_days <= 0 || $plan_name === '')) {
        $error = 'This membership preset has no valid price configured.';
    }

    if ($error !== '') {
        $_SESSION['payments_flash'] = ['type' => 'error', 'text' => $error];
        header('Location: payments.php');
        exit;
    }

    $conn->begin_transaction();
    try {
        $s = payments_prepare($conn, "SELECT expires_at FROM payments
                             WHERE user_id = ? AND status = 'paid' AND expires_at IS NOT NULL
                             ORDER BY expires_at DESC LIMIT 1 FOR UPDATE", 'i', [$user_id]);
        if (!$s) {
            throw new RuntimeException('Unable to prepare current expiry lookup');
        }
        $expiry_row = payments_fetch_one($s);
        $s->close();
        $current_expiry = $expiry_row['expires_at'] ?? null;

        $today = date('Y-m-d 00:00:00');
        $base = ($current_expiry && strtotime($current_expiry) >= strtotime($today)) ? $current_expiry : $today;
        $expires_at = date('Y-m-d H:i:s', strtotime($base . ' +' . $plan_duration_days . ' days'));

        $description = 'Walk-In — ' . $plan_name . ' (' . $payment_method . ')';
        $amount_value = number_format($amount, 2, '.', '');
        try {
            $reference_number = 'WI-' . date('Ymd-His') . '-' . strtoupper(bin2hex(random_bytes(3)));
        } catch (Throwable $e) {
            $reference_number = 'WI-' . date('Ymd-His') . '-' . strtoupper(uniqid());
        }

        $plan_id_value = $plan_id_for_insert !== null ? (int)$plan_id_for_insert : 0;
        if (!payments_execute($conn, "INSERT INTO payments
            (user_id, description, amount, status, reference_number, plan_id, plan_duration_days, paid_at, expires_at)
            VALUES (?, ?, ?, 'paid', ?, NULLIF(?, 0), ?, NOW(), ?)", 'isdsiis', [$user_id, $description, $amount_value, $reference_number, $plan_id_value, $plan_duration_days, $expires_at])) {
            throw new RuntimeException('Unable to record manual payment');
        }

        payments_execute($conn, "UPDATE users SET tier = 'premium' WHERE id = ? AND role = 'member'", 'i', [$user_id]);

        $conn->commit();
    } catch (Throwable $e) {
        try { $conn->rollback(); } catch (Throwable $e2) {}
        error_log('Walk-in payment failed: ' . $e->getMessage());
        $_SESSION['payments_flash'] = ['type' => 'error', 'text' => 'Unable to record the walk-in payment. Please try again.'];
        header('Location: payments.php');
        exit;
    }

    header('Location: payments.php?status=paid&recorded=1');
    exit;
}

function payment_plan_days($description, $amount) {
    $d = strtolower((string)$description);
    if (strpos($d, 'daily') !== false || strpos($d, '1 day') !== false) return 1;
    if (strpos($d, 'weekly') !== false || strpos($d, '1 week') !== false) return 7;
    if (strpos($d, '3 month') !== false || strpos($d, 'quarter') !== false) return 90;
    if (strpos($d, 'annual') !== false || strpos($d, 'year') !== false) return 365;
    if ($amount <= 100) return 1;
    if ($amount <= 500) return 7;
    if ($amount >= 15000) return 365;
    if ($amount >= 4000) return 90;
    return 30;
}

function payment_plan_label($days) {
    $labels = [1 => '1 Day', 7 => '1 Week', 30 => '1 Month', 90 => '3 Months', 365 => '1 Year'];
    return $labels[$days] ?? $days . ' Days';
}

function payments_bind($stmt, $types, $params) {
    if ($types === '' || !$params) {
        return true;
    }
    $params = array_values($params);
    if (strlen($types) !== count($params)) {
        return false;
    }
    $refs = [];
    foreach ($params as $i => $value) {
        $refs[$i] = &$params[$i];
    }
    return $stmt->bind_param($types, ...$refs);
}

function payments_fetch_rows($stmt) {
    if (method_exists($stmt, 'get_result')) {
        $result = @$stmt->get_result();
        if ($result instanceof mysqli_result) {
            return $result->fetch_all(MYSQLI_ASSOC);
        }
    }
    $rows = [];
    $meta = @$stmt->result_metadata();
    if (!$meta) {
        return $rows;
    }
    $columns = [];
    while ($field = $meta->fetch_field()) {
        $columns[] = $field->name;
    }
    $meta->free();
    if (!$columns) {
        return $rows;
    }
    $values = [];
    foreach ($columns as $name) {
        $values[$name] = null;
    }
    $refs = [];
    foreach ($columns as $name) {
        $refs[] = &$values[$name];
    }
    try {
        $bind = new ReflectionMethod($stmt, 'bind_result');
        $bind->invokeArgs($stmt, $refs);
    } catch (Throwable $e) {
        return $rows;
    }
    while ($stmt->fetch()) {
        $rows[] = $values;
    }
    return $rows;
}

function payments_fetch_one($stmt) {
    $rows = payments_fetch_rows($stmt);
    return $rows ? $rows[0] : null;
}

function payments_prepare($conn, $sql, $types = '', $params = []) {
    try {
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            error_log('payments.php prepare failed: ' . $conn->error);
            return null;
        }
        if (!payments_bind($stmt, $types, $params)) {
            error_log('payments.php bind_param failed: ' . $stmt->error);
            $stmt->close();
            return null;
        }
        if (!$stmt->execute()) {
            error_log('payments.php execute failed: ' . $stmt->error);
            $stmt->close();
            return null;
        }
        return $stmt;
    } catch (Throwable $e) {
        error_log('payments.php statement exception: ' . $e->getMessage());
        return null;
    }
}

function payments_execute($conn, $sql, $types = '', $params = []) {
    $stmt = payments_prepare($conn, $sql, $types, $params);
    if (!$stmt) {
        return false;
    }
    $stmt->close();
    return true;
}

function payments_rows($conn, $sql, $types = '', $params = []) {
    $stmt = payments_prepare($conn, $sql, $types, $params);
    if (!$stmt) {
        return [];
    }
    $rows = payments_fetch_rows($stmt);
    $stmt->close();
    return $rows;
}

function payments_value($conn, $sql, $types = '', $params = [], $default = 0) {
    $rows = payments_rows($conn, $sql, $types, $params);
    if (!$rows || !isset($rows[0])) {
        return $default;
    }
    $value = reset($rows[0]);
    return ($value === null || $value === false) ? $default : $value;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['payment_id'])) {
    $payment_id = (int)($_POST['payment_id'] ?? 0);

    $stmt = payments_prepare($conn, "SELECT id, user_id, description, amount, plan_id, plan_duration_days FROM payments WHERE id = ? AND status = 'pending' LIMIT 1", 'i', [$payment_id]);
    $payment = $stmt ? payments_fetch_one($stmt) : null;
    if ($stmt) {
        $stmt->close();
    }

    if ($payment) {
        $duration_days = membership_resolve_payment_days($conn, $payment, payment_plan_days($payment['description'], (float)$payment['amount']));

        $stmt = payments_prepare($conn, "SELECT MAX(expires_at) AS current_expiry FROM payments WHERE user_id = ? AND status = 'paid'", 'i', [$payment['user_id']]);
        $expiry_row = $stmt ? payments_fetch_one($stmt) : null;
        if ($stmt) {
            $stmt->close();
        }
        $current_expiry = $expiry_row['current_expiry'] ?? null;

        payments_execute($conn, "UPDATE payments SET status = 'paid', paid_at = NOW(), expires_at = DATE_ADD(IF(? IS NULL OR ? < CURDATE(), CURDATE(), ?), INTERVAL ? DAY), plan_duration_days = ? WHERE id = ? AND status = 'pending'", 'sssiii', [$current_expiry, $current_expiry, $current_expiry, $duration_days, $duration_days, $payment_id]);
    }

    header('Location: payments.php?approved=1');
    exit;
}

$filter = $_GET['status'] ?? 'pending';
if (!in_array($filter, ['all', 'paid', 'pending'], true)) $filter = 'pending';

if ($filter === 'all') {
    $list_where = '';
    $list_types = '';
    $list_params = [];
} else {
    $list_where = 'WHERE p.status = ?';
    $list_types = 's';
    $list_params = [$filter];
}
$rows = payments_rows($conn, "
    SELECT p.id AS payment_id, p.description, p.amount, p.status, p.paid_at,
           p.proof_file, p.reference_number,
           u.id AS user_id, u.full_name, u.email
    FROM payments p JOIN users u ON u.id = p.user_id
    $list_where
    ORDER BY (p.status = 'pending') DESC, p.paid_at DESC
", $list_types, $list_params);

// Operational queue stats only. Revenue analytics live on analytics.php.
$pending_count = (int)payments_value($conn, "SELECT COUNT(*) AS c FROM payments WHERE status = 'pending'");
$paid_count = (int)payments_value($conn, "SELECT COUNT(*) AS c FROM payments WHERE status = 'paid'");
$premium_count = (int)payments_value($conn, "SELECT COUNT(*) AS c FROM users WHERE tier = 'premium'");

// Active presets served to the mobile app (membership_plans is the source of
// truth). If the table has no rows yet, fall back to the same price settings
// the admin settings page keeps in sync.
$plans = payments_rows($conn, "SELECT id, plan_name, duration_days, price FROM membership_plans
                   WHERE is_active = 1 ORDER BY sort_order ASC, duration_days ASC");
if (!$plans) {
    $fallback_keys = membership_price_setting_keys();
    $fallback_labels = membership_plan_labels();
    foreach ($fallback_keys as $days => $key) {
        $value = membership_get_setting($conn, $key, null);
        if ($value !== null && (float)$value > 0) {
            $plans[] = [
                'id'            => 0,
                'plan_name'     => $fallback_labels[$days] ?? ($days . '-Day Pass'),
                'duration_days' => $days,
                'price'         => (float)$value,
            ];
        }
    }
}

// Members available for a manual payment, including their current expiry so
// the modal can preview the extension before saving.
$payment_members = payments_rows($conn, "SELECT u.id, u.full_name, u.email,
                          (SELECT MAX(p.expires_at) FROM payments p
                            WHERE p.user_id = u.id AND p.status = 'paid') AS expires_at
                   FROM users u WHERE u.role = 'member' ORDER BY u.full_name ASC");
?>
<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
  <meta charset="UTF-8"/>
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover"/>
  <meta name="theme-color" content="#F8F9FA"/>
  <meta name="apple-mobile-web-app-capable" content="yes"/>
  <meta name="apple-mobile-web-app-status-bar-style" content="default"/>
  <title>FitX Admin &mdash; Payments</title>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet"/>
  <style>
    *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }

    :root {
      --font: 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif;
      --bg: #F8F9FA;
      --surface: #FFFFFF;
      --card: #FFFFFF;
      --panel: #F8FAFC;
      --border: #E2E8F0;
      --border2: #CBD5E1;
      --text: #0F172A;
      --sub: #64748B;
      --muted: #475569;
      --accent: #FF5722;
      --accent-hover: #E64A19;
      --accent-soft: rgba(255, 87, 34, 0.10);
      --accent-border: rgba(255, 87, 34, 0.28);
      --green: #16A34A;
      --green-soft: rgba(22, 163, 74, 0.10);
      --blue: #2563EB;
      --blue-soft: rgba(37, 99, 235, 0.10);
      --red: #DC2626;
      --red-soft: rgba(220, 38, 38, 0.09);
      --amber: #D97706;
      --amber-soft: rgba(217, 119, 6, 0.12);
      --violet: #7C3AED;
      --violet-soft: rgba(124, 58, 237, 0.10);
      --shadow-sm: 0 1px 2px rgba(15, 23, 42, 0.04);
      --shadow-md: 0 10px 30px rgba(15, 23, 42, 0.08);
      --sidebar-w: 244px;
      --top-h: 56px;
      color-scheme: light;
    }

    html[data-theme="dark"] {
      --bg: #313338;
      --surface: #2B2D31;
      --card: #2B2D31;
      --panel: #313338;
      --border: #1E1F22;
      --border2: #3F4147;
      --text: #F2F3F5;
      --sub: #949BA4;
      --muted: #B5BAC1;
      --accent: #FF5722;
      --accent-hover: #FF7043;
      --accent-soft: rgba(255, 87, 34, 0.14);
      --accent-border: rgba(255, 87, 34, 0.40);
      --green: #23A55A;
      --green-soft: rgba(35, 165, 90, 0.14);
      --blue: #60A5FA;
      --blue-soft: rgba(96, 165, 250, 0.14);
      --red: #F23F43;
      --red-soft: rgba(242, 63, 67, 0.14);
      --amber: #F0B232;
      --amber-soft: rgba(240, 178, 50, 0.14);
      --violet: #A78BFA;
      --violet-soft: rgba(167, 139, 250, 0.14);
      --shadow-sm: 0 1px 2px rgba(0, 0, 0, 0.18);
      --shadow-md: 0 12px 32px rgba(0, 0, 0, 0.28);
      color-scheme: dark;
    }

    [hidden] { display: none !important; }
    html { -webkit-text-size-adjust: 100%; }
    body {
      font-family: var(--font);
      background: var(--bg);
      color: var(--text);
      min-height: 100vh;
      -webkit-font-smoothing: antialiased;
      transition: background-color 0.2s ease, color 0.2s ease;
    }
    @supports (min-height: 100dvh) { body { min-height: 100dvh; } }
    body.modal-open, body.nav-open { overflow: hidden; }

    .sidebar {
      position: fixed; top: 0; left: 0; bottom: 0; width: var(--sidebar-w);
      background: var(--surface); border-right: 1px solid var(--border);
      z-index: 300; display: flex; flex-direction: column;
      transform: translateX(-100%);
      transition: transform 0.28s cubic-bezier(0.4, 0, 0.2, 1), background-color 0.2s ease;
      will-change: transform;
    }
    @media (min-width: 1025px) {
      body:not(.nav-collapsed) .sidebar { transform: translateX(0); box-shadow: var(--shadow-sm); }
    }
    .side-brand { display: flex; align-items: center; gap: 9px; text-decoration: none; padding: 15px 16px 12px; flex-shrink: 0; }
    .side-logo, .topbar-logo { width: 30px; height: 30px; border-radius: 8px; background: var(--accent); color: #fff; display: flex; align-items: center; justify-content: center; font-size: 11px; font-weight: 800; letter-spacing: 0.2px; flex-shrink: 0; }
    .side-brand-text { font-size: 14px; font-weight: 800; letter-spacing: -0.2px; color: var(--text); }
    .side-brand-text span { color: var(--accent); }
    .side-nav { flex: 1; padding: 2px 10px 10px; display: flex; flex-direction: column; gap: 2px; overflow-y: auto; overscroll-behavior: contain; -webkit-overflow-scrolling: touch; }
    .side-group-label { font-size: 9.5px; font-weight: 700; letter-spacing: 0.08em; text-transform: uppercase; color: var(--sub); padding: 0 10px; margin-top: 14px; margin-bottom: 5px; user-select: none; }
    .side-group-label:first-child { margin-top: 4px; }
    .side-link { display: flex; align-items: center; gap: 9px; padding: 8px 10px; border-radius: 7px; font-size: 12.5px; font-weight: 500; color: var(--muted); text-decoration: none; transition: background 0.15s, color 0.15s, box-shadow 0.15s; white-space: nowrap; }
    .side-link:hover { background: var(--accent-soft); color: var(--text); }
    .side-link.active { background: var(--accent); color: #fff; font-weight: 600; box-shadow: 0 5px 14px rgba(255, 87, 34, 0.25); }
    .side-ico { width: 18px; flex-shrink: 0; text-align: center; font-size: 14px; line-height: 1; }
    .side-bottom { border-top: 1px solid var(--border); padding: 11px 12px; flex-shrink: 0; }
    .side-chip { display: flex; align-items: center; gap: 8px; background: var(--panel); border: 1px solid var(--border); border-radius: 18px; padding: 4px 10px 4px 5px; margin-bottom: 7px; min-width: 0; }
    .side-avatar, .topbar-avatar { width: 24px; height: 24px; border-radius: 50%; background: var(--accent); color: #fff; font-size: 10px; font-weight: 700; display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
    .side-name { font-size: 11.5px; font-weight: 600; color: var(--text); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .side-logout { display: block; text-align: center; font-size: 11.5px; color: var(--sub); text-decoration: none; padding: 6px 9px; border-radius: 6px; border: 1px solid var(--border); transition: color 0.15s, border-color 0.15s, background 0.15s; }
    .side-logout:hover { color: var(--red); border-color: var(--red); background: var(--red-soft); }
    .side-nav::-webkit-scrollbar { width: 5px; }
    .side-nav::-webkit-scrollbar-thumb { background: var(--border2); border-radius: 3px; }

    .main { margin-left: 0; min-height: 100vh; display: flex; flex-direction: column; transition: margin-left 0.28s cubic-bezier(0.4, 0, 0.2, 1); }
    @media (min-width: 1025px) { body:not(.nav-collapsed) .main { margin-left: var(--sidebar-w); } }
    @supports (min-height: 100dvh) { .main { min-height: 100dvh; } }

    .topbar { position: sticky; top: 0; z-index: 150; display: flex; align-items: center; gap: 10px; height: calc(var(--top-h) + env(safe-area-inset-top)); padding: env(safe-area-inset-top) max(16px, env(safe-area-inset-right)) 0 max(16px, env(safe-area-inset-left)); background: var(--surface); border-bottom: 1px solid var(--border); flex-shrink: 0; }
    .nav-toggle { width: 36px; height: 36px; flex-shrink: 0; display: flex; align-items: center; justify-content: center; border-radius: 8px; border: 1px solid var(--border); background: var(--panel); color: var(--text); font-size: 18px; line-height: 1; cursor: pointer; transition: border-color 0.15s, color 0.15s, background 0.15s; -webkit-tap-highlight-color: transparent; }
    .nav-toggle:hover { border-color: var(--accent-border); color: var(--accent); background: var(--accent-soft); }
    .nav-toggle:focus-visible, .theme-switch:focus-visible, .side-link:focus-visible, .side-logout:focus-visible, .btn-filter:focus-visible, .btn-reset:focus-visible, .btn-ghost:focus-visible, .tab:focus-visible, .btn-verify:focus-visible, .btn-receipt:focus-visible, .btn-proof:focus-visible, .modal-close:focus-visible, .btn-primary:focus-visible, .btn-secondary:focus-visible, .btn-cancel:focus-visible, .filter-select:focus-visible, .search-input:focus-visible, .date-field input:focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; }
    .topbar-brand { display: flex; align-items: center; gap: 9px; text-decoration: none; min-width: 0; }
    .topbar-brand-text { font-size: 13.5px; font-weight: 800; letter-spacing: -0.2px; color: var(--text); white-space: nowrap; }
    .topbar-brand-text span { color: var(--accent); }
    .topbar-spacer { flex: 1; }
    .topbar-actions { display: flex; align-items: center; gap: 10px; flex-shrink: 0; }
    .topbar-avatar { width: 30px; height: 30px; font-size: 12px; }

    .theme-switch { display: inline-flex; align-items: center; gap: 6px; height: 32px; padding: 0 8px; border: 1px solid var(--border); border-radius: 999px; background: var(--panel); cursor: pointer; font-family: var(--font); -webkit-tap-highlight-color: transparent; transition: border-color 0.15s, background 0.2s; }
    .theme-switch:hover { border-color: var(--accent-border); }
    .theme-icon { font-size: 12px; line-height: 1; color: var(--sub); transition: color 0.2s, opacity 0.2s; }
    html:not([data-theme="dark"]) .theme-icon.sun { color: #F59E0B; }
    html[data-theme="dark"] .theme-icon.moon { color: var(--text); }
    .theme-track { position: relative; width: 34px; height: 18px; border-radius: 999px; background: var(--border2); transition: background 0.2s; flex-shrink: 0; }
    .theme-knob { position: absolute; top: 2px; left: 2px; width: 14px; height: 14px; border-radius: 50%; background: #fff; box-shadow: 0 1px 3px rgba(0, 0, 0, 0.25); transition: transform 0.25s cubic-bezier(0.4, 0, 0.2, 1); }
    html[data-theme="dark"] .theme-track { background: var(--accent); }
    html[data-theme="dark"] .theme-knob { transform: translateX(16px); }

    .backdrop { position: fixed; inset: 0; z-index: 250; background: rgba(15, 23, 42, 0.45); opacity: 0; pointer-events: none; transition: opacity 0.25s ease; }
    @media (min-width: 1025px) { .backdrop { display: none; } }

    .page-header { background: var(--surface); border-bottom: 1px solid var(--border); }
    .page-header-inner { max-width: 1360px; margin: 0 auto; padding: 17px 24px; display: flex; align-items: center; justify-content: space-between; gap: 16px; }
    .page-header-copy { min-width: 0; }
    .banner-eyebrow { display: inline-flex; align-items: center; gap: 6px; font-size: 9.5px; font-weight: 700; letter-spacing: 1.6px; text-transform: uppercase; color: var(--accent); margin-bottom: 3px; }
    .banner-eyebrow::before { content: ""; width: 12px; height: 2px; border-radius: 2px; background: var(--accent); }
    .banner-title { font-size: 23px; font-weight: 800; letter-spacing: -0.5px; line-height: 1.15; color: var(--text); }
    .banner-sub { font-size: 12px; color: var(--sub); margin-top: 3px; }
    .banner-sub strong { color: var(--muted); font-weight: 600; }
    .wrapper { width: 100%; max-width: 1360px; margin: 0 auto; padding: 18px 24px 26px; flex: 1; }

    .alert-green { display: flex; align-items: center; gap: 9px; background: var(--green-soft); border: 1px solid var(--green); color: var(--green); font-size: 12px; padding: 10px 13px; border-radius: 8px; margin-bottom: 14px; font-weight: 600; }
    .alert-green svg { width: 16px; height: 16px; flex-shrink: 0; }
    .alert-red { display: flex; align-items: center; gap: 9px; background: var(--red-soft); border: 1px solid var(--red); color: var(--red); font-size: 12px; padding: 10px 13px; border-radius: 8px; margin-bottom: 14px; font-weight: 600; }
    .notice { display: flex; align-items: flex-start; gap: 9px; background: var(--accent-soft); border: 1px solid var(--accent-border); border-radius: 9px; padding: 10px 13px; margin-bottom: 14px; font-size: 11.5px; line-height: 1.55; color: var(--muted); }
    .notice svg { width: 15px; height: 15px; flex-shrink: 0; margin-top: 1px; color: var(--accent); }
    .notice strong { color: var(--text); font-weight: 700; }

    .stats-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; margin-bottom: 16px; }
    .scard { background: var(--card); border: 1px solid var(--border); border-radius: 10px; padding: 14px 16px; display: flex; align-items: center; gap: 12px; min-width: 0; box-shadow: var(--shadow-sm); transition: border-color 0.15s, background 0.2s, transform 0.15s; }
    .scard:hover { border-color: var(--border2); }
    .scard-icon { width: 40px; height: 40px; border-radius: 9px; display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
    .scard-icon svg { width: 19px; height: 19px; }
    .scard-icon.ic-amber { background: var(--amber-soft); color: var(--amber); }
    .scard-icon.ic-green { background: var(--green-soft); color: var(--green); }
    .scard-copy { min-width: 0; }
    .scard-val { font-size: 23px; font-weight: 800; letter-spacing: -0.6px; line-height: 1.05; color: var(--text); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .scard-val.pending { color: var(--amber); }
    .scard-val.paid { color: var(--green); }
    .scard-lbl { font-size: 11.5px; color: var(--muted); margin-top: 2px; font-weight: 600; }
    .scard-note { font-size: 10px; color: var(--sub); margin-top: 1px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }

    .section { background: var(--card); border: 1px solid var(--border); border-radius: 10px; overflow: hidden; min-width: 0; box-shadow: var(--shadow-sm); }
    .section-head { padding: 11px 16px; border-bottom: 1px solid var(--border); display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px; background: var(--panel); }
    .head-left { display: flex; align-items: center; gap: 8px; min-width: 0; }
    .section-title { font-size: 12.5px; font-weight: 700; letter-spacing: 0.1px; }
    .section-meta { display: inline-flex; align-items: center; padding: 2px 8px; border: 1px solid var(--border); border-radius: 999px; background: var(--card); font-size: 9.5px; font-weight: 600; color: var(--sub); white-space: nowrap; }
    .head-actions { display: flex; align-items: center; gap: 6px; flex-shrink: 0; }
    .btn-ghost { display: inline-flex; align-items: center; justify-content: center; gap: 5px; height: 32px; padding: 0 10px; border: 1px solid var(--border); border-radius: 7px; background: var(--card); color: var(--muted); font-family: var(--font); font-size: 10.5px; font-weight: 700; cursor: pointer; transition: color 0.15s, border-color 0.15s, background 0.15s; }
    .btn-ghost svg { width: 13px; height: 13px; }
    .btn-ghost:hover { color: var(--accent); border-color: var(--accent-border); background: var(--accent-soft); }
    .btn-ghost.btn-manual { background: var(--accent); border-color: var(--accent); color: #fff; box-shadow: 0 4px 12px rgba(255, 87, 34, 0.18); }
    .btn-ghost.btn-manual:hover { background: var(--accent-hover); border-color: var(--accent-hover); color: #fff; box-shadow: 0 5px 16px rgba(255, 87, 34, 0.24); }

    .tabs { display: flex; align-items: center; gap: 6px; flex-wrap: nowrap; overflow-x: auto; padding: 10px 16px; border-bottom: 1px solid var(--border); scrollbar-width: none; -webkit-overflow-scrolling: touch; }
    .tabs::-webkit-scrollbar { display: none; }
    .tab { flex: 0 0 auto; display: inline-flex; align-items: center; gap: 6px; padding: 6px 10px; border-radius: 7px; font-size: 11px; font-weight: 600; color: var(--muted); text-decoration: none; border: 1px solid var(--border); background: var(--card); transition: background 0.15s, border-color 0.15s, color 0.15s, box-shadow 0.15s; }
    .tab:hover { color: var(--text); border-color: var(--border2); background: var(--panel); }
    .tab.on { background: var(--accent); border-color: var(--accent); color: #fff; font-weight: 700; box-shadow: 0 4px 12px rgba(255, 87, 34, 0.18); }
    .tab-n { min-width: 20px; padding: 0 6px; border: 1px solid var(--border); border-radius: 999px; background: var(--panel); color: var(--sub); font-size: 9.5px; font-weight: 700; line-height: 16px; text-align: center; }
    .tab.on .tab-n { background: rgba(255, 255, 255, 0.18); border-color: transparent; color: #fff; }

    .toolbar { display: flex; align-items: center; flex-wrap: wrap; gap: 8px; padding: 10px 16px; border-bottom: 1px solid var(--border); background: var(--card); }
    .search-field { position: relative; display: flex; align-items: center; min-width: 190px; flex: 1 1 260px; max-width: 340px; }
    .search-field svg { position: absolute; left: 10px; width: 14px; height: 14px; color: var(--sub); pointer-events: none; }
    .search-input { width: 100%; height: 34px; padding: 0 11px 0 31px; background: var(--card); border: 1px solid var(--border); border-radius: 7px; color: var(--text); font-family: var(--font); font-size: 11.5px; outline: none; transition: border-color 0.15s, box-shadow 0.15s; }
    .search-input::placeholder { color: var(--sub); }
    .search-input:focus { border-color: var(--accent-border); box-shadow: 0 0 0 3px var(--accent-soft); }
    .search-input::-webkit-search-cancel-button { cursor: pointer; }
    .select-wrap { position: relative; display: inline-flex; align-items: center; flex: 0 1 auto; }
    .select-wrap::after { content: ""; position: absolute; right: 11px; top: 50%; width: 6px; height: 6px; border-right: 1.5px solid var(--sub); border-bottom: 1.5px solid var(--sub); transform: translateY(-70%) rotate(45deg); pointer-events: none; }
    .filter-select { appearance: none; -webkit-appearance: none; height: 34px; min-width: 152px; padding: 0 28px 0 10px; background: var(--card); border: 1px solid var(--border); border-radius: 7px; color: var(--text); font-family: var(--font); font-size: 11.5px; font-weight: 600; cursor: pointer; outline: none; transition: border-color 0.15s, box-shadow 0.15s; }
    .filter-select:focus { border-color: var(--accent-border); box-shadow: 0 0 0 3px var(--accent-soft); }
    .date-range { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
    .date-field { display: flex; align-items: center; gap: 6px; height: 34px; padding: 0 9px; background: var(--card); border: 1px solid var(--border); border-radius: 7px; color: var(--sub); font-size: 10px; font-weight: 700; letter-spacing: 0.02em; text-transform: uppercase; min-width: 0; transition: border-color 0.15s, box-shadow 0.15s; }
    .date-field:focus-within { border-color: var(--accent-border); box-shadow: 0 0 0 3px var(--accent-soft); }
    .date-field input[type="date"] { width: 118px; min-width: 0; border: 0; background: transparent; color: var(--text); font-family: var(--font); font-size: 10.5px; font-weight: 600; outline: none; cursor: pointer; }
    .date-field input[type="date"]::-webkit-calendar-picker-indicator { opacity: 0.55; cursor: pointer; }
    html[data-theme="dark"] .date-field input[type="date"]::-webkit-calendar-picker-indicator { filter: invert(1); opacity: 0.6; }
    .btn-filter { display: inline-flex; align-items: center; justify-content: center; gap: 5px; height: 34px; padding: 0 14px; background: var(--accent); border: 1px solid var(--accent); border-radius: 7px; color: #fff; font-family: var(--font); font-size: 11.5px; font-weight: 700; cursor: pointer; transition: background 0.15s, border-color 0.15s, box-shadow 0.15s; }
    .btn-filter:hover { background: var(--accent-hover); border-color: var(--accent-hover); box-shadow: 0 4px 12px rgba(255, 87, 34, 0.22); }
    .btn-reset { display: inline-flex; align-items: center; justify-content: center; height: 34px; padding: 0 12px; background: transparent; border: 1px solid var(--border); border-radius: 7px; color: var(--sub); font-family: var(--font); font-size: 11.5px; font-weight: 600; cursor: pointer; transition: color 0.15s, border-color 0.15s, background 0.15s; }
    .btn-reset:hover { color: var(--text); border-color: var(--border2); background: var(--panel); }

    .date-presets { display: inline-flex; align-items: center; gap: 4px; flex-wrap: wrap; }
    .date-preset { height: 34px; padding: 0 10px; border: 1px solid var(--border); border-radius: 7px; background: var(--card); color: var(--muted); font-family: var(--font); font-size: 10.5px; font-weight: 700; cursor: pointer; white-space: nowrap; transition: color 0.15s, border-color 0.15s, background 0.15s, box-shadow 0.15s; }
    .date-preset:hover { color: var(--accent); border-color: var(--accent-border); background: var(--accent-soft); }
    .date-preset.on { background: var(--accent); border-color: var(--accent); color: #fff; box-shadow: 0 4px 12px rgba(255, 87, 34, 0.18); }

    .revenue-summary { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; padding: 11px 16px; border-bottom: 1px solid var(--border); background: var(--accent-soft); }
    .revenue-summary-copy { display: flex; align-items: baseline; gap: 10px; flex-wrap: wrap; min-width: 0; }
    .revenue-summary-label { font-size: 9px; font-weight: 700; letter-spacing: 0.08em; text-transform: uppercase; color: var(--sub); }
    .revenue-summary-total { font-size: 20px; font-weight: 800; letter-spacing: -0.45px; line-height: 1.1; color: var(--accent); white-space: nowrap; }
    .revenue-summary-count { font-size: 10.5px; font-weight: 600; color: var(--muted); }
    .revenue-summary-range { display: inline-flex; align-items: center; padding: 4px 9px; border: 1px solid var(--accent-border); border-radius: 999px; background: var(--card); color: var(--accent); font-size: 10px; font-weight: 700; white-space: nowrap; }

    .print-report-head { display: none; }

    .section-body { min-width: 0; padding: 0 16px; }
    .table-wrap { overflow-x: auto; padding: 4px 0; -webkit-overflow-scrolling: touch; }
    .payments-table { width: 100%; min-width: 1080px; border-collapse: collapse; }
    .payments-table thead th { padding: 9px 8px; text-align: left; font-size: 9px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.08em; color: var(--sub); border-bottom: 1px solid var(--border); white-space: nowrap; }
    .payments-table thead th:first-child { padding-left: 2px; }
    .payments-table thead th.th-actions { text-align: right; padding-right: 2px; }
    .payments-table tbody td { padding: 10px 8px; font-size: 11.5px; color: var(--muted); border-bottom: 1px solid var(--border); vertical-align: middle; }
    .payments-table tbody td:first-child { padding-left: 2px; }
    .payments-table tbody td.col-actions { padding-right: 2px; text-align: right; }
    .payment-row:last-child td { border-bottom: none; }
    .payment-row:hover td { background: var(--panel); }
    .txn-id { display: inline-block; font-family: 'SFMono-Regular', Consolas, 'Liberation Mono', monospace; font-size: 10.5px; font-weight: 700; letter-spacing: 0.02em; color: var(--text); white-space: nowrap; }
    .member-cell { display: flex; align-items: center; gap: 9px; min-width: 0; }
    .member-copy { min-width: 0; overflow: hidden; }
    .avatar { width: 32px; height: 32px; border-radius: 50%; background: var(--accent-soft); color: var(--accent); border: 1px solid var(--accent-border); display: flex; align-items: center; justify-content: center; font-weight: 700; font-size: 12px; flex-shrink: 0; }
    .td-name { font-weight: 600; font-size: 12px; color: var(--text); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .td-email { font-size: 10.5px; color: var(--sub); margin-top: 1px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .td-plan { max-width: 190px; font-size: 11.5px; font-weight: 500; color: var(--text); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .duration-pill { display: inline-block; margin-top: 3px; padding: 2px 6px; border-radius: 4px; background: var(--blue-soft); color: var(--blue); font-size: 9px; font-weight: 700; white-space: nowrap; }
    .amount { font-size: 12.5px; font-weight: 800; color: var(--accent); white-space: nowrap; letter-spacing: -0.15px; }
    .ref { display: inline-block; font-family: 'SFMono-Regular', Consolas, 'Liberation Mono', monospace; font-size: 10.5px; background: var(--panel); border: 1px solid var(--border); color: var(--muted); padding: 3px 7px; border-radius: 5px; white-space: nowrap; max-width: 150px; overflow: hidden; text-overflow: ellipsis; vertical-align: middle; }
    .btn-proof { display: inline-flex; align-items: center; justify-content: center; gap: 4px; padding: 4px 8px; background: var(--accent-soft); color: var(--accent); border: 1px solid var(--accent-border); border-radius: 6px; font-family: var(--font); font-size: 10px; font-weight: 700; text-decoration: none; white-space: nowrap; cursor: pointer; transition: background 0.15s, border-color 0.15s; }
    .btn-proof svg { width: 11px; height: 11px; }
    .btn-proof:hover { background: rgba(255, 87, 34, 0.18); border-color: var(--accent); }
    .no-proof { font-size: 10px; color: var(--sub); white-space: nowrap; }
    .pill { display: inline-flex; align-items: center; gap: 5px; padding: 3px 7px; border-radius: 5px; font-size: 9.5px; font-weight: 700; line-height: 1.4; white-space: nowrap; }
    .pill-dot { width: 5px; height: 5px; border-radius: 50%; background: currentColor; flex-shrink: 0; }
    .pill.paid { background: var(--green-soft); color: var(--green); }
    .pill.pending { background: var(--amber-soft); color: var(--amber); }
    .pill.failed { background: var(--red-soft); color: var(--red); }
    .pill.refunded { background: var(--violet-soft); color: var(--violet); }
    .date-main { font-size: 11px; font-weight: 600; color: var(--text); white-space: nowrap; }
    .date-main.is-muted { color: var(--sub); font-weight: 500; }
    .date-sub { font-size: 9.5px; color: var(--sub); margin-top: 1px; white-space: nowrap; }
    .actions-cell { display: flex; align-items: center; justify-content: flex-end; }
    .approve-form { margin: 0; display: inline-flex; }
    .btn-verify { display: inline-flex; align-items: center; justify-content: center; gap: 5px; min-height: 30px; padding: 5px 11px; background: var(--accent); border: 1px solid var(--accent); border-radius: 6px; color: #fff; font-family: var(--font); font-size: 10.5px; font-weight: 700; cursor: pointer; white-space: nowrap; transition: background 0.15s, border-color 0.15s, box-shadow 0.15s; }
    .btn-verify svg { width: 12px; height: 12px; }
    .btn-verify:hover { background: var(--accent-hover); border-color: var(--accent-hover); box-shadow: 0 4px 12px rgba(255, 87, 34, 0.22); }
    .btn-receipt { display: inline-flex; align-items: center; justify-content: center; gap: 5px; min-height: 30px; padding: 5px 10px; background: var(--panel); border: 1px solid var(--border); border-radius: 6px; color: var(--muted); font-family: var(--font); font-size: 10.5px; font-weight: 700; cursor: pointer; white-space: nowrap; transition: color 0.15s, border-color 0.15s, background 0.15s; }
    .btn-receipt svg { width: 12px; height: 12px; }
    .btn-receipt:hover { color: var(--accent); border-color: var(--accent-border); background: var(--accent-soft); }
    .payments-empty { padding: 28px 12px; text-align: center; font-size: 12px; color: var(--sub); }
    .empty-row td, .no-results-row td { border-bottom: none; }

    .table-foot { display: flex; align-items: center; justify-content: space-between; gap: 10px; padding: 9px 16px; border-top: 1px solid var(--border); background: var(--panel); color: var(--sub); font-size: 10px; font-weight: 500; }
    .table-foot strong { color: var(--text); font-weight: 700; }

    .overlay { display: none; position: fixed; inset: 0; z-index: 500; padding: 20px; background: rgba(15, 23, 42, 0.48); align-items: center; justify-content: center; backdrop-filter: blur(4px); }
    .overlay.open { display: flex; animation: fadeIn 0.18s ease; }
    .modal { position: relative; width: 400px; max-width: 100%; max-height: calc(100dvh - 32px); overflow-y: auto; padding: 22px; background: var(--card); border: 1px solid var(--border); border-radius: 12px; box-shadow: var(--shadow-md); animation: modalIn 0.2s ease; }
    .modal-sm { width: 420px; }
    .modal-wide { width: 760px; }
    .modal-tag { display: inline-flex; align-items: center; gap: 5px; font-size: 9px; font-weight: 700; letter-spacing: 1.5px; text-transform: uppercase; color: var(--accent); margin-bottom: 6px; }
    .modal-tag::before { content: ""; width: 10px; height: 2px; border-radius: 2px; background: var(--accent); }
    .modal-title { font-size: 16px; font-weight: 700; color: var(--text); margin-bottom: 4px; padding-right: 32px; }
    .modal .sub { font-size: 11.5px; line-height: 1.55; color: var(--sub); margin-bottom: 14px; }
    .modal .sub strong { color: var(--text); font-weight: 600; }
    .modal-close { position: absolute; top: 12px; right: 12px; width: 28px; height: 28px; display: flex; align-items: center; justify-content: center; border: 1px solid var(--border); border-radius: 7px; background: var(--panel); color: var(--sub); font-family: var(--font); font-size: 16px; line-height: 1; cursor: pointer; transition: color 0.15s, border-color 0.15s; }
    .modal-close:hover { color: var(--text); border-color: var(--border2); }
    .summary-box { display: flex; flex-direction: column; border: 1px solid var(--border); border-radius: 9px; overflow: hidden; background: var(--panel); }
    .summary-row { display: flex; align-items: flex-start; justify-content: space-between; gap: 14px; padding: 9px 12px; border-bottom: 1px solid var(--border); font-size: 11.5px; }
    .summary-row:last-child { border-bottom: none; }
    .summary-row span { color: var(--sub); font-weight: 600; flex-shrink: 0; }
    .summary-row strong { color: var(--text); text-align: right; min-width: 0; overflow-wrap: anywhere; }
    .summary-row strong.is-amount { color: var(--accent); font-size: 13px; }
    .modal-btns { display: flex; gap: 8px; margin-top: 16px; }
    .btn-primary { flex: 1; display: inline-flex; align-items: center; justify-content: center; gap: 6px; padding: 9px 14px; background: var(--accent); border: 1px solid var(--accent); border-radius: 7px; color: #fff; font-family: var(--font); font-size: 12px; font-weight: 700; cursor: pointer; transition: background 0.15s, border-color 0.15s, box-shadow 0.15s; }
    .btn-primary svg, .btn-secondary svg { width: 14px; height: 14px; flex-shrink: 0; }
    .btn-primary:hover { background: var(--accent-hover); border-color: var(--accent-hover); box-shadow: 0 4px 12px rgba(255, 87, 34, 0.22); }
    .btn-secondary { display: inline-flex; align-items: center; justify-content: center; gap: 6px; padding: 9px 14px; background: var(--panel); border: 1px solid var(--border2); border-radius: 7px; color: var(--muted); font-family: var(--font); font-size: 12px; font-weight: 600; text-decoration: none; cursor: pointer; transition: color 0.15s, border-color 0.15s, background 0.15s; }
    .btn-secondary:hover { color: var(--text); border-color: var(--accent-border); background: var(--accent-soft); }
    .btn-cancel { padding: 9px 15px; background: transparent; border: 1px solid var(--border2); border-radius: 7px; color: var(--muted); font-family: var(--font); font-size: 12px; font-weight: 600; cursor: pointer; transition: color 0.15s, background 0.15s; }
    .btn-cancel:hover { color: var(--text); background: var(--panel); }

    .form-field { margin-bottom: 11px; }
    .form-field label { display: block; font-size: 9.5px; font-weight: 700; letter-spacing: 0.07em; text-transform: uppercase; color: var(--sub); margin-bottom: 5px; }
    .form-input, .form-select { width: 100%; height: 38px; padding: 0 11px; background: var(--panel); border: 1px solid var(--border); border-radius: 7px; color: var(--text); font-family: var(--font); font-size: 12.5px; outline: none; transition: border-color 0.15s, box-shadow 0.15s; }
    .form-input::placeholder { color: var(--sub); }
    .form-input:focus, .form-select:focus { border-color: var(--accent-border); box-shadow: 0 0 0 3px var(--accent-soft); }
    .form-select { appearance: none; -webkit-appearance: none; cursor: pointer; padding-right: 30px; background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='12' viewBox='0 0 24 24' fill='none' stroke='%2364748B' stroke-width='2.2' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='m6 9 6 6 6-6'/%3E%3C/svg%3E"); background-repeat: no-repeat; background-position: right 11px center; }
    html[data-theme="dark"] .form-select { background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='12' viewBox='0 0 24 24' fill='none' stroke='%23949BA4' stroke-width='2.2' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='m6 9 6 6 6-6'/%3E%3C/svg%3E"); }
    .form-input:focus-visible, .form-select:focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; }
    .form-hint { font-size: 10px; line-height: 1.45; color: var(--sub); margin-top: 4px; }
    .form-error { background: var(--red-soft); border: 1px solid var(--red); color: var(--red); font-size: 11.5px; line-height: 1.45; padding: 8px 11px; border-radius: 7px; margin-bottom: 13px; font-weight: 600; }
    .manual-summary { margin-top: 12px; }
    .manual-summary .summary-row strong.is-date { color: var(--accent); }

    .proof-frame { display: flex; align-items: center; justify-content: center; min-height: 200px; max-height: 58vh; overflow: auto; background: var(--panel); border: 1px solid var(--border); border-radius: 9px; padding: 10px; }
    .proof-frame img { display: block; max-width: 100%; max-height: 54vh; border-radius: 6px; }
    .proof-fallback { display: none; align-items: center; gap: 12px; padding: 26px 18px; text-align: left; }
    .proof-fallback.show { display: flex; }
    .proof-fallback-icon { width: 42px; height: 42px; border-radius: 9px; background: var(--accent-soft); color: var(--accent); display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
    .proof-fallback-icon svg { width: 20px; height: 20px; }
    .proof-fallback-copy strong { display: block; font-size: 12px; color: var(--text); margin-bottom: 2px; }
    .proof-fallback-copy span { display: block; font-size: 10.5px; color: var(--sub); line-height: 1.45; }

    .receipt-modal { width: 470px; padding: 18px; }
    .receipt-paper { padding: 20px; border: 1px dashed var(--border2); border-radius: 9px; background: var(--card); color: var(--text); }
    .receipt-brand { display: flex; align-items: center; gap: 9px; }
    .receipt-logo { width: 32px; height: 32px; border-radius: 8px; background: var(--accent); color: #fff; display: flex; align-items: center; justify-content: center; font-size: 11px; font-weight: 800; flex-shrink: 0; }
    .receipt-brand-text { font-size: 13px; font-weight: 800; letter-spacing: -0.2px; }
    .receipt-brand-text span { color: var(--accent); }
    .receipt-badge { display: inline-flex; align-items: center; gap: 5px; margin-top: 3px; padding: 2px 6px; border-radius: 4px; background: var(--green-soft); color: var(--green); font-size: 8.5px; font-weight: 800; letter-spacing: 0.08em; text-transform: uppercase; }
    .receipt-title { font-size: 14px; font-weight: 800; letter-spacing: -0.2px; margin-top: 16px; }
    .receipt-caption { font-size: 9.5px; color: var(--sub); margin-top: 2px; }
    .receipt-divider { border-top: 1px dashed var(--border2); margin: 14px 0; }
    .receipt-row { display: flex; align-items: flex-start; justify-content: space-between; gap: 14px; padding: 4px 0; font-size: 10.5px; }
    .receipt-row span { color: var(--sub); font-weight: 600; flex-shrink: 0; }
    .receipt-row strong { color: var(--text); font-weight: 600; text-align: right; overflow-wrap: anywhere; }
    .receipt-total { display: flex; align-items: center; justify-content: space-between; gap: 14px; margin-top: 12px; padding: 10px 12px; background: var(--accent-soft); border: 1px solid var(--accent-border); border-radius: 7px; }
    .receipt-total span { font-size: 10.5px; font-weight: 700; color: var(--muted); text-transform: uppercase; letter-spacing: 0.05em; }
    .receipt-total strong { font-size: 18px; font-weight: 800; letter-spacing: -0.4px; color: var(--accent); white-space: nowrap; }
    .receipt-foot { text-align: center; font-size: 9.5px; line-height: 1.5; color: var(--sub); margin-top: 14px; padding-top: 10px; border-top: 1px dashed var(--border2); }
    .receipt-actions { display: flex; gap: 8px; margin-top: 14px; }

    @keyframes fadeIn { from { opacity: 0; } to { opacity: 1; } }
    @keyframes modalIn { from { opacity: 0; transform: translateY(6px) scale(0.99); } to { opacity: 1; transform: none; } }

    .td-name, .td-email { overflow-wrap: anywhere; }

    @media (max-width: 1024px) {
      .topbar { z-index: 210; }
      .sidebar { top: calc(var(--top-h) + env(safe-area-inset-top)); width: min(272px, 86vw); z-index: 200; padding-bottom: env(safe-area-inset-bottom); box-shadow: 16px 0 40px rgba(15, 23, 42, 0.18); }
      body.nav-open .sidebar { transform: translateX(0); }
      .backdrop { top: calc(var(--top-h) + env(safe-area-inset-top)); z-index: 190; }
      .backdrop.show { opacity: 1; pointer-events: auto; }
      .main { margin-left: 0 !important; }
      .wrapper { padding: 15px max(14px, env(safe-area-inset-right)) max(24px, env(safe-area-inset-bottom)) max(14px, env(safe-area-inset-left)); }
      .page-header-inner { padding: 15px max(16px, env(safe-area-inset-right)) 15px max(16px, env(safe-area-inset-left)); }
      .side-link { min-height: 42px; padding: 10px 11px; }
      .side-logout { padding: 10px; }
      .nav-toggle { width: 38px; height: 38px; }
    }
    @media (max-width: 860px) {
      .payments-table { min-width: 0; display: block; }
      .payments-table thead { display: none; }
      .payments-table tbody { display: block; }
      .payments-table tr.payment-row { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px 14px; padding: 12px; margin-bottom: 9px; background: var(--card); border: 1px solid var(--border); border-radius: 10px; }
      .payments-table tr.payment-row:last-child { margin-bottom: 0; }
      .payments-table tr.payment-row:hover td { background: transparent; }
      .payments-table tbody td { display: block; padding: 0; border: 0; background: transparent !important; min-width: 0; font-size: 11.5px; }
      .payments-table tbody td::before { content: attr(data-label); display: block; margin-bottom: 3px; font-size: 8.5px; font-weight: 700; letter-spacing: 0.06em; text-transform: uppercase; color: var(--sub); }
      .col-txn, .col-member, .col-plan, .col-actions { grid-column: 1 / -1; }
      .col-txn { display: flex; align-items: center; justify-content: space-between; gap: 10px; padding-bottom: 8px !important; border-bottom: 1px solid var(--border) !important; }
      .col-txn::before { margin-bottom: 0; }
      .col-member { padding-bottom: 1px !important; }
      .col-plan::before, .col-amount::before, .col-ref::before, .col-proof::before, .col-status::before, .col-date::before { margin-bottom: 3px; }
      .col-actions { display: block; padding-top: 9px !important; border-top: 1px solid var(--border) !important; }
      .payments-table tbody td.col-actions::before { display: none; }
      .col-actions .actions-cell { width: 100%; }
      .col-actions .approve-form { width: 100%; display: flex; }
      .col-actions .btn-verify, .col-actions .btn-receipt { width: 100%; min-height: 36px; justify-content: center; }
      .payments-table tr.empty-row, .payments-table tr.no-results-row { display: block; border: 1px dashed var(--border); border-radius: 10px; background: var(--card); }
      .payments-table tr.empty-row td, .payments-table tr.no-results-row td { display: block; width: 100%; padding: 0 !important; text-align: center; }
      .payments-table tr.empty-row td::before, .payments-table tr.no-results-row td::before { display: none; }
      .payments-empty { padding: 22px 12px; }
      .table-wrap { overflow: visible; padding: 10px 0; }
    }
    @media (max-width: 768px) {
      .banner-title { font-size: 21px; }
      .page-header-inner { gap: 12px; }
    }
    @media (max-width: 640px) {
      .toolbar { padding: 10px 13px; }
      .search-field { flex: 1 1 100%; max-width: none; }
      .select-wrap { flex: 1 1 100%; }
      .filter-select { width: 100%; }
      .date-range { flex: 1 1 100%; }
      .date-field { flex: 1; }
      .date-field input[type="date"] { width: 100%; }
      .date-presets { flex: 1 1 100%; }
      .date-preset { flex: 1; }
      .btn-reset { flex: 1 1 100%; }
      .revenue-summary { padding: 10px 13px; }
      .revenue-summary-total { font-size: 18px; }
      .head-actions { width: 100%; }
      .head-actions .btn-ghost { flex: 1; }
    }
    @media (max-width: 600px) {
      .stats-grid { grid-template-columns: minmax(0, 1fr); gap: 10px; margin-bottom: 12px; }
      .scard { padding: 12px 14px; gap: 10px; }
      .scard-icon { width: 36px; height: 36px; border-radius: 8px; }
      .scard-icon svg { width: 17px; height: 17px; }
      .scard-val { font-size: 21px; }
      .scard-lbl { font-size: 11px; }
      .scard-note { font-size: 9.5px; }
      .section-head { padding: 10px 13px; }
      .tabs { padding: 9px 13px; }
      .section-body { padding: 0 13px; }
      .table-foot { padding: 9px 13px; }
      .banner-sub { font-size: 11.5px; }
      .receipt-modal { padding: 16px; }
      .receipt-paper { padding: 16px; }
    }
    @media (max-width: 520px) {
      .overlay { align-items: flex-end; padding: 0; }
      .modal { width: 100%; max-width: none; max-height: 90dvh; border-radius: 16px 16px 0 0; border-bottom: none; padding: 20px 18px max(20px, env(safe-area-inset-bottom)); }
      .modal-btns { flex-direction: column-reverse; }
      .modal-btns.proof-btns { flex-direction: column; }
      .modal-btns .btn-cancel, .modal-btns .btn-primary, .modal-btns .btn-secondary { width: 100%; }
      .receipt-actions { flex-direction: column; }
      .receipt-actions .btn-primary, .receipt-actions .btn-cancel { width: 100%; }
      .proof-frame { max-height: 50vh; }
      .proof-frame img { max-height: 46vh; }
    }
    @media (max-width: 400px) {
      .topbar { padding-left: 12px; padding-right: 12px; gap: 8px; }
      .topbar-brand-text { font-size: 12.5px; }
      .theme-switch { padding: 0 6px; gap: 4px; }
      .theme-track { width: 30px; height: 16px; }
      .theme-knob { width: 12px; height: 12px; }
      html[data-theme="dark"] .theme-knob { transform: translateX(14px); }
    }
    @media (max-width: 359px) {
      .payments-table tr.payment-row { grid-template-columns: minmax(0, 1fr); }
      .payment-row td[data-label] { grid-column: 1 / -1; }
    }

    @media print {
      @page { margin: 14mm; }
      body { background: #fff !important; color: #000 !important; }
      .sidebar, .backdrop, .topbar, .page-header, .notice, .alert-green, .stats-grid, .section-head, .tabs, .toolbar, .table-foot, .head-actions, .col-actions { display: none !important; }
      .main { margin: 0 !important; }
      .wrapper { max-width: none !important; padding: 0 !important; }
      .section { border: 0 !important; box-shadow: none !important; }
      .section-body { padding: 0 !important; }
      .table-wrap { overflow: visible !important; padding: 0 !important; }
      .payments-table { display: table !important; width: 100% !important; min-width: 0 !important; }
      .payments-table thead { display: table-header-group !important; }
      .payments-table tbody { display: table-row-group !important; }
      .payments-table tr.payment-row { display: table-row !important; }
      .payments-table th, .payments-table td { display: table-cell !important; color: #000 !important; border-color: #ddd !important; font-size: 9.5px !important; padding: 6px 4px !important; background: #fff !important; }
      .payments-table tbody td::before { display: none !important; }
      .payments-table th.th-actions { display: none !important; }
      .amount { color: #000 !important; }
      .avatar { background: #fff !important; color: #000 !important; border-color: #999 !important; }
      .pill { background: #fff !important; color: #000 !important; border: 1px solid #999 !important; }
      .btn-proof, .ref, .duration-pill { background: #fff !important; color: #000 !important; border-color: #999 !important; }
      .revenue-summary, .date-presets { display: none !important; }
      .print-report-head { display: block !important; margin-bottom: 10px; }
      .print-report-title { font-size: 16px; font-weight: 800; color: #000; margin-bottom: 4px; }
      .print-report-meta { font-size: 9.5px; line-height: 1.5; color: #000; }
      .print-report-total { margin-top: 5px; font-size: 11px; font-weight: 800; color: #000; }
      .overlay { display: none !important; }
      body.printing-receipt .main { display: none !important; }
      body.printing-receipt #receiptModal { display: block !important; position: static !important; inset: auto !important; padding: 0 !important; background: #fff !important; backdrop-filter: none !important; }
      body.printing-receipt #receiptModal .modal { width: 100% !important; max-width: none !important; max-height: none !important; overflow: visible !important; border: 0 !important; box-shadow: none !important; padding: 0 !important; margin: 0 !important; }
      body.printing-receipt .modal-close, body.printing-receipt .receipt-actions, body.printing-receipt .modal-tag { display: none !important; }
      body.printing-receipt .receipt-paper { width: 92mm; max-width: 100% !important; margin: 0 auto !important; border: 0 !important; padding: 0 !important; background: #fff !important; color: #000 !important; }
      body.printing-receipt .receipt-paper * { color: #000 !important; }
      body.printing-receipt .receipt-logo { background: #000 !important; color: #fff !important; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
      body.printing-receipt .receipt-badge { background: #fff !important; border: 1px solid #999 !important; }
      body.printing-receipt .receipt-total { background: #f5f5f5 !important; border-color: #ddd !important; }
    }
  </style>
</head>
<body>

<aside class="sidebar" id="sidebar">
  <a href="admin.php" class="side-brand">
    <div class="side-logo">FX</div>
    <div class="side-brand-text">FitX <span>Admin</span></div>
  </a>
  <nav class="side-nav">
    <div class="side-group-label">Main</div>
    <a href="admin.php" class="side-link"><span class="side-ico" aria-hidden="true">⊞</span> Dashboard</a>

    <div class="side-group-label">Membership &amp; Sales</div>
    <?php if ($can_members): ?>
    <a href="all_members.php" class="side-link"><span class="side-ico" aria-hidden="true">👥</span> Members</a>
    <?php endif; ?>
    <a href="payments.php" class="side-link active"><span class="side-ico" aria-hidden="true">💳</span> Payments</a>

    <?php if ($can_checkins): ?>
    <div class="side-group-label">Access &amp; Hardware</div>
    <a href="admin_access_codes.php" class="side-link"><span class="side-ico" aria-hidden="true">🔑</span> Access Codes</a>
    <a href="admin_enroll_rfid.php" class="side-link"><span class="side-ico" aria-hidden="true">🏷️</span> Enroll RFID</a>
    <a href="admin_checkin.php" class="side-link"><span class="side-ico" aria-hidden="true">🚪</span> Check-In Kiosk</a>
    <?php endif; ?>

    <?php if ($can_reports || $can_settings): ?>
    <div class="side-group-label">System</div>
    <?php if ($can_reports): ?>
    <a href="analytics.php" class="side-link"><span class="side-ico" aria-hidden="true">📊</span> Analytics</a>
    <?php endif; ?>
    <?php if ($can_settings): ?>
    <a href="settings.php" class="side-link"><span class="side-ico" aria-hidden="true">⚙️</span> Settings</a>
    <?php endif; ?>
    <?php endif; ?>
  </nav>
  <div class="side-bottom">
    <div class="side-chip">
      <div class="side-avatar"><?= strtoupper(substr($admin_name, 0, 1)) ?></div>
      <span class="side-name"><?= htmlspecialchars($admin_name) ?></span>
    </div>
    <a href="logout.php" class="side-logout">Log out</a>
  </div>
</aside>
<div class="backdrop" id="navBackdrop"></div>

<div class="main">

<header class="topbar">
  <button type="button" class="nav-toggle" id="navToggle" aria-label="Toggle sidebar" aria-controls="sidebar" aria-expanded="true">&#9776;</button>
  <a href="admin.php" class="topbar-brand">
    <div class="topbar-logo">FX</div>
    <div class="topbar-brand-text">FitX <span>Admin</span></div>
  </a>
  <div class="topbar-spacer"></div>
  <div class="topbar-actions">
    <button type="button" class="theme-switch" id="themeToggle" role="switch" aria-checked="false" aria-label="Toggle dark mode" title="Switch to dark mode">
      <span class="theme-icon sun" aria-hidden="true">☀</span>
      <span class="theme-track" aria-hidden="true"><span class="theme-knob"></span></span>
      <span class="theme-icon moon" aria-hidden="true">☾</span>
    </button>
    <div class="topbar-avatar" title="<?= htmlspecialchars($admin_name) ?>"><?= strtoupper(substr($admin_name, 0, 1)) ?></div>
  </div>
</header>

<div class="page-header">
  <div class="page-header-inner">
    <div class="page-header-copy">
      <div class="banner-eyebrow">Admin &mdash; Finance</div>
      <h1 class="banner-title">Payments</h1>
      <div class="banner-sub">Review references, verify payments, and keep the queue moving</div>
    </div>
  </div>
</div>

<div class="wrapper">

  <?php if (isset($_GET['approved'])): ?>
    <div class="alert-green">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path><path d="m9 11 3 3L22 4"></path></svg>
      <span><strong>Payment verified</strong> &mdash; membership activated.</span>
    </div>
  <?php endif; ?>
  <?php if (isset($_GET['recorded'])): ?>
    <div class="alert-green">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path><path d="m9 11 3 3L22 4"></path></svg>
      <span><strong>Walk-in payment recorded</strong> &mdash; the member's expiry date was extended.</span>
    </div>
  <?php endif; ?>
  <?php if ($payments_flash && ($payments_flash['type'] ?? '') === 'error'): ?>
    <div class="alert-red"><?= htmlspecialchars((string)($payments_flash['text'] ?? '')) ?></div>
  <?php endif; ?>

  <div class="notice">
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><path d="M14 2v6h6"></path><path d="M16 13H8"></path><path d="M16 17H8"></path><path d="M10 9H8"></path></svg>
    <span>Members submit a <strong>reference number</strong> and an optional proof photo when they pay. Verify the record to activate the matching plan automatically.</span>
  </div>

  <div class="stats-grid" data-live="payments-stats">
    <div class="scard">
      <div class="scard-icon ic-amber">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"></circle><path d="M12 7v5l3 2"></path></svg>
      </div>
      <div class="scard-copy">
        <div class="scard-val pending"><?= $pending_count ?></div>
        <div class="scard-lbl">Pending Verifications</div>
        <div class="scard-note"><?= $pending_count > 0 ? 'Awaiting review' : 'All clear' ?></div>
      </div>
    </div>

    <div class="scard">
      <div class="scard-icon ic-green">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path><path d="m9 11 3 3L22 4"></path></svg>
      </div>
      <div class="scard-copy">
        <div class="scard-val paid"><?= $paid_count ?></div>
        <div class="scard-lbl">Verified Payments</div>
        <div class="scard-note"><?= $premium_count ?> premium member<?= $premium_count === 1 ? '' : 's' ?></div>
      </div>
    </div>
  </div>

  <div class="section">
    <div class="section-head">
      <div class="head-left">
        <span class="section-title">Payment Records</span>
        <span class="section-meta" id="visibleMeta"><?= count($rows) ?> shown</span>
      </div>
      <div class="head-actions">
        <button type="button" class="btn-ghost btn-manual" id="openManualPayment" aria-label="Record a walk-in manual payment" <?= empty($plans) ? 'disabled title="No active membership plans are configured"' : '' ?>>
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2" y="5" width="20" height="14" rx="2"></rect><path d="M2 10h20"></path><path d="M12 14h4"></path></svg>
          Record Walk-In Payment
        </button>
        <button type="button" class="btn-ghost" id="exportCsv" aria-label="Export visible payments to CSV">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><path d="M7 10l5 5 5-5"></path><path d="M12 15V3"></path></svg>
          Export CSV
        </button>
        <button type="button" class="btn-ghost" id="printPage" aria-label="Print payment records">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 9V2h12v7"></path><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"></path><rect x="6" y="14" width="12" height="8"></rect></svg>
          Print
        </button>
      </div>
    </div>

    <div class="tabs" data-live="payments-tabs">
      <a href="payments.php?status=all" class="tab <?= $filter === 'all' ? 'on' : '' ?>">All <span class="tab-n"><?= $pending_count + $paid_count ?></span></a>
      <a href="payments.php?status=pending" class="tab <?= $filter === 'pending' ? 'on' : '' ?>">Pending <span class="tab-n"><?= $pending_count ?></span></a>
      <a href="payments.php?status=paid" class="tab <?= $filter === 'paid' ? 'on' : '' ?>">Paid <span class="tab-n"><?= $paid_count ?></span></a>
    </div>

    <div class="toolbar">
      <div class="search-field">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"></circle><path d="m20 20-3.5-3.5"></path></svg>
        <input type="search" class="search-input" id="paymentSearch" placeholder="Search name, email or reference..." aria-label="Search payments by member name or reference code" autocomplete="off"/>
      </div>

      <div class="select-wrap">
        <select class="filter-select" id="statusFilter" aria-label="Filter by payment status">
          <option value="all" <?= $filter === 'all' ? 'selected' : '' ?>>All statuses</option>
          <option value="paid" <?= $filter === 'paid' ? 'selected' : '' ?>>Completed</option>
          <option value="pending" <?= $filter === 'pending' ? 'selected' : '' ?>>Pending</option>
          <option value="failed">Failed</option>
          <option value="refunded">Refunded</option>
        </select>
      </div>

      <div class="date-range">
        <label class="date-field">
          <span>From</span>
          <input type="date" id="dateFrom" aria-label="Filter payments from date"/>
        </label>
        <label class="date-field">
          <span>To</span>
          <input type="date" id="dateTo" aria-label="Filter payments to date"/>
        </label>
      </div>

      <div class="date-presets" role="group" aria-label="Quick date filters">
        <button type="button" class="date-preset" data-preset="today" aria-pressed="false">Today</button>
        <button type="button" class="date-preset" data-preset="yesterday" aria-pressed="false">Yesterday</button>
        <button type="button" class="date-preset on" data-preset="all" aria-pressed="true">All Dates</button>
      </div>

      <button type="button" class="btn-reset" id="clearFilters">Reset</button>
    </div>

    <div class="print-report-head" id="printReportHead">
      <div class="print-report-title">FitX Payment Records</div>
      <div class="print-report-meta" id="printReportMeta"></div>
      <div class="print-report-total" id="printReportTotal"></div>
    </div>

    <div class="revenue-summary" id="revenueSummary" hidden>
      <div class="revenue-summary-copy">
        <span class="revenue-summary-label">Filtered verified revenue</span>
        <strong class="revenue-summary-total" id="summaryTotal">&#8369;0.00</strong>
        <span class="revenue-summary-count" id="summaryCount">0 verified payments</span>
      </div>
      <span class="revenue-summary-range" id="summaryRange">All dates</span>
    </div>

    <?php if (empty($rows)): ?>
      <div class="section-body">
        <div class="payments-empty">No transactions found.</div>
      </div>
    <?php else: ?>

    <div class="section-body">
      <div class="table-wrap">
        <table class="payments-table" id="paymentsTable">
          <thead>
            <tr>
              <th scope="col">Transaction ID</th>
              <th scope="col">Member</th>
              <th scope="col">Plan / Description</th>
              <th scope="col">Amount</th>
              <th scope="col">Reference #</th>
              <th scope="col">Proof</th>
              <th scope="col">Status</th>
              <th scope="col">Date</th>
              <th scope="col" class="th-actions">Actions</th>
            </tr>
          </thead>
          <tbody data-live="payments-rows">
            <?php foreach ($rows as $row): ?>
            <?php
              $status_key = strtolower((string)$row['status']);
              $status_class = in_array($status_key, ['paid', 'pending', 'failed', 'refunded'], true) ? $status_key : 'pending';
              $status_labels = ['paid' => 'Paid', 'pending' => 'Pending', 'failed' => 'Failed', 'refunded' => 'Refunded'];
              $status_label = $status_labels[$status_key] ?? ucfirst($status_key);
              $txn_label = 'TXN-' . str_pad((string)(int)$row['payment_id'], 5, '0', STR_PAD_LEFT);
              $plan_days = membership_resolve_payment_days($conn, $row, payment_plan_days($row['description'], (float)$row['amount']));
              $date_iso = ($row['status'] === 'paid' && !empty($row['paid_at'])) ? date('Y-m-d', strtotime($row['paid_at'])) : '';
              $date_label = ($row['status'] === 'paid' && !empty($row['paid_at'])) ? date('M j, Y g:i A', strtotime($row['paid_at'])) : '';
            ?>
            <tr class="payment-row"
                data-txn="<?= htmlspecialchars($txn_label, ENT_QUOTES) ?>"
                data-name="<?= htmlspecialchars($row['full_name'], ENT_QUOTES) ?>"
                data-email="<?= htmlspecialchars($row['email'], ENT_QUOTES) ?>"
                data-plan="<?= htmlspecialchars($row['description'], ENT_QUOTES) ?>"
                data-ref="<?= htmlspecialchars($row['reference_number'] ?? '', ENT_QUOTES) ?>"
                data-amount="&#8369;<?= number_format((float)$row['amount'], 2) ?>"
                data-amount-raw="<?= htmlspecialchars(number_format((float)$row['amount'], 2, '.', ''), ENT_QUOTES) ?>"
                data-status="<?= htmlspecialchars($status_key, ENT_QUOTES) ?>"
                data-date="<?= htmlspecialchars($date_iso, ENT_QUOTES) ?>"
                data-date-label="<?= htmlspecialchars($date_label, ENT_QUOTES) ?>"
                data-payment-id="<?= (int)$row['payment_id'] ?>">

              <td class="col-txn" data-label="Transaction">
                <span class="txn-id"><?= htmlspecialchars($txn_label) ?></span>
              </td>

              <td class="col-member" data-label="Member">
                <div class="member-cell">
                  <div class="avatar" aria-hidden="true"><?= strtoupper(substr($row['full_name'], 0, 1)) ?></div>
                  <div class="member-copy">
                    <div class="td-name"><?= htmlspecialchars($row['full_name']) ?></div>
                    <div class="td-email"><?= htmlspecialchars($row['email']) ?></div>
                  </div>
                </div>
              </td>

              <td class="col-plan" data-label="Plan">
                <div class="td-plan" title="<?= htmlspecialchars($row['description']) ?>"><?= htmlspecialchars($row['description']) ?></div>
                <?php if ($row['status'] !== 'paid'): ?>
                  <span class="duration-pill" title="Duration is set automatically from the member's purchased plan"><?= htmlspecialchars(payment_plan_label($plan_days)) ?></span>
                <?php endif; ?>
              </td>

              <td class="col-amount" data-label="Amount">
                <span class="amount">&#8369;<?= number_format((float)$row['amount'], 0) ?></span>
              </td>

              <td class="col-ref" data-label="Reference">
                <span class="ref" title="<?= htmlspecialchars($row['reference_number'] ?? 'No reference number') ?>">#<?= htmlspecialchars($row['reference_number'] ?? 'none') ?></span>
              </td>

              <td class="col-proof" data-label="Proof">
                <?php if (!empty($row['proof_file'])):
                  $raw  = $row['proof_file'];
                  $base = (strpos($raw, 'uploads/') === false) ? 'uploads/proofs/' . $raw : $raw;
                  $path = (strpos($base, 'http') === 0) ? $base : '../' . $base;
                ?>
                  <a href="<?= htmlspecialchars($path) ?>" target="_blank" rel="noopener" class="btn-proof" data-proof-trigger data-proof="<?= htmlspecialchars($path, ENT_QUOTES) ?>">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8S1 12 1 12z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                    View Proof
                  </a>
                <?php else: ?>
                  <span class="no-proof">No upload</span>
                <?php endif; ?>
              </td>

              <td class="col-status" data-label="Status">
                <span class="pill <?= htmlspecialchars($status_class, ENT_QUOTES) ?>"><span class="pill-dot"></span><?= htmlspecialchars($status_label) ?></span>
              </td>

              <td class="col-date" data-label="Date">
                <?php if ($row['status'] === 'paid' && !empty($row['paid_at'])): ?>
                  <div class="date-main"><?= date('M j, Y', strtotime($row['paid_at'])) ?></div>
                  <div class="date-sub"><?= date('g:i A', strtotime($row['paid_at'])) ?></div>
                <?php else: ?>
                  <div class="date-main is-muted">Awaiting review</div>
                  <div class="date-sub">Not yet verified</div>
                <?php endif; ?>
              </td>

              <td class="col-actions" data-label="Actions">
                <div class="actions-cell">
                  <?php if ($row['status'] === 'paid'): ?>
                    <button type="button" class="btn-receipt" data-receipt-trigger>
                      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 9V2h12v7"></path><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"></path><rect x="6" y="14" width="12" height="8"></rect></svg>
                      Receipt
                    </button>
                  <?php else: ?>
                    <form method="POST" class="approve-form">
                      <input type="hidden" name="payment_id" value="<?= (int)$row['payment_id'] ?>">
                      <button type="submit" class="btn-verify">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 6 9 17l-5-5"></path></svg>
                        Verify
                      </button>
                    </form>
                  <?php endif; ?>
                </div>
              </td>

            </tr>
            <?php endforeach; ?>
            <tr class="no-results-row" id="noResultsRow" hidden>
              <td colspan="9" class="payments-empty">No transactions match your search or filters.</td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <div class="table-foot">
      <span><strong id="footVisibleCount"><?= count($rows) ?></strong> of <strong id="footTotalCount"><?= count($rows) ?></strong> transaction<?= count($rows) === 1 ? '' : 's' ?> shown</span>
      <span><?= $pending_count ?> pending verification<?= $pending_count === 1 ? '' : 's' ?></span>
    </div>

    <?php endif; ?>
  </div>

</div>

</div>

<div class="overlay" id="manualPaymentModal" role="dialog" aria-modal="true" aria-labelledby="manualPaymentTitle">
  <div class="modal modal-sm">
    <button type="button" class="modal-close" data-close aria-label="Close dialog">&times;</button>
    <div class="modal-tag">Walk-in payment</div>
    <h3 class="modal-title" id="manualPaymentTitle">Record Walk-In Payment</h3>
    <p class="sub">Select the member and a preset plan. The payment is saved as <strong>approved/paid</strong> and the membership expiry is extended immediately.</p>

    <?php if ($payments_flash && ($payments_flash['type'] ?? '') === 'error'): ?>
      <div class="form-error"><?= htmlspecialchars((string)($payments_flash['text'] ?? '')) ?></div>
    <?php endif; ?>

    <?php if (empty($plans)): ?>
      <div class="form-error">No active membership plans are configured. Add prices in Settings first.</div>
    <?php else: ?>
    <form method="POST" id="manualPaymentForm">
      <input type="hidden" name="record_walkin_payment" value="1"/>
      <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>"/>

      <div class="form-field">
        <label for="manualMember">Member</label>
        <select class="form-select" name="user_id" id="manualMember" required>
          <option value="" selected disabled>Choose a member</option>
          <?php foreach ($payment_members as $pm): ?>
            <option value="<?= (int)$pm['id'] ?>"
                    data-expiry="<?= htmlspecialchars((string)($pm['expires_at'] ?? ''), ENT_QUOTES) ?>">
              <?= htmlspecialchars($pm['full_name']) ?> (<?= htmlspecialchars($pm['email']) ?>)
            </option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="form-field">
        <label for="manualPlan">Membership preset</label>
        <select class="form-select" name="plan_key" id="manualPlan" required>
          <option value="" selected disabled>Choose a plan</option>
          <?php foreach ($plans as $plan):
            $plan_value = ((int)$plan['id'] > 0 ? 'id:' . (int)$plan['id'] : 'days:' . (int)$plan['duration_days']);
            $plan_price = (float)$plan['price'];
            $plan_days  = (int)$plan['duration_days'];
          ?>
            <option value="<?= htmlspecialchars($plan_value, ENT_QUOTES) ?>"
                    data-price="<?= htmlspecialchars(number_format($plan_price, 2, '.', ''), ENT_QUOTES) ?>"
                    data-days="<?= $plan_days ?>"
                    data-label="<?= htmlspecialchars($plan['plan_name'], ENT_QUOTES) ?>">
              <?= htmlspecialchars($plan['plan_name']) ?> — &#8369;<?= number_format($plan_price, 2) ?> / <?= $plan_days ?> day<?= $plan_days === 1 ? '' : 's' ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="form-field">
        <label for="manualMethod">Payment method</label>
        <select class="form-select" name="payment_method" id="manualMethod">
          <option value="Cash" selected>Cash</option>
          <option value="GCash">GCash</option>
          <option value="Bank Transfer">Bank Transfer</option>
          <option value="Maya">Maya</option>
          <option value="Other">Other</option>
        </select>
      </div>

      <div class="summary-box manual-summary">
        <div class="summary-row"><span>Plan</span><strong id="manualSummaryPlan">—</strong></div>
        <div class="summary-row"><span>Duration</span><strong id="manualSummaryDuration">—</strong></div>
        <div class="summary-row"><span>Amount</span><strong class="is-amount" id="manualSummaryAmount">—</strong></div>
        <div class="summary-row"><span>Current expiry</span><strong id="manualSummaryCurrent">—</strong></div>
        <div class="summary-row"><span>New expiry</span><strong class="is-date" id="manualSummaryNew">—</strong></div>
      </div>

      <div class="modal-btns">
        <button type="submit" class="btn-primary">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 6 9 17l-5-5"></path></svg>
          Record as paid
        </button>
        <button type="button" class="btn-cancel" data-close>Cancel</button>
      </div>
    </form>
    <?php endif; ?>
  </div>
</div>

<div class="overlay" id="approveModal" role="dialog" aria-modal="true" aria-labelledby="approveTitle">
  <div class="modal modal-sm">
    <button type="button" class="modal-close" data-close aria-label="Close dialog">&times;</button>
    <div class="modal-tag">Payment verification</div>
    <h3 class="modal-title" id="approveTitle">Verify this payment?</h3>
    <p class="sub">This marks the transaction as paid and activates the member's plan immediately.</p>
    <div class="summary-box">
      <div class="summary-row"><span>Member</span><strong id="approveMember"></strong></div>
      <div class="summary-row"><span>Plan</span><strong id="approvePlan"></strong></div>
      <div class="summary-row"><span>Reference</span><strong id="approveRef"></strong></div>
      <div class="summary-row"><span>Amount</span><strong class="is-amount" id="approveAmount"></strong></div>
    </div>
    <div class="modal-btns">
      <button type="button" class="btn-primary" id="confirmApprove">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 6 9 17l-5-5"></path></svg>
        Yes, verify payment
      </button>
      <button type="button" class="btn-cancel" data-close>Cancel</button>
    </div>
  </div>
</div>

<div class="overlay" id="proofModal" role="dialog" aria-modal="true" aria-labelledby="proofTitle">
  <div class="modal modal-wide">
    <button type="button" class="modal-close" data-close aria-label="Close dialog">&times;</button>
    <div class="modal-tag">Proof of payment</div>
    <h3 class="modal-title" id="proofTitle">Payment proof</h3>
    <p class="sub" id="proofSub">Submitted by member</p>
    <div class="proof-frame">
      <img id="proofImage" alt="Proof of payment preview" hidden/>
      <div class="proof-fallback" id="proofFallback">
        <div class="proof-fallback-icon">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><path d="M14 2v6h6"></path></svg>
        </div>
        <div class="proof-fallback-copy">
          <strong>Preview not available</strong>
          <span>This file is not an image. Open it in a new tab to review the proof.</span>
        </div>
      </div>
    </div>
    <div class="modal-btns proof-btns">
      <a href="#" id="proofOpenLink" target="_blank" rel="noopener" class="btn-secondary">Open in new tab</a>
      <button type="button" class="btn-cancel" data-close>Close</button>
    </div>
  </div>
</div>

<div class="overlay" id="receiptModal" role="dialog" aria-modal="true" aria-labelledby="receiptHeading">
  <div class="modal receipt-modal">
    <button type="button" class="modal-close" data-close aria-label="Close dialog">&times;</button>
    <div class="receipt-paper" id="receiptPaper">
      <div class="receipt-brand">
        <div class="receipt-logo">FX</div>
        <div>
          <div class="receipt-brand-text">FitX <span>Training Club</span></div>
          <div class="receipt-badge">Verified payment</div>
        </div>
      </div>
      <div class="receipt-title" id="receiptHeading">Official Payment Receipt</div>
      <div class="receipt-caption">Thank you for keeping your membership active.</div>
      <div class="receipt-divider"></div>
      <div class="receipt-row"><span>Receipt No.</span><strong id="receiptNo"></strong></div>
      <div class="receipt-row"><span>Member</span><strong id="receiptMember"></strong></div>
      <div class="receipt-row"><span>Email</span><strong id="receiptEmail"></strong></div>
      <div class="receipt-row"><span>Plan</span><strong id="receiptPlan"></strong></div>
      <div class="receipt-row"><span>Reference</span><strong id="receiptRef"></strong></div>
      <div class="receipt-row"><span>Date paid</span><strong id="receiptDate"></strong></div>
      <div class="receipt-total"><span>Total paid</span><strong id="receiptAmount"></strong></div>
      <div class="receipt-foot">This receipt confirms a verified payment recorded in the FitX admin system.</div>
    </div>
    <div class="receipt-actions">
      <button type="button" class="btn-primary" id="printReceipt">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 9V2h12v7"></path><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"></path><rect x="6" y="14" width="12" height="8"></rect></svg>
        Print Receipt
      </button>
      <button type="button" class="btn-cancel" data-close>Close</button>
    </div>
  </div>
</div>

<script>
(function () {
  var root = document.documentElement;
  var btn = document.getElementById('themeToggle');
  var meta = document.querySelector('meta[name="theme-color"]');
  var KEY = 'fitx-admin-theme';
  function saved() { try { return localStorage.getItem(KEY); } catch (e) { return null; } }
  function apply(theme) {
    var dark = theme === 'dark';
    root.setAttribute('data-theme', dark ? 'dark' : 'light');
    if (meta) meta.setAttribute('content', dark ? '#313338' : '#F8F9FA');
    if (btn) {
      btn.setAttribute('aria-checked', dark ? 'true' : 'false');
      btn.title = dark ? 'Switch to light mode' : 'Switch to dark mode';
    }
  }
  apply(saved() === 'dark' ? 'dark' : 'light');
  if (btn) {
    btn.addEventListener('click', function () {
      var next = root.getAttribute('data-theme') === 'dark' ? 'light' : 'dark';
      apply(next);
      try { localStorage.setItem(KEY, next); } catch (e) {}
    });
  }
})();

(function () {
  var sb = document.getElementById('sidebar'), bd = document.getElementById('navBackdrop'), btn = document.getElementById('navToggle');
  if (!sb || !bd || !btn) return;
  var body = document.body;
  var mq = window.matchMedia('(min-width: 1025px)');
  var KEY = 'fitx-admin-sidebar';
  function saved() { try { return localStorage.getItem(KEY); } catch (e) { return null; } }
  function desktopOpen() { return !body.classList.contains('nav-collapsed'); }
  function syncBtn() {
    var open = mq.matches ? desktopOpen() : body.classList.contains('nav-open');
    btn.setAttribute('aria-expanded', open ? 'true' : 'false');
  }
  function closeMobile() {
    body.classList.remove('nav-open');
    bd.classList.remove('show');
  }
  if (mq.matches && saved() === 'closed') body.classList.add('nav-collapsed');
  closeMobile();
  syncBtn();
  btn.addEventListener('click', function () {
    if (mq.matches) {
      var wasOpen = desktopOpen();
      body.classList.toggle('nav-collapsed', wasOpen);
      try { localStorage.setItem(KEY, wasOpen ? 'closed' : 'open'); } catch (e) {}
    } else {
      var open = !body.classList.contains('nav-open');
      body.classList.toggle('nav-open', open);
      bd.classList.toggle('show', open);
    }
    syncBtn();
  });
  bd.addEventListener('click', function () { closeMobile(); syncBtn(); });
  sb.addEventListener('click', function (e) {
    if (e.target.closest('a') && !mq.matches) { closeMobile(); syncBtn(); }
  });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') { closeMobile(); syncBtn(); }
  });
  window.addEventListener('resize', function () {
    if (mq.matches) closeMobile();
    syncBtn();
  });
})();

(function () {
  function getRows() {
    return Array.prototype.slice.call(document.querySelectorAll('#paymentsTable .payment-row'));
  }
  var search = document.getElementById('paymentSearch');
  var status = document.getElementById('statusFilter');
  var dateFrom = document.getElementById('dateFrom');
  var dateTo = document.getElementById('dateTo');
  var reset = document.getElementById('clearFilters');
  var presets = Array.prototype.slice.call(document.querySelectorAll('.date-preset'));
  var visibleMeta = document.getElementById('visibleMeta');
  var footVisible = document.getElementById('footVisibleCount');
  var footTotal = document.getElementById('footTotalCount');
  var noResults = document.getElementById('noResultsRow');
  var revenueSummary = document.getElementById('revenueSummary');
  var summaryTotal = document.getElementById('summaryTotal');
  var summaryCount = document.getElementById('summaryCount');
  var summaryRange = document.getElementById('summaryRange');
  var printReportMeta = document.getElementById('printReportMeta');
  var printReportTotal = document.getElementById('printReportTotal');
  var initialStatus = status ? status.value : 'all';
  var activeTab = document.querySelector('.tabs .tab.on');
  var serverStatus = 'all';
  if (activeTab) {
    var tabMatch = (activeTab.getAttribute('href') || '').match(/[?&]status=([^&]+)/);
    if (tabMatch) serverStatus = decodeURIComponent(tabMatch[1]);
  }

  function pad2(value) {
    return value < 10 ? '0' + value : String(value);
  }

  function localIsoDate(date) {
    return date.getFullYear() + '-' + pad2(date.getMonth() + 1) + '-' + pad2(date.getDate());
  }

  function yesterdayIso() {
    var d = new Date();
    d.setDate(d.getDate() - 1);
    return localIsoDate(d);
  }

  function formatDate(value) {
    if (!value) return '';
    var parts = String(value).split('-');
    if (parts.length !== 3) return value;
    var d = new Date(Number(parts[0]), Number(parts[1]) - 1, Number(parts[2]));
    if (isNaN(d.getTime())) return value;
    return d.toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' });
  }

  function rangeLabel(from, to) {
    var today = localIsoDate(new Date());
    var yesterday = yesterdayIso();
    if (!from && !to) return 'All dates';
    if (from && to && from === to) {
      var label = formatDate(from);
      if (from === today) return 'Today · ' + label;
      if (from === yesterday) return 'Yesterday · ' + label;
      return label;
    }
    if (from && to) return formatDate(from) + ' – ' + formatDate(to);
    if (from) return 'From ' + formatDate(from);
    return 'Through ' + formatDate(to);
  }

  function money(value) {
    return '\u20B1' + Number(value || 0).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  }

  function rowCents(row) {
    var raw = parseFloat(row.getAttribute('data-amount-raw') || '0');
    return isNaN(raw) ? 0 : Math.round(raw * 100);
  }

  function matches(row, query, chosenStatus, from, to) {
    if (query) {
      var haystack = [
        row.dataset.name || '',
        row.dataset.email || '',
        row.dataset.ref || '',
        row.dataset.txn || '',
        row.dataset.plan || ''
      ].join(' ').toLowerCase();
      if (haystack.indexOf(query) === -1) return false;
    }
    if (chosenStatus !== 'all' && row.dataset.status !== chosenStatus) return false;
    if (from || to) {
      var date = row.dataset.date || '';
      if (!date) return false;
      if (from && date < from) return false;
      if (to && date > to) return false;
    }
    return true;
  }

  function currentState() {
    var query = search ? search.value.trim() : '';
    var chosenStatus = status ? status.value : 'all';
    var from = dateFrom ? dateFrom.value : '';
    var to = dateTo ? dateTo.value : '';
    var visible = [];
    var verifiedCents = 0;
    var verifiedCount = 0;
    var list = getRows();
    list.forEach(function (row) {
      if (!matches(row, query.toLowerCase(), chosenStatus, from, to)) return;
      visible.push(row);
      if (row.getAttribute('data-status') === 'paid') {
        verifiedCount++;
        verifiedCents += rowCents(row);
      }
    });
    var statusText = chosenStatus;
    if (status && status.options[status.selectedIndex]) {
      statusText = status.options[status.selectedIndex].text;
    }
    return {
      query: query,
      chosenStatus: chosenStatus,
      statusText: statusText,
      from: from,
      to: to,
      rangeLabel: rangeLabel(from, to),
      visible: visible,
      verifiedCount: verifiedCount,
      verifiedTotal: verifiedCents / 100
    };
  }

  function syncPreset() {
    var from = dateFrom ? dateFrom.value : '';
    var to = dateTo ? dateTo.value : '';
    var today = localIsoDate(new Date());
    var yesterday = yesterdayIso();
    var active = '';
    if (!from && !to) {
      active = 'all';
    } else if (from && to && from === to) {
      if (from === today) active = 'today';
      else if (from === yesterday) active = 'yesterday';
    }
    presets.forEach(function (btn) {
      var on = btn.getAttribute('data-preset') === active;
      btn.classList.toggle('on', on);
      btn.setAttribute('aria-pressed', on ? 'true' : 'false');
    });
  }

  function updateReportSummary(state) {
    var show = !!state.from || !!state.to || state.chosenStatus === 'paid';
    if (revenueSummary) revenueSummary.hidden = !show;
    if (summaryTotal) summaryTotal.textContent = money(state.verifiedTotal);
    if (summaryCount) {
      summaryCount.textContent = state.verifiedCount + ' verified payment' + (state.verifiedCount === 1 ? '' : 's');
    }
    if (summaryRange) summaryRange.textContent = state.rangeLabel;

    var generated = new Date().toLocaleString();
    if (printReportMeta) {
      printReportMeta.textContent = 'Generated ' + generated +
        ' · Date range: ' + state.rangeLabel +
        ' · Status: ' + state.statusText +
        ' · Search: ' + (state.query || 'All');
    }
    if (printReportTotal) {
      printReportTotal.textContent = 'Verified payments: ' + state.verifiedCount +
        ' · Filtered verified revenue: ' + money(state.verifiedTotal);
    }
  }

  function applyFilters() {
    var state = currentState();
    var list = getRows();
    list.forEach(function (row) {
      row.hidden = state.visible.indexOf(row) === -1;
    });
    if (visibleMeta) visibleMeta.textContent = state.visible.length + ' of ' + list.length + ' shown';
    if (footVisible) footVisible.textContent = state.visible.length;
    if (footTotal) footTotal.textContent = list.length;
    if (noResults) noResults.hidden = state.visible.length !== 0;
    updateReportSummary(state);
    syncPreset();
  }

  window.fitxPaymentReportState = currentState;
  window.fitxPaymentFiltersRefresh = applyFilters;

  if (search) search.addEventListener('input', applyFilters);
  if (status) {
    status.addEventListener('change', function () {
      var chosen = status.value;
      var serverBacked = chosen === 'all' || chosen === 'paid' || chosen === 'pending';
      if (serverBacked && chosen !== serverStatus) {
        window.location.href = 'payments.php?status=' + encodeURIComponent(chosen);
        return;
      }
      applyFilters();
    });
  }
  if (dateFrom) dateFrom.addEventListener('change', applyFilters);
  if (dateTo) dateTo.addEventListener('change', applyFilters);

  presets.forEach(function (btn) {
    btn.addEventListener('click', function () {
      var preset = btn.getAttribute('data-preset');
      var today = localIsoDate(new Date());
      if (preset === 'today') {
        if (dateFrom) dateFrom.value = today;
        if (dateTo) dateTo.value = today;
      } else if (preset === 'yesterday') {
        var yesterday = yesterdayIso();
        if (dateFrom) dateFrom.value = yesterday;
        if (dateTo) dateTo.value = yesterday;
      } else {
        if (dateFrom) dateFrom.value = '';
        if (dateTo) dateTo.value = '';
      }
      applyFilters();
    });
  });

  if (reset) {
    reset.addEventListener('click', function () {
      if (search) search.value = '';
      if (status) status.value = initialStatus;
      if (dateFrom) dateFrom.value = '';
      if (dateTo) dateTo.value = '';
      applyFilters();
      if (search) search.focus();
    });
  }

  window.addEventListener('beforeprint', function () {
    updateReportSummary(currentState());
  });

  applyFilters();
})();

document.addEventListener('fitx:live-updated', function (e) {
  var key = e.detail && e.detail.key;
  if (key === 'payments-rows' && typeof window.fitxPaymentFiltersRefresh === 'function') {
    window.fitxPaymentFiltersRefresh();
  }
});

(function () {
  var approveModal = document.getElementById('approveModal');
  var pendingForm = null;
  var approveMember = document.getElementById('approveMember');
  var approvePlan = document.getElementById('approvePlan');
  var approveRef = document.getElementById('approveRef');
  var approveAmount = document.getElementById('approveAmount');
  var confirmApprove = document.getElementById('confirmApprove');

  document.addEventListener('submit', function (e) {
    var form = e.target && e.target.closest ? e.target.closest('form.approve-form') : null;
    if (!form || !approveModal) return;
    var row = form.closest('.payment-row');
    if (!row) return;
    e.preventDefault();
    pendingForm = form;
    if (approveMember) approveMember.textContent = row.dataset.name || '—';
    if (approvePlan) approvePlan.textContent = row.dataset.plan || '—';
    if (approveRef) approveRef.textContent = row.dataset.ref ? '#' + row.dataset.ref : 'No reference';
    if (approveAmount) approveAmount.textContent = row.dataset.amount || '—';
    openOverlay(approveModal);
  });

  if (confirmApprove) {
    confirmApprove.addEventListener('click', function () {
      if (!pendingForm) return;
      var form = pendingForm;
      pendingForm = null;
      closeOverlay(approveModal);
      form.submit();
    });
  }
})();

(function () {
  var proofModal = document.getElementById('proofModal');
  var proofImage = document.getElementById('proofImage');
  var proofFallback = document.getElementById('proofFallback');
  var proofOpenLink = document.getElementById('proofOpenLink');
  var proofSub = document.getElementById('proofSub');

  document.addEventListener('click', function (e) {
    var link = e.target && e.target.closest ? e.target.closest('[data-proof-trigger]') : null;
    if (!link || !proofModal) return;
    e.preventDefault();
    var row = link.closest('.payment-row');
    var url = link.getAttribute('data-proof') || link.getAttribute('href') || '';
    var isImage = /\.(jpe?g|png|gif|webp|bmp|svg)(\?.*)?$/i.test(url);

    if (proofSub && row) {
      var member = row.dataset.name || 'Member';
      var ref = row.dataset.ref ? ' · Reference #' + row.dataset.ref : '';
      proofSub.textContent = 'Submitted by ' + member + ref;
    }
    if (proofOpenLink) proofOpenLink.href = url;

    if (proofImage) {
      proofImage.onerror = function () {
        proofImage.hidden = true;
        if (proofFallback) proofFallback.classList.add('show');
      };
      if (isImage) {
        proofImage.hidden = false;
        proofImage.src = url;
        if (proofFallback) proofFallback.classList.remove('show');
      } else {
        proofImage.hidden = true;
        proofImage.removeAttribute('src');
        if (proofFallback) proofFallback.classList.add('show');
      }
    }
    openOverlay(proofModal);
  });
})();

(function () {
  var receiptModal = document.getElementById('receiptModal');
  var receiptNo = document.getElementById('receiptNo');
  var receiptMember = document.getElementById('receiptMember');
  var receiptEmail = document.getElementById('receiptEmail');
  var receiptPlan = document.getElementById('receiptPlan');
  var receiptRef = document.getElementById('receiptRef');
  var receiptDate = document.getElementById('receiptDate');
  var receiptAmount = document.getElementById('receiptAmount');
  var printReceipt = document.getElementById('printReceipt');

  document.addEventListener('click', function (e) {
    var btn = e.target && e.target.closest ? e.target.closest('[data-receipt-trigger]') : null;
    if (!btn || !receiptModal) return;
    var row = btn.closest('.payment-row');
    if (!row) return;
    if (receiptNo) receiptNo.textContent = row.dataset.txn || '—';
    if (receiptMember) receiptMember.textContent = row.dataset.name || '—';
    if (receiptEmail) receiptEmail.textContent = row.dataset.email || '—';
    if (receiptPlan) receiptPlan.textContent = row.dataset.plan || '—';
    if (receiptRef) receiptRef.textContent = row.dataset.ref ? '#' + row.dataset.ref : 'No reference';
    if (receiptDate) receiptDate.textContent = row.dataset.dateLabel || '—';
    if (receiptAmount) receiptAmount.textContent = row.dataset.amount || '—';
    openOverlay(receiptModal);
  });

  if (printReceipt) {
    printReceipt.addEventListener('click', function () {
      document.body.classList.add('printing-receipt');
      window.print();
    });
  }
  window.addEventListener('afterprint', function () {
    document.body.classList.remove('printing-receipt');
  });
})();

(function () {
  var modalState = { lastFocus: null };

  window.openOverlay = window.openOverlay || function (modal) {
    if (!modal) return;
    modalState.lastFocus = document.activeElement;
    modal.classList.add('open');
    document.body.classList.add('modal-open');
    var focusTarget = modal.querySelector('.modal-close') || modal.querySelector('button, a, input');
    if (focusTarget) window.setTimeout(function () { focusTarget.focus(); }, 30);
  };

  window.closeOverlay = window.closeOverlay || function (modal) {
    if (!modal) return;
    modal.classList.remove('open');
    document.body.classList.remove('printing-receipt');
    if (!document.querySelector('.overlay.open')) document.body.classList.remove('modal-open');
    if (modalState.lastFocus) {
      try { modalState.lastFocus.focus(); } catch (e) {}
      modalState.lastFocus = null;
    }
  };
})();

(function () {
  document.querySelectorAll('.overlay').forEach(function (modal) {
    modal.addEventListener('click', function (e) {
      if (e.target === modal) closeOverlay(modal);
    });
    modal.querySelectorAll('[data-close]').forEach(function (btn) {
      btn.addEventListener('click', function () { closeOverlay(modal); });
    });
  });
  document.addEventListener('keydown', function (e) {
    if (e.key !== 'Escape') return;
    var open = document.querySelector('.overlay.open');
    if (open) closeOverlay(open);
  });
})();

// Manual walk-in payment presets.
(function () {
  var modal = document.getElementById('manualPaymentModal');
  var openBtn = document.getElementById('openManualPayment');
  var memberSel = document.getElementById('manualMember');
  var planSel = document.getElementById('manualPlan');
  if (!modal || !openBtn || !memberSel || !planSel) return;

  var planOut = document.getElementById('manualSummaryPlan');
  var durationOut = document.getElementById('manualSummaryDuration');
  var amountOut = document.getElementById('manualSummaryAmount');
  var currentOut = document.getElementById('manualSummaryCurrent');
  var newOut = document.getElementById('manualSummaryNew');

  function fmtDate(value) {
    if (!value) return '—';
    var d = new Date(String(value).replace(' ', 'T'));
    if (isNaN(d.getTime())) return value;
    return d.toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' });
  }
  function fmtMoney(value) {
    return '₱' + Number(value || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  }
  function optionData(sel) {
    return sel.options[sel.selectedIndex] || null;
  }

  function updateSummary() {
    var memberOpt = optionData(memberSel);
    var planOpt = optionData(planSel);
    var hasMember = memberOpt && memberOpt.value;
    var hasPlan = planOpt && planOpt.value;

    if (!hasPlan) {
      if (planOut) planOut.textContent = 'Select a plan';
      if (durationOut) durationOut.textContent = '—';
      if (amountOut) amountOut.textContent = '—';
      if (currentOut) currentOut.textContent = hasMember ? fmtDate(memberOpt.dataset.expiry) : '—';
      if (newOut) newOut.textContent = '—';
      return;
    }

    var days = parseInt(planOpt.dataset.days || '0', 10) || 0;
    var price = parseFloat(planOpt.dataset.price || '0') || 0;
    if (planOut) planOut.textContent = planOpt.dataset.label || planOpt.textContent.trim();
    if (durationOut) durationOut.textContent = days + ' day' + (days === 1 ? '' : 's');
    if (amountOut) amountOut.textContent = fmtMoney(price);

    if (!hasMember) {
      if (currentOut) currentOut.textContent = 'Select a member';
      if (newOut) newOut.textContent = 'Select a member';
      return;
    }

    var current = memberOpt.dataset.expiry || '';
    if (currentOut) currentOut.textContent = current ? fmtDate(current) : 'No active plan';

    var base = new Date();
    base.setHours(0, 0, 0, 0);
    if (current) {
      var existing = new Date(String(current).replace(' ', 'T'));
      if (!isNaN(existing.getTime()) && existing > base) base = existing;
    }
    base.setDate(base.getDate() + days);
    if (newOut) newOut.textContent = fmtDate(base);
  }

  openBtn.addEventListener('click', function () {
    openOverlay(modal);
    updateSummary();
  });
  memberSel.addEventListener('change', updateSummary);
  planSel.addEventListener('change', updateSummary);
  updateSummary();

  var manualOpen = <?= $manual_open ? 'true' : 'false' ?>;
  if (manualOpen) {
    openOverlay(modal);
    updateSummary();
  }
})();

(function () {
  var exportBtn = document.getElementById('exportCsv');
  var printBtn = document.getElementById('printPage');

  function csvCell(value) {
    return '"' + String(value == null ? '' : value).replace(/"/g, '""') + '"';
  }

  function money(value) {
    return '\u20B1' + Number(value || 0).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  }

  function fallbackState() {
    var visible = Array.prototype.slice.call(document.querySelectorAll('.payment-row')).filter(function (row) { return !row.hidden; });
    var verifiedCents = 0;
    var verifiedCount = 0;
    visible.forEach(function (row) {
      if (row.getAttribute('data-status') !== 'paid') return;
      verifiedCount++;
      var raw = parseFloat(row.getAttribute('data-amount-raw') || '0');
      verifiedCents += isNaN(raw) ? 0 : Math.round(raw * 100);
    });
    return {
      query: '',
      chosenStatus: 'all',
      statusText: 'All statuses',
      from: '',
      to: '',
      rangeLabel: 'All dates',
      visible: visible,
      verifiedCount: verifiedCount,
      verifiedTotal: verifiedCents / 100
    };
  }

  function reportState() {
    return typeof window.fitxPaymentReportState === 'function' ? window.fitxPaymentReportState() : fallbackState();
  }

  if (exportBtn) {
    exportBtn.addEventListener('click', function () {
      var state = reportState();
      var generated = new Date().toLocaleString();
      var dateStamp = (state.from && state.to && state.from === state.to) ? state.from : new Date().toISOString().slice(0, 10);
      var statusNames = { paid: 'Completed', pending: 'Pending', failed: 'Failed', refunded: 'Refunded' };
      var lines = [];
      lines.push(['FitX Payment Records Report'].map(csvCell).join(','));
      lines.push(['Generated', generated].map(csvCell).join(','));
      lines.push(['Date range', state.rangeLabel].map(csvCell).join(','));
      lines.push(['Status filter', state.statusText].map(csvCell).join(','));
      lines.push(['Search', state.query || 'All'].map(csvCell).join(','));
      lines.push(['Verified payments', state.verifiedCount].map(csvCell).join(','));
      lines.push(['Filtered verified revenue', money(state.verifiedTotal)].map(csvCell).join(','));
      lines.push('');
      lines.push(['Transaction ID', 'Member', 'Email', 'Plan', 'Amount', 'Reference', 'Status', 'Date'].map(csvCell).join(','));
      state.visible.forEach(function (row) {
        lines.push([
          row.dataset.txn,
          row.dataset.name,
          row.dataset.email,
          row.dataset.plan,
          row.dataset.amountRaw || row.dataset.amount,
          row.dataset.ref,
          statusNames[row.dataset.status] || row.dataset.status,
          row.dataset.dateLabel
        ].map(csvCell).join(','));
      });
      lines.push('');
      lines.push(['Total verified revenue', '', '', '', money(state.verifiedTotal), '', '', ''].map(csvCell).join(','));
      var blob = new Blob(['\uFEFF' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8;' });
      var url = URL.createObjectURL(blob);
      var a = document.createElement('a');
      a.href = url;
      a.download = 'fitx-payments-' + dateStamp + '.csv';
      document.body.appendChild(a);
      a.click();
      a.remove();
      window.setTimeout(function () { URL.revokeObjectURL(url); }, 1000);
    });
  }

  if (printBtn) {
    printBtn.addEventListener('click', function () { window.print(); });
  }
})();
</script>
</body>
</html>
