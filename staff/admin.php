<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/guard.php';

$is_admin = staff_is_admin();
$can_payments = staff_can_access('payments');
$can_members  = staff_can_access('members');
$can_checkins = staff_can_access('checkins');
$can_reports  = staff_can_access('reports');

require_once __DIR__ . '/../visit_helpers.php';
auto_close_stale_visits($conn);

$admin_name = $_SESSION['full_name'];

// CSRF token for the manual check-out form
if (empty($_SESSION['csrf'])) { $_SESSION['csrf'] = bin2hex(random_bytes(32)); }

// Manual check-out: front desk closes a member's open visit (e.g. they forgot to tap out)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'checkout') {
    if (!hash_equals($_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) {
        http_response_code(403); exit('Invalid request.');
    }
    $uid = (int)($_POST['user_id'] ?? 0);
    $done = 0;
    if ($uid > 0) {
        $st = $conn->prepare("UPDATE access_logs SET checked_out_at = NOW() WHERE user_id = ? AND access_granted = 1 AND checked_out_at IS NULL");
        $st->bind_param('i', $uid); $st->execute(); $done = $st->affected_rows; $st->close();
    }
    header('Location: admin.php?out=' . ($done > 0 ? 1 : 0)); exit;
}

// All members, with current membership status derived from payments
$r = $conn->query("
    SELECT u.id, u.full_name, u.email, u.created_at,
           (SELECT MAX(p.expires_at) FROM payments p WHERE p.user_id = u.id AND p.status = 'paid') AS expires_at
    FROM users u
    WHERE u.role = 'member'
    ORDER BY u.created_at DESC
");
$all_members = $r->fetch_all(MYSQLI_ASSOC); $r->close();

// Members currently inside the gym (checked in, not yet checked out)
$r = $conn->query("
    SELECT u.id AS user_id, u.full_name, u.email, al.checked_in_at,
           TIMESTAMPDIFF(MINUTE, al.checked_in_at, NOW()) AS minutes_inside
    FROM access_logs al
    JOIN users u ON u.id = al.user_id
    WHERE al.access_granted = 1 AND al.checked_out_at IS NULL
    ORDER BY al.checked_in_at DESC
    LIMIT 8
");
$currently_active = $r->fetch_all(MYSQLI_ASSOC); $r->close();

$r = $conn->query("SELECT COUNT(DISTINCT user_id) c FROM access_logs WHERE access_granted = 1 AND checked_out_at IS NULL");
$active_now = (int)$r->fetch_assoc()['c']; $r->close();

$r = $conn->query("SELECT COUNT(DISTINCT user_id) c FROM access_logs WHERE access_granted = 1 AND DATE(checked_out_at) = CURDATE()");
$checked_out_today = (int)$r->fetch_assoc()['c']; $r->close();

// Most recent completed visits (checked in and out)
$r = $conn->query("
    SELECT u.full_name, al.checked_in_at, al.checked_out_at,
           TIMESTAMPDIFF(MINUTE, al.checked_in_at, al.checked_out_at) AS minutes_stayed
    FROM access_logs al
    JOIN users u ON u.id = al.user_id
    WHERE al.access_granted = 1 AND al.checked_out_at IS NOT NULL
    ORDER BY al.checked_out_at DESC
    LIMIT 8
");
$recent_checkouts = $r->fetch_all(MYSQLI_ASSOC); $r->close();

$r = $conn->query("SELECT COUNT(DISTINCT user_id) c FROM access_logs WHERE access_granted = 1 AND DATE(checked_in_at) = CURDATE()");
$checked_in_today = (int)$r->fetch_assoc()['c']; $r->close();

$r = $conn->query("SELECT COUNT(*) c FROM users WHERE role = 'member'");
$total_members = (int)$r->fetch_assoc()['c']; $r->close();

$r = $conn->query("SELECT COUNT(*) c FROM payments WHERE status = 'pending'");
$pending_payments = (int)$r->fetch_assoc()['c']; $r->close();

// Recent payments — last 5 paid, newest first
$r = $conn->query("
    SELECT p.amount, p.paid_at, p.description,
           u.full_name, u.email
    FROM payments p JOIN users u ON u.id = p.user_id
    WHERE p.status = 'paid'
    ORDER BY p.paid_at DESC LIMIT 5
");
$recent_payments = $r->fetch_all(MYSQLI_ASSOC); $r->close();

$rev = $conn->query("SELECT SUM(amount) as total FROM payments WHERE status='paid' AND MONTH(paid_at)=MONTH(NOW()) AND YEAR(paid_at)=YEAR(NOW())")->fetch_assoc();
$rev_total = $rev['total'] ?? 0;

// Helper: human-readable time ago
function time_ago($datetime) {
    $diff = time() - strtotime($datetime);
    if ($diff < 60)         return 'just now';
    if ($diff < 3600)       return floor($diff/60)   . ' min ago';
    if ($diff < 86400)      return floor($diff/3600)  . ' hr ago';
    if ($diff < 604800)     return floor($diff/86400) . ' day' . (floor($diff/86400)>1?'s':'') . ' ago';
    return date('M j', strtotime($datetime));
}

// Helper: seconds since a timestamp (used by the live-updating labels)
function age_secs($datetime) { return max(0, time() - strtotime($datetime)); }

// Helper: minutes inside -> "1h 20m" style
function duration_label($minutes) {
    $minutes = (int)$minutes;
    if ($minutes < 60) return $minutes . 'm';
    return floor($minutes/60) . 'h ' . ($minutes % 60) . 'm';
}
?>
<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
  <meta charset="UTF-8"/>
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover"/>
  <meta name="theme-color" content="#F8F9FA"/>
  <meta name="apple-mobile-web-app-capable" content="yes"/>
  <meta name="apple-mobile-web-app-status-bar-style" content="default"/>
  <title>FitX Admin — Dashboard</title>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet"/>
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
      --shadow-sm: 0 1px 2px rgba(0, 0, 0, 0.18);
      --shadow-md: 0 12px 32px rgba(0, 0, 0, 0.28);
      color-scheme: dark;
    }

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

    /* ===== SIDEBAR DRAWER ===== */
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

    /* ===== MAIN SHELL ===== */
    .main { margin-left: 0; min-height: 100vh; display: flex; flex-direction: column; transition: margin-left 0.28s cubic-bezier(0.4, 0, 0.2, 1); }
    @media (min-width: 1025px) { body:not(.nav-collapsed) .main { margin-left: var(--sidebar-w); } }
    @supports (min-height: 100dvh) { .main { min-height: 100dvh; } }

    /* ===== TOP BAR ===== */
    .topbar { position: sticky; top: 0; z-index: 150; display: flex; align-items: center; gap: 10px; height: calc(var(--top-h) + env(safe-area-inset-top)); padding: env(safe-area-inset-top) max(16px, env(safe-area-inset-right)) 0 max(16px, env(safe-area-inset-left)); background: var(--surface); border-bottom: 1px solid var(--border); flex-shrink: 0; }
    .nav-toggle { width: 36px; height: 36px; flex-shrink: 0; display: flex; align-items: center; justify-content: center; border-radius: 8px; border: 1px solid var(--border); background: var(--panel); color: var(--text); font-size: 18px; line-height: 1; cursor: pointer; transition: border-color 0.15s, color 0.15s, background 0.15s; -webkit-tap-highlight-color: transparent; }
    .nav-toggle:hover { border-color: var(--accent-border); color: var(--accent); background: var(--accent-soft); }
    .nav-toggle:focus-visible, .theme-switch:focus-visible, .side-link:focus-visible, .side-logout:focus-visible, .btn-out:focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; }
    .topbar-brand { display: flex; align-items: center; gap: 9px; text-decoration: none; min-width: 0; }
    .topbar-brand-text { font-size: 13.5px; font-weight: 800; letter-spacing: -0.2px; color: var(--text); white-space: nowrap; }
    .topbar-brand-text span { color: var(--accent); }
    .topbar-spacer { flex: 1; }
    .topbar-actions { display: flex; align-items: center; gap: 10px; flex-shrink: 0; }
    .topbar-avatar { width: 30px; height: 30px; font-size: 12px; }

    /* ===== THEME SWITCH ===== */
    .theme-switch { display: inline-flex; align-items: center; gap: 6px; height: 32px; padding: 0 8px; border: 1px solid var(--border); border-radius: 999px; background: var(--panel); cursor: pointer; font-family: var(--font); -webkit-tap-highlight-color: transparent; transition: border-color 0.15s, background 0.2s; }
    .theme-switch:hover { border-color: var(--accent-border); }
    .theme-icon { font-size: 12px; line-height: 1; color: var(--sub); transition: color 0.2s, opacity 0.2s; }
    html:not([data-theme="dark"]) .theme-icon.sun { color: #F59E0B; }
    html[data-theme="dark"] .theme-icon.moon { color: var(--text); }
    .theme-track { position: relative; width: 34px; height: 18px; border-radius: 999px; background: var(--border2); transition: background 0.2s; flex-shrink: 0; }
    .theme-knob { position: absolute; top: 2px; left: 2px; width: 14px; height: 14px; border-radius: 50%; background: #fff; box-shadow: 0 1px 3px rgba(0, 0, 0, 0.25); transition: transform 0.25s cubic-bezier(0.4, 0, 0.2, 1); }
    html[data-theme="dark"] .theme-track { background: var(--accent); }
    html[data-theme="dark"] .theme-knob { transform: translateX(16px); }

    /* ===== BACKDROP ===== */
    .backdrop { position: fixed; inset: 0; z-index: 250; background: rgba(15, 23, 42, 0.45); opacity: 0; pointer-events: none; transition: opacity 0.25s ease; }
    @media (min-width: 1025px) { .backdrop { display: none; } }

    /* ===== PAGE HEADER ===== */
    .page-header { background: var(--surface); border-bottom: 1px solid var(--border); }
    .page-header-inner { max-width: 1360px; margin: 0 auto; padding: 17px 24px; display: flex; align-items: center; justify-content: space-between; gap: 16px; }
    .page-header-copy { min-width: 0; }
    .banner-eyebrow { display: inline-flex; align-items: center; gap: 6px; font-size: 9.5px; font-weight: 700; letter-spacing: 1.6px; text-transform: uppercase; color: var(--accent); margin-bottom: 3px; }
    .banner-eyebrow::before { content: ""; width: 12px; height: 2px; border-radius: 2px; background: var(--accent); }
    .banner-title { font-size: 23px; font-weight: 800; letter-spacing: -0.5px; line-height: 1.15; color: var(--text); }
    .banner-sub { font-size: 12px; color: var(--sub); margin-top: 3px; }
    .banner-sub strong { color: var(--muted); font-weight: 600; }
    .banner-right { flex-shrink: 0; }
    .revenue-chip { min-width: 148px; padding: 8px 13px; text-align: right; background: var(--accent-soft); border: 1px solid var(--accent-border); border-radius: 9px; }
    .banner-rev-val { font-size: 21px; font-weight: 800; letter-spacing: -0.45px; line-height: 1.1; color: var(--accent); }
    .banner-rev-lbl { font-size: 9px; font-weight: 600; letter-spacing: 0.06em; text-transform: uppercase; color: var(--sub); margin-top: 2px; }

    /* ===== CONTENT ===== */
    .wrapper { width: 100%; max-width: 1360px; margin: 0 auto; padding: 18px 24px 26px; flex: 1; }

    .alert-green { background: var(--green-soft); border: 1px solid var(--green); color: var(--green); font-size: 12px; padding: 9px 13px; border-radius: 8px; margin-bottom: 14px; font-weight: 600; }
    .alert-amber { background: var(--amber-soft); border: 1px solid var(--amber); color: var(--amber); font-size: 12px; padding: 9px 13px; border-radius: 8px; margin-bottom: 14px; font-weight: 600; }

    /* Stats */
    .stats-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px; margin-bottom: 16px; }
    .scard { background: var(--card); border: 1px solid var(--border); border-radius: 10px; padding: 14px 16px; display: flex; align-items: center; gap: 12px; min-width: 0; box-shadow: var(--shadow-sm); transition: border-color 0.15s, background 0.2s; }
    .scard:hover { border-color: var(--border2); }
    .scard-icon { width: 40px; height: 40px; border-radius: 9px; display: flex; align-items: center; justify-content: center; font-size: 18px; flex-shrink: 0; }
    .scard-icon.ic-blue { background: var(--blue-soft); }
    .scard-icon.ic-green { background: var(--green-soft); }
    .scard-icon.ic-amber { background: var(--amber-soft); }
    .scard-icon.ic-red { background: var(--red-soft); }
    .scard-copy { min-width: 0; }
    .scard-val { font-size: 23px; font-weight: 800; letter-spacing: -0.6px; line-height: 1.05; color: var(--accent); }
    .scard-lbl { font-size: 11.5px; color: var(--muted); margin-top: 2px; font-weight: 600; }
    .scard-note { font-size: 10px; color: var(--sub); margin-top: 1px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }

    /* Layout */
    .two-col { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); align-items: start; gap: 12px; margin-bottom: 12px; }
    .full-col { margin-bottom: 0; }

    /* Sections */
    .section { background: var(--card); border: 1px solid var(--border); border-radius: 10px; overflow: hidden; min-width: 0; box-shadow: var(--shadow-sm); }
    .section-head { padding: 11px 16px; border-bottom: 1px solid var(--border); display: flex; align-items: center; justify-content: space-between; gap: 10px; background: var(--panel); }
    .section-title { font-size: 12.5px; font-weight: 700; letter-spacing: 0.1px; }
    .section-link { font-size: 10.5px; font-weight: 700; color: var(--accent); text-decoration: none; white-space: nowrap; }
    .section-link:hover { color: var(--accent-hover); text-decoration: underline; }
    .section-body { padding: 0 16px 12px; min-width: 0; }
    .section-body.tight { padding-top: 2px; }
    .section-empty { padding: 24px 16px; text-align: center; font-size: 12px; color: var(--sub); }

    /* Pills */
    .pill { display: inline-block; font-size: 9.5px; font-weight: 700; padding: 3px 7px; border-radius: 5px; white-space: nowrap; }
    .pill.active { background: var(--green-soft); color: var(--green); }
    .pill.expired { background: var(--red-soft); color: var(--red); }
    .pill.basic { background: var(--panel); color: var(--sub); border: 1px solid var(--border); }

    /* Tables */
    table { width: 100%; border-collapse: collapse; }
    thead th { text-align: left; padding: 10px 0 8px; font-size: 9.5px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.08em; color: var(--sub); border-bottom: 1px solid var(--border); }
    tbody td { padding: 9px 0; font-size: 12px; border-bottom: 1px solid var(--border); color: var(--muted); vertical-align: middle; }
    tbody tr:last-child td { border-bottom: none; }
    tbody tr:hover td { background: var(--panel); }
    .td-member { min-width: 0; overflow: hidden; }
    .td-name { font-weight: 600; font-size: 12.5px; color: var(--text); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .td-email { font-size: 10.5px; color: var(--sub); margin-top: 1px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .members-empty { text-align: center; color: var(--sub); padding: 18px 0; }

    /* Activity feed */
    .act-row { display: flex; align-items: center; gap: 10px; padding: 10px 0; border-bottom: 1px solid var(--border); min-width: 0; }
    .act-row:last-child { border-bottom: none; }
    .act-dot { width: 7px; height: 7px; border-radius: 50%; background: var(--green); flex-shrink: 0; box-shadow: 0 0 6px rgba(22, 163, 74, 0.4); }
    .act-dot.pulse { animation: dotpulse 1.8s infinite; }
    .act-dot.out { background: var(--sub); box-shadow: none; }
    @keyframes dotpulse { 0%, 100% { opacity: 1; } 50% { opacity: 0.35; } }
    .act-info { flex: 1; min-width: 0; }
    .act-name { font-size: 12.5px; font-weight: 600; color: var(--text); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .act-desc { font-size: 10.5px; color: var(--sub); margin-top: 1px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .act-right { text-align: right; flex-shrink: 0; }
    .act-amount { font-size: 12.5px; font-weight: 700; color: var(--accent); }
    .act-amount.is-info { color: var(--blue); }
    .act-amount.is-violet { color: var(--violet); }
    .act-time { font-size: 9.5px; color: var(--sub); margin-top: 2px; }

    /* Revenue */
    .rev-row { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 11px 0; border-bottom: 1px solid var(--border); font-size: 12.5px; }
    .rev-row:last-child { border-bottom: none; }
    .rev-row.is-total { font-weight: 700; }
    .rev-label { color: var(--muted); }
    .rev-label.is-strong { color: var(--text); }
    .rev-val { font-weight: 700; }
    .rev-accent { color: var(--accent); }
    .rev-success { color: var(--green); font-size: 14px; }

    /* Check-out */
    .checkout-form { margin: 0; }
    .btn-out { background: transparent; color: var(--red); border: 1px solid var(--red); border-radius: 7px; padding: 5px 10px; font-size: 10.5px; font-weight: 700; font-family: var(--font); cursor: pointer; transition: background 0.15s, color 0.15s, border-color 0.15s; flex-shrink: 0; }
    .btn-out:hover { background: var(--red); border-color: var(--red); color: #fff; }

    /* ===== RESPONSIVE ===== */
    .td-name, .td-email { overflow-wrap: anywhere; }
    @media (max-width: 1100px) { .stats-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
    @media (max-width: 900px) { .two-col { grid-template-columns: 1fr; } }
    @media (max-width: 1024px) {
      .topbar { z-index: 210; }
      .sidebar { top: calc(var(--top-h) + env(safe-area-inset-top)); width: min(272px, 86vw); z-index: 200; padding-bottom: env(safe-area-inset-bottom); box-shadow: 16px 0 40px rgba(15, 23, 42, 0.18); }
      body.nav-open .sidebar { transform: translateX(0); }
      body.nav-open { overflow: hidden; }
      .backdrop { top: calc(var(--top-h) + env(safe-area-inset-top)); z-index: 190; }
      .backdrop.show { opacity: 1; pointer-events: auto; }
      .main { margin-left: 0 !important; }
      .wrapper { padding: 15px max(14px, env(safe-area-inset-right)) max(24px, env(safe-area-inset-bottom)) max(14px, env(safe-area-inset-left)); }
      .page-header-inner { padding: 15px max(16px, env(safe-area-inset-right)) 15px max(16px, env(safe-area-inset-left)); }
      .side-link { min-height: 42px; padding: 10px 11px; }
      .side-logout { padding: 10px; }
      .btn-out { min-height: 40px; padding: 7px 14px; font-size: 11px; }
      .nav-toggle { width: 38px; height: 38px; }
    }
    @media (max-width: 768px) {
      .banner-title { font-size: 21px; }
      .page-header-inner { gap: 12px; }
    }
    @media (max-width: 700px) {
      .page-header-inner { flex-wrap: wrap; }
      .banner-right { width: 100%; }
      .revenue-chip { min-width: 0; display: flex; align-items: center; justify-content: space-between; gap: 10px; padding: 7px 11px; text-align: left; }
      .banner-rev-lbl { margin-top: 0; }
    }
    @media (max-width: 600px) {
      .stats-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; margin-bottom: 12px; }
      .scard { padding: 12px; gap: 9px; }
      .scard-icon { width: 34px; height: 34px; font-size: 15px; border-radius: 8px; }
      .scard-val { font-size: 20px; }
      .scard-lbl { font-size: 10.5px; }
      .scard-note { font-size: 9.5px; }
      .section-head { padding: 10px 13px; }
      .section-body { padding: 0 13px 10px; }
      .act-row { flex-wrap: wrap; }
      .act-row form { flex-basis: 100%; }
      .btn-out { width: 100%; }
      .banner-sub { font-size: 11.5px; }
    }
    @media (max-width: 560px) {
      .members-table thead { display: none; }
      .members-table tbody tr { display: grid; grid-template-columns: 1fr auto; align-items: center; gap: 2px 12px; padding: 10px 0; border-bottom: 1px solid var(--border); }
      .members-table tbody tr:last-child { border-bottom: none; }
      .members-table tbody td { padding: 0; border: none; font-size: 11.5px; }
      .members-table td:first-child { grid-column: 1 / -1; }
      .members-table td:nth-child(2) { color: var(--sub); }
      .members-table td:nth-child(2)::before { content: "Joined "; font-weight: 600; }
      .members-table td:nth-child(3) { grid-column: 2; grid-row: 2; text-align: right; }
      .members-table tbody tr:hover td { background: transparent; }
      .members-table td[colspan] { grid-column: 1 / -1; text-align: center; padding: 16px 0; }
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
      .stats-grid { grid-template-columns: 1fr; }
    }
  </style>
</head>
<body>

<!-- SIDEBAR DRAWER -->
<aside class="sidebar" id="sidebar">
  <a href="admin.php" class="side-brand">
    <div class="side-logo">FX</div>
    <div class="side-brand-text">FitX <span>Admin</span></div>
  </a>
  <nav class="side-nav">
    <div class="side-group-label">Main</div>
    <a href="admin.php" class="side-link active"><span class="side-ico" aria-hidden="true">⊞</span> Dashboard</a>

    <?php if ($can_members || $can_payments): ?>
    <div class="side-group-label">Membership &amp; Sales</div>
    <?php if ($can_members): ?>
    <a href="all_members.php" class="side-link"><span class="side-ico" aria-hidden="true">👥</span> Members</a>
    <?php endif; ?>
    <?php if ($can_payments): ?>
    <a href="payments.php" class="side-link"><span class="side-ico" aria-hidden="true">💳</span> Payments</a>
    <?php endif; ?>
    <?php endif; ?>

    <?php if ($can_checkins): ?>
    <div class="side-group-label">Access &amp; Hardware</div>
    <a href="admin_access_codes.php" class="side-link"><span class="side-ico" aria-hidden="true">🔑</span> Access Codes</a>
    <a href="admin_enroll_rfid.php" class="side-link"><span class="side-ico" aria-hidden="true">🏷️</span> Enroll RFID</a>
    <a href="admin_checkin.php" class="side-link"><span class="side-ico" aria-hidden="true">🚪</span> Check-In Kiosk</a>
    <?php endif; ?>

    <?php if ($can_reports || staff_can_access('settings')): ?>
    <div class="side-group-label">System</div>
    <?php if ($can_reports): ?>
    <a href="analytics.php" class="side-link"><span class="side-ico" aria-hidden="true">📊</span> Analytics</a>
    <?php endif; ?>
    <?php if (staff_can_access('settings')): ?>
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

<!-- TOP BAR -->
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

<!-- PAGE HEADER (solid, no banner image) -->
<div class="page-header">
  <div class="page-header-inner">
    <div class="page-header-copy">
      <div class="banner-eyebrow"><?= $is_admin ? 'Admin Control Panel' : 'Staff Control Panel' ?></div>
      <h1 class="banner-title">FitX Training Club</h1>
      <div class="banner-sub">Welcome back, <strong><?= htmlspecialchars($admin_name) ?></strong> &mdash; <?= date('l, F j, Y') ?></div>
    </div>
    <?php if ($can_reports): ?>
    <div class="banner-right">
      <div class="revenue-chip">
        <div class="banner-rev-val">₱<?= number_format($rev_total, 0) ?></div>
        <div class="banner-rev-lbl">Revenue this month</div>
      </div>
    </div>
    <?php endif; ?>
  </div>
</div>

<div class="wrapper">

  <?php if (isset($_GET['out'])): ?>
    <?php if ($_GET['out'] === '1'): ?>
      <div class="alert-green">Member checked out.</div>
    <?php else: ?>
      <div class="alert-amber">That member had no open check-in.</div>
    <?php endif; ?>
  <?php endif; ?>

  <?php if (isset($_GET['restricted'])): ?>
    <div class="alert-amber" role="alert"><strong>Access Restricted.</strong> You do not have permission to open that section. Ask an administrator to enable it in Staff Permissions.</div>
  <?php endif; ?>

  <!-- Stats -->
  <div class="stats-grid" id="live-stats">
    <?php if ($can_members): ?>
    <div class="scard">
      <div class="scard-icon ic-blue">👥</div>
      <div class="scard-copy">
        <div class="scard-val"><?= $total_members ?></div>
        <div class="scard-lbl">Total Members</div>
        <div class="scard-note">Registered accounts</div>
      </div>
    </div>
    <?php endif; ?>
    <?php if ($can_checkins): ?>
    <div class="scard">
      <div class="scard-icon ic-green">🟢</div>
      <div class="scard-copy">
        <div class="scard-val"><?= $active_now ?></div>
        <div class="scard-lbl">Active Now</div>
        <div class="scard-note">Currently in the gym</div>
      </div>
    </div>
    <div class="scard">
      <div class="scard-icon ic-amber">🚪</div>
      <div class="scard-copy">
        <div class="scard-val"><?= $checked_in_today ?></div>
        <div class="scard-lbl">Checked In Today</div>
        <div class="scard-note">Unique visits · <?= $checked_out_today ?> checked out</div>
      </div>
    </div>
    <?php endif; ?>
    <?php if ($can_payments): ?>
    <div class="scard">
      <div class="scard-icon ic-red">⏳</div>
      <div class="scard-copy">
        <div class="scard-val"><?= $pending_payments ?></div>
        <div class="scard-lbl">Pending Payments</div>
        <div class="scard-note"><?= $pending_payments > 0 ? 'Awaiting verification' : 'All clear' ?></div>
      </div>
    </div>
    <?php endif; ?>
  </div>

  <!-- Two columns -->
  <?php if ($can_payments || $can_checkins): ?>
  <div class="two-col">

    <!-- Recent Payments feed -->
    <?php if ($can_payments): ?>
    <div class="section">
      <div class="section-head">
        <span class="section-title">Recent Payments</span>
        <a href="payments.php" class="section-link">View all →</a>
      </div>
      <?php if (empty($recent_payments)): ?>
        <div class="section-empty">No payments yet.</div>
      <?php else: ?>
      <div class="section-body tight">
        <?php foreach ($recent_payments as $act): ?>
        <div class="act-row">
          <div class="act-dot"></div>
          <div class="act-info">
            <div class="act-name"><?= htmlspecialchars($act['full_name']) ?></div>
            <div class="act-desc"><?= htmlspecialchars($act['description']) ?></div>
          </div>
          <div class="act-right">
            <div class="act-amount">₱<?= number_format((float)$act['amount'], 0) ?></div>
            <div class="act-time"><span class="ago" data-age="<?= age_secs($act['paid_at']) ?>"><?= time_ago($act['paid_at']) ?></span></div>
          </div>
        </div>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
    </div>
    <?php endif; ?>

    <!-- Currently Checked In -->
    <?php if ($can_checkins): ?>
    <div class="section" id="live-active">
      <div class="section-head">
        <span class="section-title">Currently Checked In</span>
        <a href="admin_checkin.php" class="section-link">Kiosk →</a>
      </div>
      <?php if (empty($currently_active)): ?>
        <div class="section-empty">No one is checked in right now.</div>
      <?php else: ?>
      <div class="section-body tight">
        <?php foreach ($currently_active as $ca): ?>
        <div class="act-row">
          <div class="act-dot pulse"></div>
          <div class="act-info">
            <div class="act-name"><?= htmlspecialchars($ca['full_name']) ?></div>
            <div class="act-desc">In since <?= date('g:i A', strtotime($ca['checked_in_at'])) ?></div>
          </div>
          <div class="act-right">
            <div class="act-amount is-info"><span class="dur" data-min="<?= (int)$ca['minutes_inside'] ?>"><?= duration_label($ca['minutes_inside']) ?></span></div>
            <div class="act-time">inside</div>
          </div>
          <form method="post" onsubmit="return confirm('Check this member out now?');" class="checkout-form">
            <input type="hidden" name="action" value="checkout">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
            <input type="hidden" name="user_id" value="<?= (int)$ca['user_id'] ?>">
            <button type="submit" class="btn-out">Check out</button>
          </form>
        </div>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
    </div>
    <?php endif; ?>

  </div>
  <?php endif; ?>

  <!-- Recent Check-Outs + Revenue -->
  <?php if ($can_checkins || $can_reports): ?>
  <div class="two-col">

    <?php if ($can_checkins): ?>
    <div class="section">
      <div class="section-head">
        <span class="section-title">Recent Check-Outs</span>
        <span class="pill basic"><?= $checked_out_today ?> today</span>
      </div>
      <?php if (empty($recent_checkouts)): ?>
        <div class="section-empty">No check-outs yet.</div>
      <?php else: ?>
      <div class="section-body tight">
        <?php foreach ($recent_checkouts as $co): ?>
        <div class="act-row">
          <div class="act-dot out"></div>
          <div class="act-info">
            <div class="act-name"><?= htmlspecialchars($co['full_name']) ?></div>
            <div class="act-desc">In <?= date('g:i A', strtotime($co['checked_in_at'])) ?> &rarr; Out <?= date('g:i A', strtotime($co['checked_out_at'])) ?></div>
          </div>
          <div class="act-right">
            <div class="act-amount is-violet"><?= duration_label($co['minutes_stayed']) ?></div>
            <div class="act-time"><span class="ago" data-age="<?= age_secs($co['checked_out_at']) ?>"><?= time_ago($co['checked_out_at']) ?></span></div>
          </div>
        </div>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
    </div>
    <?php endif; ?>

  <?php if ($can_reports): ?>
  <div class="section">
    <div class="section-head">
      <span class="section-title">Revenue Summary — <?= date('F Y') ?></span>
    </div>
    <div class="section-body tight">
      <div class="rev-row">
        <span class="rev-label">Payments This Month</span>
        <span class="rev-val rev-accent">₱<?= number_format($rev_total, 0) ?></span>
      </div>
      <div class="rev-row is-total">
        <span class="rev-label is-strong">Total Verified</span>
        <span class="rev-val rev-success">₱<?= number_format($rev_total, 0) ?></span>
      </div>
    </div>
  </div>
  <?php endif; ?>

  </div>
  <?php endif; ?>

  <!-- All Members -->
  <?php if ($can_members): ?>
  <div class="section full-col">
    <div class="section-head">
      <span class="section-title">All Members</span>
      <span class="pill basic"><?= count($all_members) ?> total</span>
    </div>
    <div class="section-body">
      <table class="members-table">
        <thead><tr><th>Member</th><th>Joined</th><th>Status</th></tr></thead>
        <tbody>
          <?php if (empty($all_members)): ?>
            <tr><td colspan="3" class="members-empty">No members yet.</td></tr>
          <?php else: foreach ($all_members as $m):
            $is_active = $m['expires_at'] && strtotime($m['expires_at']) >= time();
          ?>
         <tr>
            <td>
              <div class="td-member">
                <div class="td-name"><?= htmlspecialchars($m['full_name']) ?></div>
                <div class="td-email"><?= htmlspecialchars($m['email']) ?></div>
              </div>
            </td>
            <td><?= date('M j, Y', strtotime($m['created_at'])) ?></td>
            <td><span class="pill <?= $is_active ? 'active' : 'expired' ?>"><?= $is_active ? 'Active' : 'Expired' ?></span></td>
          </tr>
          <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
  </div>
  <?php endif; ?>

</div><!-- /.main -->

<script>
// Theme toggle: light by default, remembers the user's choice.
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

// Collapsible sidebar drawer (desktop shrink + mobile slide-over).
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

// Keeps the "x min ago" labels and the inside-duration counters live.
(function () {
  var t0 = Date.now();
  function ago(s) {
    if (s < 60) return 'just now';
    if (s < 3600) return Math.floor(s / 60) + ' min ago';
    if (s < 86400) return Math.floor(s / 3600) + ' hr ago';
    var d = Math.floor(s / 86400);
    return d + ' day' + (d > 1 ? 's' : '') + ' ago';
  }
  function dur(m) { return m < 60 ? m + 'm' : Math.floor(m / 60) + 'h ' + (m % 60) + 'm'; }
  function base(e) { return (Date.now() - (+e.dataset.t || t0)) / 1000; }
  function tick() {
    document.querySelectorAll('.ago').forEach(function (e) {
      var s = (+e.dataset.age) + base(e);
      if (s < 604800) e.textContent = ago(s);
    });
    document.querySelectorAll('.dur').forEach(function (e) {
      e.textContent = dur(Math.floor(((+e.dataset.min * 60) + base(e)) / 60));
    });
  }
  window.fitxTick = tick;
  setInterval(tick, 15000);
  tick();
})();

// Live dashboard refresh (stats + currently checked-in list).
(function () {
  var REFRESH_MS = 10000, busy = false;
  function ids(el) {
    var l = Array.prototype.map.call(el.querySelectorAll('input[name="user_id"]'), function (i) { return i.value; });
    return l.join(',') + '|' + (el.querySelector('.section-empty') ? 'empty' : '');
  }
  function refresh() {
    if (busy || document.hidden) return;
    busy = true;
    fetch(location.pathname, { credentials: 'same-origin', cache: 'no-store' })
      .then(function (r) { return r.ok ? r.text() : ''; })
      .then(function (html) {
        if (!html) return;
        var doc = new DOMParser().parseFromString(html, 'text/html');
        var nS = doc.getElementById('live-stats'), nA = doc.getElementById('live-active');
        var cS = document.getElementById('live-stats'), cA = document.getElementById('live-active');
        if (nS && cS && cS.textContent !== nS.textContent) cS.innerHTML = nS.innerHTML;
        if (nA && cA && ids(cA) !== ids(nA)) {
          cA.innerHTML = nA.innerHTML;
          var now = Date.now();
          cA.querySelectorAll('.dur, .ago').forEach(function (e) { e.dataset.t = now; });
          if (window.fitxTick) window.fitxTick();
        }
      })
      .catch(function () {})
      .then(function () { busy = false; });
  }
  setInterval(refresh, REFRESH_MS);
  document.addEventListener('visibilitychange', function () { if (!document.hidden) refresh(); });
})();
</script>
</body>
</html>