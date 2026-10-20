<?php
require_once 'config.php';
if (!isset($_SESSION['user_id'])) { header('Location: index.php'); exit; }
if ($_SESSION['role'] !== 'admin') { header('Location: index.php'); exit; }

require_once 'visit_helpers.php';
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
$conn->close();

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
<html lang="en">
<head>
  <meta charset="UTF-8"/>
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover"/>
  <meta name="theme-color" content="#0d0d0d"/>
  <meta name="apple-mobile-web-app-capable" content="yes"/>
  <meta name="apple-mobile-web-app-status-bar-style" content="black"/>
  <title>FitX Admin — Dashboard</title>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet"/>
  <style>
    *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
    :root {
      --bg:       #0d0d0d;
      --surface:  #141414;
      --card:     #1a1a1a;
      --border:   #252525;
      --border2:  #303030;
      --text:     #f0f0f0;
      --sub:      #666;
      --muted:    #999;
      --red:      #dc2626;
      --red-dim:  rgba(220,38,38,0.12);
      --red-mid:  #b91c1c;
      --green:    #16a34a;
      --green-dim:rgba(22,163,74,0.12);
      --blue:     #2563eb;
      --blue-dim: rgba(37,99,235,0.12);
      --amber:    #d97706;
      --amber-dim:rgba(217,119,6,0.12);
      --font:     'Inter', sans-serif;
      --nav-h:    56px;
      --banner-h: 180px;
    }
    body { font-family: var(--font); background: var(--bg); color: var(--text); min-height: 100vh; }

    /* SIDEBAR */
    .sidebar { position: fixed; top: 0; left: 0; width: 240px; height: 100vh; background: var(--surface); border-right: 1px solid var(--border); z-index: 200; display: flex; flex-direction: column; }
    .side-brand { display: flex; align-items: center; gap: 10px; text-decoration: none; padding: 18px 18px 14px; flex-shrink: 0; }
    .side-logo { width: 32px; height: 32px; border-radius: 6px; background: var(--red); display: flex; align-items: center; justify-content: center; font-weight: 700; font-size: 13px; color: #fff; flex-shrink: 0; }
    .side-brand-text { font-size: 14px; font-weight: 700; color: var(--text); }
    .side-brand-text span { color: var(--red); }
    .side-nav { flex: 1; padding: 4px 12px; display: flex; flex-direction: column; gap: 2px; overflow-y: auto; }
    .side-group-label { font-size: 11px; font-weight: 700; letter-spacing: 0.05em; text-transform: uppercase; color: #888888; padding: 0 12px; margin-top: 16px; margin-bottom: 6px; user-select: none; }
    .side-group-label:first-child { margin-top: 4px; }
    .side-link { display: flex; align-items: center; gap: 9px; padding: 9px 12px; border-radius: 0 6px 6px 0; font-size: 13px; font-weight: 500; color: var(--muted); text-decoration: none; border-left: 3px solid transparent; transition: all 0.15s; white-space: nowrap; }
    .side-link:hover { background: var(--card); color: var(--text); }
    .side-link.active { background: var(--red-dim); color: var(--red); font-weight: 600; border-left-color: var(--red); }
    .side-bottom { border-top: 1px solid var(--border); padding: 14px; flex-shrink: 0; }
    .side-chip { display: flex; align-items: center; gap: 8px; background: var(--card); border: 1px solid var(--border2); border-radius: 20px; padding: 4px 12px 4px 5px; margin-bottom: 8px; min-width: 0; }
    .side-avatar { width: 24px; height: 24px; border-radius: 50%; background: var(--red); color: #fff; font-size: 11px; font-weight: 700; display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
    .side-name { font-size: 12px; font-weight: 600; color: var(--text); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .side-logout { display: block; text-align: center; font-size: 12px; color: var(--sub); text-decoration: none; padding: 6px 9px; border-radius: 5px; border: 1px solid var(--border); transition: all 0.15s; }
    .side-logout:hover { color: var(--text); border-color: var(--border2); }

    /* MAIN */
    .main { margin-left: 240px; min-height: 100vh; }

    /* BANNER */
    .banner { position: relative; height: var(--banner-h); overflow: hidden; border-bottom: 1px solid var(--border); }
    .banner-img { width: 100%; height: 100%; object-fit: cover; opacity: 0.4; display: block; }
    .banner-overlay { position: absolute; inset: 0; background: linear-gradient(to right, rgba(13,13,13,0.88) 0%, rgba(13,13,13,0.5) 55%, rgba(13,13,13,0.15) 100%); }
    .banner-content { position: absolute; inset: 0; display: flex; align-items: center; justify-content: space-between; padding: 0 40px; }
    .banner-eyebrow { font-size: 10px; font-weight: 700; letter-spacing: 2px; text-transform: uppercase; color: var(--red); margin-bottom: 7px; }
    .banner-title { font-size: 28px; font-weight: 700; letter-spacing: -0.5px; line-height: 1.1; }
    .banner-sub { font-size: 13px; color: var(--muted); margin-top: 6px; }
    .banner-right { text-align: right; }
    .banner-rev-val { font-size: 26px; font-weight: 700; color: var(--text); line-height: 1; }
    .banner-rev-lbl { font-size: 11px; color: var(--sub); margin-top: 3px; }

    /* MAIN */
    .wrapper { max-width: 1400px; margin: 0 auto; padding: 28px 32px; }
    .alert-green { background: var(--green-dim); border: 1px solid rgba(22,163,74,0.2); color: #4ade80; font-size: 13px; padding: 10px 16px; border-radius: 7px; margin-bottom: 20px; font-weight: 500; }

    /* Stats */
    .stats-grid { display: grid; grid-template-columns: repeat(4,1fr); gap: 12px; margin-bottom: 24px; }
    .scard { background: var(--card); border: 1px solid var(--border); border-radius: 8px; padding: 18px 20px; display: flex; align-items: center; gap: 14px; transition: border-color 0.15s; }
    .scard:hover { border-color: var(--border2); }
    .scard-icon { width: 44px; height: 44px; border-radius: 10px; display: flex; align-items: center; justify-content: center; font-size: 20px; flex-shrink: 0; }
    .scard-icon.ic-blue  { background: var(--blue-dim); }
    .scard-icon.ic-green { background: var(--green-dim); }
    .scard-icon.ic-amber { background: var(--amber-dim); }
    .scard-icon.ic-red   { background: var(--red-dim); }
    .scard-val { font-size: 26px; font-weight: 700; letter-spacing: -0.5px; line-height: 1; }
    .scard-lbl { font-size: 12px; color: var(--sub); margin-top: 3px; font-weight: 500; }
    .scard-note { font-size: 11px; color: var(--muted); margin-top: 2px; }

    /* Layout */
    .two-col { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; margin-bottom: 14px; }
    .full-col { margin-bottom: 14px; }

    /* Section */
    .section { background: var(--card); border: 1px solid var(--border); border-radius: 8px; overflow: hidden; }
    .section-head { padding: 13px 20px; border-bottom: 1px solid var(--border); display: flex; align-items: center; justify-content: space-between; background: rgba(255,255,255,0.018); }
    .section-title { font-size: 13px; font-weight: 700; }
    .section-body { padding: 0 20px 16px; }
    .section-empty { padding: 28px 20px; text-align: center; font-size: 13px; color: var(--sub); }

    /* Pills */
    .pill { display: inline-block; font-size: 10px; font-weight: 700; padding: 3px 8px; border-radius: 4px; }
    .pill.active   { background: var(--green-dim); color: #4ade80; }
    .pill.expired  { background: var(--red-dim);   color: #f87171; }
    .pill.basic    { background: var(--border);    color: var(--sub); }

    /* Tables */
    table { width: 100%; border-collapse: collapse; }
    thead th { text-align: left; padding: 12px 0 10px; font-size: 10px; font-weight: 700; text-transform: uppercase; letter-spacing: 1px; color: var(--sub); border-bottom: 1px solid var(--border); }
    tbody td { padding: 11px 0; font-size: 13px; border-bottom: 1px solid var(--border); color: var(--muted); vertical-align: middle; }
    tbody tr:last-child td { border-bottom: none; }
    tbody tr:hover td { background: rgba(255,255,255,0.01); }
    .td-name { font-weight: 600; font-size: 13px; color: var(--text); }
    .td-email { font-size: 11px; color: var(--sub); margin-top: 1px; }

    /* Activity feed (shared by payments + currently-active lists) */
    .act-row { display: flex; align-items: center; gap: 12px; padding: 11px 0; border-bottom: 1px solid var(--border); }
    .act-row:last-child { border-bottom: none; }
    .act-dot { width: 8px; height: 8px; border-radius: 50%; background: #4ade80; flex-shrink: 0; box-shadow: 0 0 6px rgba(74,222,128,0.5); }
    .act-dot.pulse { animation: dotpulse 1.8s infinite; }
    @keyframes dotpulse { 0%,100% { opacity:1; } 50% { opacity:0.35; } }
    .act-info { flex: 1; min-width: 0; }
    .act-name { font-size: 13px; font-weight: 600; color: var(--text); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .act-desc { font-size: 11px; color: var(--sub); margin-top: 1px; }
    .act-right { text-align: right; flex-shrink: 0; }
    .act-amount { font-size: 13px; font-weight: 700; color: #4ade80; }
    .act-time { font-size: 10px; color: var(--sub); margin-top: 2px; }

    /* Revenue */
    .rev-row { display: flex; align-items: center; justify-content: space-between; padding: 12px 0; border-bottom: 1px solid var(--border); font-size: 13px; }
    .rev-row:last-child { border-bottom: none; }
    .rev-label { color: var(--muted); }
    .rev-val { font-weight: 600; }

    /* Check-out */
    .act-dot.out { background: #666; box-shadow: none; }
    .btn-out { background: transparent; color: #f87171; border: 1px solid rgba(220,38,38,0.4); border-radius: 6px; padding: 5px 10px; font-size: 11px; font-weight: 700; font-family: var(--font); cursor: pointer; transition: all 0.15s; flex-shrink: 0; }
    .btn-out:hover { background: var(--red-dim); border-color: var(--red); color: #fff; }
    .alert-amber { background: var(--amber-dim); border: 1px solid rgba(217,119,6,0.25); color: #fbbf24; font-size: 13px; padding: 10px 16px; border-radius: 7px; margin-bottom: 20px; font-weight: 500; }

    /* ===== RESPONSIVE (iPhone / iPad) ===== */
    html { -webkit-text-size-adjust: 100%; }
    .topbar, .backdrop { display: none; }
    .section-body { overflow-x: auto; -webkit-overflow-scrolling: touch; }
    .td-name, .td-email { overflow-wrap: anywhere; }
    @supports (height: 100dvh) { body, .main { min-height: 100dvh; } .sidebar { height: 100dvh; } }
    @media (max-width: 1100px) { .stats-grid { grid-template-columns: 1fr 1fr !important; } }
    @media (max-width: 900px)  { .two-col { grid-template-columns: 1fr !important; } }
    @media (max-width: 1024px) {
      .topbar { display: flex !important; align-items: center; gap: 12px; position: sticky; top: 0; z-index: 150; height: calc(var(--nav-h) + env(safe-area-inset-top)); padding: env(safe-area-inset-top) max(14px, env(safe-area-inset-right)) 0 max(14px, env(safe-area-inset-left)); background: var(--surface); border-bottom: 1px solid var(--border); }
      .nav-toggle { width: 44px; height: 44px; flex-shrink: 0; display: flex; align-items: center; justify-content: center; border-radius: 8px; border: 1px solid var(--border2); background: var(--card); color: var(--text); font-size: 20px; line-height: 1; cursor: pointer; -webkit-tap-highlight-color: transparent; }
      .topbar-brand { display: flex; align-items: center; gap: 10px; text-decoration: none; min-width: 0; flex: 1; }
      .topbar-title { font-size: 14px; font-weight: 700; color: var(--text); white-space: nowrap; }
      .topbar-title span { color: var(--red); }
      .topbar-avatar { width: 32px; height: 32px; border-radius: 50%; background: var(--red); color: #fff; font-size: 13px; font-weight: 700; display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
      .sidebar { position: fixed !important; top: 0 !important; left: 0 !important; width: min(280px, 85vw) !important; height: 100vh !important; z-index: 300 !important; transform: translateX(-100%) !important; visibility: hidden !important; display: block !important; border-right: 1px solid var(--border) !important; border-bottom: none !important; transition: transform .25s ease, visibility 0s linear .25s; padding-top: env(safe-area-inset-top); padding-bottom: env(safe-area-inset-bottom); }
      .sidebar.open { transform: translateX(0) !important; visibility: visible !important; transition: transform .25s ease, visibility 0s; box-shadow: 8px 0 32px rgba(0,0,0,.55); }
      .side-nav { overscroll-behavior: contain; -webkit-overflow-scrolling: touch; }
      .backdrop { display: block !important; position: fixed; inset: 0; z-index: 250; background: rgba(0,0,0,.6); opacity: 0; pointer-events: none; transition: opacity .25s ease; }
      .backdrop.show { opacity: 1; pointer-events: auto; }
      body.nav-open { overflow: hidden; }
      .main { margin-left: 0 !important; }
      .wrapper { padding: 22px max(16px, env(safe-area-inset-right)) 28px max(16px, env(safe-area-inset-left)) !important; }
      .banner-content { padding: 0 24px; }
      .side-link { min-height: 44px; padding: 12px 14px; }
      .side-logout { padding: 12px; }
      .btn-out { min-height: 44px; padding: 8px 16px; font-size: 12px; }
    }
    @media (max-width: 768px) { .banner-right { display: none; } }
    @media (max-width: 600px) {
      :root { --banner-h: 150px; }
      .stats-grid { grid-template-columns: repeat(2, 1fr) !important; gap: 10px; }
      .banner-content { padding: 0 18px; }
      .banner-title { font-size: 22px; }
      .banner-sub { font-size: 12px; }
      .scard { padding: 14px; gap: 10px; }
      .scard-icon { width: 36px; height: 36px; font-size: 17px; }
      .scard-val { font-size: 22px; }
      .section-head { padding: 12px 16px; }
      .section-body { padding: 0 16px 14px; }
      .act-row { flex-wrap: wrap; }
      .act-row form { flex-basis: 100%; }
      .btn-out { width: 100%; }
    }
  </style>
</head>
<body>

<!-- MOBILE TOP BAR (shown <=1024px; #navToggle opens the sidebar drawer) -->
<header class="topbar">
  <button type="button" class="nav-toggle" id="navToggle" aria-label="Open menu" aria-controls="sidebar" aria-expanded="false">&#9776;</button>
  <a href="admin.php" class="topbar-brand">
    <div class="side-logo">FX</div>
    <div class="topbar-title">FitX <span>Admin</span></div>
  </a>
  <div class="topbar-avatar"><?= strtoupper(substr($admin_name, 0, 1)) ?></div>
</header>
<div class="backdrop" id="navBackdrop"></div>

<!-- SIDEBAR -->
<aside class="sidebar" id="sidebar">
  <a href="admin.php" class="side-brand">
    <div class="side-logo">FX</div>
    <div class="side-brand-text">FitX <span>Admin</span></div>
  </a>
  <nav class="side-nav">
    <div class="side-group-label">Main</div>
    <a href="admin.php" class="side-link active">⊞ Dashboard</a>

    <div class="side-group-label">Membership &amp; Sales</div>
    <a href="all_members.php" class="side-link">👥 Members</a>
    <a href="payments.php" class="side-link">💳 Payments</a>

    <div class="side-group-label">Access &amp; Hardware</div>
    <a href="admin_access_codes.php" class="side-link">🔑 Access Codes</a>
    <a href="admin_enroll_rfid.php" class="side-link">🏷️ Enroll RFID</a>
    <a href="admin_checkin.php" class="side-link">🚪 Check-In Kiosk</a>

    <div class="side-group-label">System</div>
    <a href="analytics.php" class="side-link">📊 Analytics</a>
    <a href="settings.php" class="side-link">⚙️ Settings</a>
  </nav>
  <div class="side-bottom">
    <div class="side-chip">
      <div class="side-avatar"><?= strtoupper(substr($admin_name, 0, 1)) ?></div>
      <span class="side-name"><?= htmlspecialchars($admin_name) ?></span>
    </div>
    <a href="logout.php" class="side-logout">Log out</a>
  </div>
</aside>

<div class="main">

<!-- BANNER -->
<div class="banner">
  <img class="banner-img" src="equipment.jpg.jpg" alt="">
  <div class="banner-overlay"></div>
  <div class="banner-content">
    <div>
      <div class="banner-eyebrow">Admin Control Panel</div>
      <div class="banner-title">FitX Training Club</div>
      <div class="banner-sub">Welcome back, <?= htmlspecialchars($admin_name) ?> &mdash; <?= date('l, F j, Y') ?></div>
    </div>
    <div class="banner-right">
      <div class="banner-rev-val">₱<?= number_format($rev_total, 0) ?></div>
      <div class="banner-rev-lbl">Revenue this month</div>
    </div>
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

  <!-- Stats -->
  <div class="stats-grid" id="live-stats">
    <div class="scard">
      <div class="scard-icon ic-blue">👥</div>
      <div>
        <div class="scard-val" style="color:#60a5fa"><?= $total_members ?></div>
        <div class="scard-lbl">Total Members</div>
        <div class="scard-note">Registered accounts</div>
      </div>
    </div>
    <div class="scard">
      <div class="scard-icon ic-green">🟢</div>
      <div>
        <div class="scard-val" style="color:#4ade80"><?= $active_now ?></div>
        <div class="scard-lbl">Active Now</div>
        <div class="scard-note">Currently in the gym</div>
      </div>
    </div>
    <div class="scard">
      <div class="scard-icon ic-amber">🚪</div>
      <div>
        <div class="scard-val" style="color:#fbbf24"><?= $checked_in_today ?></div>
        <div class="scard-lbl">Checked In Today</div>
        <div class="scard-note">Unique visits · <?= $checked_out_today ?> checked out</div>
      </div>
    </div>
    <div class="scard">
      <div class="scard-icon ic-red">⏳</div>
      <div>
        <div class="scard-val" style="color:#f87171"><?= $pending_payments ?></div>
        <div class="scard-lbl">Pending Payments</div>
        <div class="scard-note"><?= $pending_payments > 0 ? 'Awaiting verification' : 'All clear' ?></div>
      </div>
    </div>
  </div>

  <!-- Two columns -->
  <div class="two-col">

    <!-- Recent Payments feed -->
    <div class="section">
      <div class="section-head">
        <span class="section-title">Recent Payments</span>
        <a href="payments.php" style="font-size:11px;color:#60a5fa;text-decoration:none;font-weight:600;">View all →</a>
      </div>
      <?php if (empty($recent_payments)): ?>
        <div class="section-empty">No payments yet.</div>
      <?php else: ?>
      <div class="section-body" style="padding-top:2px;">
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

    <!-- Currently Checked In -->
    <div class="section" id="live-active">
      <div class="section-head">
        <span class="section-title">Currently Checked In</span>
        <a href="admin_checkin.php" style="font-size:11px;color:#60a5fa;text-decoration:none;font-weight:600;">Kiosk →</a>
      </div>
      <?php if (empty($currently_active)): ?>
        <div class="section-empty">No one is checked in right now.</div>
      <?php else: ?>
      <div class="section-body" style="padding-top:2px;">
        <?php foreach ($currently_active as $ca): ?>
        <div class="act-row">
          <div class="act-dot pulse"></div>
          <div class="act-info">
            <div class="act-name"><?= htmlspecialchars($ca['full_name']) ?></div>
            <div class="act-desc">In since <?= date('g:i A', strtotime($ca['checked_in_at'])) ?></div>
          </div>
          <div class="act-right">
            <div class="act-amount" style="color:#60a5fa"><span class="dur" data-min="<?= (int)$ca['minutes_inside'] ?>"><?= duration_label($ca['minutes_inside']) ?></span></div>
            <div class="act-time">inside</div>
          </div>
          <form method="post" onsubmit="return confirm('Check this member out now?');" style="margin:0;">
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

  </div>

  <!-- Recent Check-Outs + Revenue -->
  <div class="two-col">

    <div class="section">
      <div class="section-head">
        <span class="section-title">Recent Check-Outs</span>
        <span class="pill basic"><?= $checked_out_today ?> today</span>
      </div>
      <?php if (empty($recent_checkouts)): ?>
        <div class="section-empty">No check-outs yet.</div>
      <?php else: ?>
      <div class="section-body" style="padding-top:2px;">
        <?php foreach ($recent_checkouts as $co): ?>
        <div class="act-row">
          <div class="act-dot out"></div>
          <div class="act-info">
            <div class="act-name"><?= htmlspecialchars($co['full_name']) ?></div>
            <div class="act-desc">In <?= date('g:i A', strtotime($co['checked_in_at'])) ?> &rarr; Out <?= date('g:i A', strtotime($co['checked_out_at'])) ?></div>
          </div>
          <div class="act-right">
            <div class="act-amount" style="color:#a78bfa"><?= duration_label($co['minutes_stayed']) ?></div>
            <div class="act-time"><span class="ago" data-age="<?= age_secs($co['checked_out_at']) ?>"><?= time_ago($co['checked_out_at']) ?></span></div>
          </div>
        </div>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
    </div>

  <div class="section">
    <div class="section-head">
      <span class="section-title">Revenue Summary — <?= date('F Y') ?></span>
    </div>
    <div class="section-body" style="padding-top:4px;">
      <div class="rev-row">
        <span class="rev-label">Payments This Month</span>
        <span class="rev-val" style="color:#60a5fa">₱<?= number_format($rev_total, 0) ?></span>
      </div>
      <div class="rev-row" style="font-weight:700;">
        <span style="color:var(--text)">Total Verified</span>
        <span class="rev-val" style="color:#4ade80;font-size:15px;">₱<?= number_format($rev_total, 0) ?></span>
      </div>
    </div>
  </div>

  </div>

  <!-- All Members -->
  <div class="section full-col">
    <div class="section-head">
      <span class="section-title">All Members</span>
      <span class="pill basic"><?= count($all_members) ?> total</span>
    </div>
    <div class="section-body">
      <table>
        <thead><tr><th>Member</th><th>Joined</th><th>Status</th></tr></thead>
        <tbody>
          <?php if (empty($all_members)): ?>
            <tr><td colspan="3" style="text-align:center;color:var(--sub);padding:20px 0;">No members yet.</td></tr>
          <?php else: foreach ($all_members as $m):
            $is_active = $m['expires_at'] && strtotime($m['expires_at']) >= time();
          ?>
         <tr>
            <td>
              <div style="min-width:0; overflow:hidden;">
                <div class="td-name" style="white-space:nowrap; overflow:hidden; text-overflow:ellipsis;"><?= htmlspecialchars($m['full_name']) ?></div>
                <div class="td-email" style="white-space:nowrap; overflow:hidden; text-overflow:ellipsis;"><?= htmlspecialchars($m['email']) ?></div>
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

</div><!-- /.main -->

<script>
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
</script>
<script>
(function () {
  var sb = document.getElementById('sidebar'), bd = document.getElementById('navBackdrop'), btn = document.getElementById('navToggle');
  if (!sb || !bd || !btn) return;
  function setOpen(o) {
    sb.classList.toggle('open', o); bd.classList.toggle('show', o);
    document.body.classList.toggle('nav-open', o);
    btn.setAttribute('aria-expanded', o ? 'true' : 'false');
  }
  btn.addEventListener('click', function () { setOpen(!sb.classList.contains('open')); });
  bd.addEventListener('click', function () { setOpen(false); });
  sb.addEventListener('click', function (e) { if (e.target.closest('a')) setOpen(false); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') setOpen(false); });
  window.addEventListener('resize', function () { if (window.innerWidth > 1024) setOpen(false); });
})();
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
        if (!nS || !nA || !cS || !cA) return;
        if (cS.textContent !== nS.textContent) cS.innerHTML = nS.innerHTML;
        if (ids(cA) !== ids(nA)) {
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