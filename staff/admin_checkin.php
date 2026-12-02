<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/guard.php';
staff_require_access('checkins');

// Staff-only, read-only JSON lookup for the kiosk result screen. Resolves the
// scanned card to its member so the confirmation screen can show the uploaded
// profile photo (users.photo_url) and membership tier. Prepared statement.
if (isset($_GET['lookup_photo'])) {
    header('Content-Type: application/json; charset=utf-8');
    $payload = ['success' => false, 'name' => '', 'photo_url' => '', 'tier' => ''];
    $lookup_card = isset($_GET['card']) && is_string($_GET['card']) ? trim($_GET['card']) : '';

    if ($lookup_card !== '') {
        $lookupStmt = $conn->prepare("SELECT full_name, photo_url, tier FROM users WHERE rfid_card_id = ? LIMIT 1");
        if ($lookupStmt) {
            $lookupStmt->bind_param("s", $lookup_card);
            $lookupStmt->execute();
            $lookupRow = $lookupStmt->get_result()->fetch_assoc();
            $lookupStmt->close();

            if ($lookupRow) {
                $photo = trim((string)($lookupRow['photo_url'] ?? ''));
                if ($photo !== '') {
                    if (preg_match('~^(?:https?:)?//~i', $photo) || substr($photo, 0, 1) === '/') {
                        // External URL (e.g. Google avatar) or site-absolute path.
                    } elseif (preg_match('~^[a-z0-9_\-./]+$~i', $photo) && strpos($photo, '..') === false) {
                        // Uploads are stored web-relative to the project root.
                        $photo = '../' . ltrim($photo, './');
                    } else {
                        $photo = '';
                    }
                }
                $payload = [
                    'success'   => true,
                    'name'      => (string)$lookupRow['full_name'],
                    'photo_url' => $photo,
                    'tier'      => (string)($lookupRow['tier'] ?? ''),
                ];
            }
        }
    }

    echo json_encode($payload);
    exit;
}

$admin_name = $_SESSION['full_name'] ?? 'Admin';
$can_members = staff_can_access('members');
$can_payments = staff_can_access('payments');
$can_reports = staff_can_access('reports');
$can_settings = staff_can_access('settings');
?>
<!DOCTYPE html>
<html lang="en" data-theme="dark">
<head>
  <meta charset="UTF-8"/>
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover"/>
  <meta name="theme-color" content="#1E1F22"/>
  <script>
    (function () {
      var t = 'dark';
      try { if (localStorage.getItem('fitx-admin-theme') === 'light') t = 'light'; } catch (e) {}
      document.documentElement.setAttribute('data-theme', t);
      var m = document.querySelector('meta[name="theme-color"]');
      if (m) m.setAttribute('content', t === 'dark' ? '#1E1F22' : '#F8F9FA');
    })();
  </script>
  <meta name="apple-mobile-web-app-capable" content="yes"/>
  <meta name="apple-mobile-web-app-status-bar-style" content="black"/>
  <title>FitX Admin — Check-In Kiosk</title>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet"/>
  <style>
    *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
    :root {
      --font: 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif;
      --bg:            #F8F9FA;
      --surface:       #FFFFFF;
      --card:          #FFFFFF;
      --panel:         #F8FAFC;
      --border:        #E2E8F0;
      --border2:       #CBD5E1;
      --text:          #0F172A;
      --sub:           #64748B;
      --muted:         #475569;
      --accent:        #FF5722;
      --accent-hover:  #E64A19;
      --accent-soft:   rgba(255, 87, 34, 0.10);
      --accent-border: rgba(255, 87, 34, 0.28);
      --red:           #DC2626;
      --red-soft:      rgba(220, 38, 38, 0.09);
      --green:         #16A34A;
      --green-soft:    rgba(22, 163, 74, 0.10);
      --green-border:  rgba(22, 163, 74, 0.28);
      --shadow-sm:     0 1px 2px rgba(15, 23, 42, 0.04);
      --kiosk-glow:    rgba(255, 87, 34, 0.06);
      --sidebar-w: 244px;
      --top-h: 56px;
      color-scheme: light;
    }
    html[data-theme="dark"] {
      --bg:            #1E1F22;
      --surface:       #2B2D31;
      --card:          #2B2D31;
      --panel:         #313338;
      --border:        #1E1F22;
      --border2:       #3F4147;
      --text:          #F2F3F5;
      --sub:           #949BA4;
      --muted:         #B5BAC1;
      --accent-hover:  #FF7043;
      --accent-soft:   rgba(255, 87, 34, 0.14);
      --accent-border: rgba(255, 87, 34, 0.40);
      --red:           #F23F43;
      --red-soft:      rgba(242, 63, 67, 0.14);
      --green:         #23A55A;
      --green-soft:    rgba(35, 165, 90, 0.14);
      --green-border:  rgba(35, 165, 90, 0.40);
      --shadow-sm:     0 1px 2px rgba(0, 0, 0, 0.18);
      --kiosk-glow:    rgba(255, 87, 34, 0.09);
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
    body.nav-open { overflow: hidden; }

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
    .side-brand-text { font-size: 14px; font-weight: 800; letter-spacing: -0.2px; color: var(--text); transition: color 0.2s ease; }
    .side-brand-text span { color: var(--accent); }
    .side-nav { flex: 1; padding: 2px 10px 10px; display: flex; flex-direction: column; gap: 2px; overflow-y: auto; overscroll-behavior: contain; -webkit-overflow-scrolling: touch; }
    .side-group-label { font-size: 9.5px; font-weight: 700; letter-spacing: 0.08em; text-transform: uppercase; color: var(--sub); padding: 0 10px; margin-top: 14px; margin-bottom: 5px; user-select: none; }
    .side-group-label:first-child { margin-top: 4px; }
    .side-link { display: flex; align-items: center; gap: 9px; padding: 8px 10px; border-radius: 7px; font-size: 12.5px; font-weight: 500; color: var(--muted); text-decoration: none; transition: background 0.15s, color 0.15s, box-shadow 0.15s; white-space: nowrap; -webkit-tap-highlight-color: transparent; }
    .side-link:hover { background: var(--accent-soft); color: var(--text); }
    .side-link.active { background: var(--accent); color: #fff; font-weight: 600; box-shadow: 0 5px 14px rgba(255, 87, 34, 0.25); }
    .side-ico { width: 18px; flex-shrink: 0; text-align: center; font-size: 14px; line-height: 1; }
    .side-bottom { border-top: 1px solid var(--border); padding: 11px 12px; flex-shrink: 0; }
    .side-chip { display: flex; align-items: center; gap: 8px; background: var(--panel); border: 1px solid var(--border); border-radius: 18px; padding: 4px 10px 4px 5px; margin-bottom: 7px; min-width: 0; transition: background-color 0.2s ease, border-color 0.2s ease; }
    .side-avatar, .topbar-avatar { width: 24px; height: 24px; border-radius: 50%; background: var(--accent); color: #fff; font-size: 10px; font-weight: 700; display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
    .side-name { font-size: 11.5px; font-weight: 600; color: var(--text); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; transition: color 0.2s ease; }
    .side-group-label { transition: color 0.2s ease; }
    .side-logout { display: block; text-align: center; font-size: 11.5px; color: var(--sub); text-decoration: none; padding: 6px 9px; border-radius: 6px; border: 1px solid var(--border); transition: color 0.15s, border-color 0.15s, background 0.15s; -webkit-tap-highlight-color: transparent; }
    .side-logout:hover { color: var(--red); border-color: var(--red); background: var(--red-soft); }
    .side-nav::-webkit-scrollbar { width: 5px; }
    .side-nav::-webkit-scrollbar-thumb { background: var(--border2); border-radius: 3px; }

    /* ===== MAIN SHELL ===== */
    .main { margin-left: 0; min-height: 100vh; display: flex; flex-direction: column; transition: margin-left 0.28s cubic-bezier(0.4, 0, 0.2, 1); }
    @media (min-width: 1025px) { body:not(.nav-collapsed) .main { margin-left: var(--sidebar-w); } }
    @supports (min-height: 100dvh) { .main { min-height: 100dvh; } }

    .topbar {
      position: sticky; top: 0; z-index: 220;
      display: flex; align-items: center; gap: 10px;
      height: calc(var(--top-h) + env(safe-area-inset-top));
      padding: env(safe-area-inset-top) max(16px, env(safe-area-inset-right)) 0 max(16px, env(safe-area-inset-left));
      background: var(--surface); border-bottom: 1px solid var(--border);
      flex-shrink: 0;
      transition: background-color 0.2s ease, border-color 0.2s ease;
    }
    .nav-toggle { width: 36px; height: 36px; flex-shrink: 0; display: flex; align-items: center; justify-content: center; border-radius: 8px; border: 1px solid var(--border); background: var(--panel); color: var(--text); font-size: 18px; line-height: 1; cursor: pointer; transition: border-color 0.15s, color 0.15s, background 0.15s; -webkit-tap-highlight-color: transparent; }
    .nav-toggle:hover { border-color: var(--accent-border); color: var(--accent); background: var(--accent-soft); }
    .topbar-brand { display: flex; align-items: center; gap: 9px; text-decoration: none; min-width: 0; }
    .topbar-brand-text { font-size: 13.5px; font-weight: 800; letter-spacing: -0.2px; color: var(--text); white-space: nowrap; transition: color 0.2s ease; }
    .topbar-brand-text span { color: var(--accent); }
    .topbar-spacer { flex: 1; }
    .topbar-actions { display: flex; align-items: center; gap: 10px; flex-shrink: 0; }
    .topbar-admin { display: flex; align-items: center; gap: 7px; min-width: 0; }
    .topbar-avatar { width: 30px; height: 30px; font-size: 12px; }
    .topbar-admin-name { font-size: 11.5px; font-weight: 600; color: var(--text); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 90px; transition: color 0.2s ease; }
    .topbar-logout { display: inline-flex; align-items: center; justify-content: center; gap: 5px; height: 32px; padding: 0 10px; border: 1px solid var(--border); border-radius: 999px; background: var(--panel); color: var(--sub); font-size: 11.5px; font-weight: 600; text-decoration: none; white-space: nowrap; transition: color 0.15s, border-color 0.15s, background 0.15s; -webkit-tap-highlight-color: transparent; }
    .topbar-logout:hover { color: var(--red); border-color: var(--red); background: var(--red-soft); }
    .logout-icon { font-size: 13px; line-height: 1; }
    .theme-switch { display: inline-flex; align-items: center; gap: 6px; height: 32px; padding: 0 8px; border: 1px solid var(--border); border-radius: 999px; background: var(--panel); cursor: pointer; font-family: var(--font); -webkit-tap-highlight-color: transparent; transition: border-color 0.15s, background 0.2s; }
    .theme-switch:hover { border-color: var(--accent-border); }
    .theme-icon { font-size: 12px; line-height: 1; color: var(--sub); transition: color 0.2s, opacity 0.2s; }
    html:not([data-theme="dark"]) .theme-icon.sun { color: #F59E0B; }
    html[data-theme="dark"] .theme-icon.moon { color: var(--text); }
    .theme-track { position: relative; width: 34px; height: 18px; border-radius: 999px; background: var(--border2); transition: background 0.2s; flex-shrink: 0; }
    .theme-knob { position: absolute; top: 2px; left: 2px; width: 14px; height: 14px; border-radius: 50%; background: #fff; box-shadow: 0 1px 3px rgba(0, 0, 0, 0.25); transition: transform 0.25s cubic-bezier(0.4, 0, 0.2, 1); }
    html[data-theme="dark"] .theme-track { background: var(--accent); }
    html[data-theme="dark"] .theme-knob { transform: translateX(16px); }
    .nav-toggle:focus-visible, .theme-switch:focus-visible, .topbar-brand:focus-visible, .topbar-logout:focus-visible, .side-link:focus-visible, .side-logout:focus-visible, .side-brand:focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; }

    /* ===== BACKDROP ===== */
    .backdrop { position: fixed; inset: 0; z-index: 250; background: rgba(15, 23, 42, 0.45); opacity: 0; pointer-events: none; transition: opacity 0.25s ease; }
    @media (min-width: 1025px) { .backdrop { display: none; } }

    /* ===== KIOSK ===== */
    .kiosk-stage {
        flex: 1;
        display: flex; align-items: center; justify-content: center;
        padding: clamp(28px, 7vh, 56px) max(20px, env(safe-area-inset-right)) clamp(28px, 7vh, 56px) max(20px, env(safe-area-inset-left));
        transition: background 0.3s ease;
        background: radial-gradient(circle at 50% 42%, var(--kiosk-glow), transparent 62%);
    }
    .kiosk-stage.granted     { background: radial-gradient(circle at 50% 40%, rgba(35, 165, 90, 0.20) 0%, transparent 68%); }
    .kiosk-stage.denied      { background: radial-gradient(circle at 50% 40%, rgba(242, 63, 67, 0.18) 0%, transparent 68%); }
    .kiosk-stage.unknown     { background: radial-gradient(circle at 50% 40%, rgba(148, 163, 184, 0.12) 0%, transparent 68%); }
    .kiosk-stage.checked_out { background: radial-gradient(circle at 50% 40%, rgba(255, 87, 34, 0.16) 0%, transparent 68%); }
    .kiosk-stage.too_early   { background: radial-gradient(circle at 50% 40%, rgba(245, 193, 78, 0.14) 0%, transparent 68%); }

    .kiosk { width: 100%; max-width: 620px; margin: 0 auto; text-align: center; }
    .kiosk .icon { display: flex; align-items: center; justify-content: center; font-size: clamp(58px, 16vw, 82px); line-height: 1; margin: 0 auto clamp(16px, 4vw, 20px); }
    #idleView .icon {
        width: clamp(104px, 26vw, 156px); height: clamp(104px, 26vw, 156px);
        border-radius: 50%;
        background: radial-gradient(circle at 50% 45%, rgba(255, 87, 34, 0.24) 0%, rgba(255, 87, 34, 0.08) 45%, rgba(255, 87, 34, 0) 72%);
        filter: drop-shadow(0 0 24px rgba(255, 87, 34, 0.35));
    }
    .kiosk h1 { font-size: clamp(24px, 6.6vw, 34px); font-weight: 800; letter-spacing: -0.5px; line-height: 1.2; margin-bottom: 8px; color: var(--text); overflow-wrap: anywhere; }
    .kiosk h2 { font-size: clamp(14px, 4vw, 17px); font-weight: 500; color: var(--muted); line-height: 1.55; overflow-wrap: anywhere; }
    .idle-text { font-size: clamp(11px, 3.1vw, 14px); color: var(--accent); font-weight: 600; margin-top: clamp(28px, 7.5vw, 40px); letter-spacing: 0.18em; text-transform: uppercase; animation: breathe 3s ease-in-out infinite; }
    .kiosk h1, .kiosk h2, .idle-text { transition: color 0.2s ease; }
    @keyframes breathe {
      0%, 100% { opacity: 1; text-shadow: 0 0 0 rgba(255, 87, 34, 0); }
      50% { opacity: 0.35; text-shadow: 0 0 14px rgba(255, 87, 34, 0.28); }
    }

    /* ===== VERIFIED MEMBER RESULT ===== */
    .result-avatar {
      position: relative;
      width: clamp(112px, 30vw, 128px);
      height: clamp(112px, 30vw, 128px);
      margin: 0 auto 18px;
      border-radius: 50%;
      background: var(--panel);
      box-shadow: 0 0 0 3px var(--green), 0 0 0 9px var(--green-soft), 0 16px 34px rgba(15, 23, 42, 0.16);
      animation: popIn 0.32s cubic-bezier(0.2, 0.9, 0.3, 1.15);
    }
    html[data-theme="dark"] .result-avatar { box-shadow: 0 0 0 3px var(--green), 0 0 0 9px var(--green-soft), 0 16px 34px rgba(0, 0, 0, 0.42); }
    #resultPhoto {
      width: 100%; height: 100%; border-radius: 50%; object-fit: cover;
      display: block; background: var(--panel);
    }
    .avatar-fallback {
      width: 100%; height: 100%; border-radius: 50%;
      display: flex; align-items: center; justify-content: center;
      background: linear-gradient(135deg, var(--accent), var(--accent-hover));
      color: #fff; font-size: clamp(34px, 9vw, 44px); font-weight: 800;
      letter-spacing: 0.04em; text-transform: uppercase;
    }
    .verified-badge {
      position: absolute; right: -3px; bottom: -3px;
      width: clamp(30px, 8.4vw, 36px); height: clamp(30px, 8.4vw, 36px);
      border-radius: 50%;
      background: var(--green); color: #fff;
      display: flex; align-items: center; justify-content: center;
      font-size: clamp(14px, 4vw, 17px); font-weight: 800; line-height: 1;
      border: 3px solid var(--card);
      box-shadow: 0 5px 14px rgba(0, 0, 0, 0.24);
    }
    .result-avatar[hidden], #resultPhoto[hidden], .avatar-fallback[hidden] { display: none; }
    .photo-note { margin: -9px auto 14px; font-size: 11.5px; font-weight: 500; color: var(--sub); }
    .photo-note[hidden] { display: none; }
    .result-meta {
      display: flex; flex-wrap: wrap; align-items: center; justify-content: center;
      gap: 8px 10px; margin: 0 auto 10px; max-width: 480px;
      font-size: clamp(12.5px, 3.5vw, 14.5px); font-weight: 600; color: var(--muted);
    }
    .result-meta[hidden] { display: none; }
    .result-verified { display: inline-flex; align-items: center; gap: 5px; color: var(--green); font-weight: 700; }
    .result-verified .tick {
      width: 16px; height: 16px; border-radius: 50%;
      background: var(--green); color: #fff;
      display: inline-flex; align-items: center; justify-content: center;
      font-size: 10px; font-weight: 800; line-height: 1;
    }
    .meta-sep { color: var(--border2); }
    .badge-tier, .badge-active {
      display: inline-flex; align-items: center; gap: 5px;
      padding: 3px 9px; border-radius: 999px;
      font-size: 10px; font-weight: 800; letter-spacing: 0.07em;
      text-transform: uppercase; line-height: 1.5; white-space: nowrap;
    }
    .badge-tier { background: var(--accent-soft); color: var(--accent); border: 1px solid var(--accent-border); }
    .badge-active { background: var(--green-soft); color: var(--green); border: 1px solid var(--green-border); }
    .badge-tier[hidden], .badge-active[hidden] { display: none; }
    @keyframes popIn {
      from { opacity: 0; transform: scale(0.92); }
      to   { opacity: 1; transform: scale(1); }
    }

    #cardInput { position: fixed; top: 50%; left: 50%; width: 1px; height: 1px; padding: 0; border: 0; opacity: 0; pointer-events: none; }

    /* ===== RESPONSIVE ===== */
    @media (max-width: 1024px) {
      .topbar { z-index: 320; }
      .sidebar { top: calc(var(--top-h) + env(safe-area-inset-top)); width: min(272px, 86vw); z-index: 310; padding-bottom: env(safe-area-inset-bottom); }
      .backdrop { top: calc(var(--top-h) + env(safe-area-inset-top)); z-index: 300; }
      body.nav-open .sidebar { transform: translateX(0); box-shadow: 16px 0 40px rgba(0, 0, 0, 0.28); }
      .backdrop.show { opacity: 1; pointer-events: auto; }
      .main { margin-left: 0 !important; }
      .side-link { min-height: 42px; padding: 10px 11px; }
      .side-logout { padding: 10px; }
    }
    @media (max-width: 700px) {
      .topbar-admin-name { display: none; }
    }
    @media (max-width: 640px) {
      .topbar { gap: 8px; padding-left: max(12px, env(safe-area-inset-left)); padding-right: max(12px, env(safe-area-inset-right)); }
      .topbar-actions { gap: 8px; }
    }
    @media (max-width: 359px) {
      .topbar-brand-text { display: none; }
    }
    @media (max-width: 430px) {
      .kiosk-stage { padding: 24px max(16px, env(safe-area-inset-right)) 24px max(16px, env(safe-area-inset-left)); }
      .topbar-logout { width: 36px; padding: 0; }
      .logout-label { display: none; }
    }
    @media (max-width: 380px) {
      .topbar { gap: 6px; }
      .topbar-actions { gap: 6px; }
      .nav-toggle { width: 34px; height: 34px; font-size: 17px; }
      .theme-switch { gap: 4px; padding: 0 6px; }
      .theme-track { width: 30px; height: 16px; }
      .theme-knob { width: 12px; height: 12px; }
      html[data-theme="dark"] .theme-knob { transform: translateX(14px); }
    }

    @media (prefers-reduced-motion: reduce) {
      *, *::before, *::after { transition-duration: 0.01ms !important; animation-duration: 0.01ms !important; animation-iteration-count: 1 !important; }
    }
  </style>
</head>
<body>

<!-- SIDEBAR -->
<aside class="sidebar" id="sidebar">
  <a href="admin.php" class="side-brand">
    <div class="side-logo">FX</div>
    <div class="side-brand-text">FitX <span>Admin</span></div>
  </a>
  <nav class="side-nav">
    <div class="side-group-label">Main</div>
    <a href="admin.php" class="side-link"><span class="side-ico" aria-hidden="true">⊞</span> Dashboard</a>

    <?php if ($can_members || $can_payments): ?>
    <div class="side-group-label">Membership &amp; Sales</div>
    <?php if ($can_members): ?>
    <a href="all_members.php" class="side-link"><span class="side-ico" aria-hidden="true">👥</span> Members</a>
    <?php endif; ?>
    <?php if ($can_payments): ?>
    <a href="payments.php" class="side-link"><span class="side-ico" aria-hidden="true">💳</span> Payments</a>
    <?php endif; ?>
    <?php endif; ?>

    <div class="side-group-label">Access &amp; Hardware</div>
    <a href="admin_access_codes.php" class="side-link"><span class="side-ico" aria-hidden="true">🔑</span> Access Codes</a>
    <a href="admin_enroll_rfid.php" class="side-link"><span class="side-ico" aria-hidden="true">🏷️</span> Enroll RFID</a>
    <a href="admin_checkin.php" class="side-link active" aria-current="page"><span class="side-ico" aria-hidden="true">🚪</span> Check-In Kiosk</a>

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
  <a href="admin.php" class="topbar-brand" aria-label="FitX Admin dashboard">
    <div class="topbar-logo">FX</div>
    <div class="topbar-brand-text">FitX <span>Admin</span></div>
  </a>
  <div class="topbar-spacer"></div>
  <div class="topbar-actions">
    <button type="button" class="theme-switch" id="themeToggle" role="switch" aria-checked="true" aria-label="Toggle dark mode" title="Switch to light mode">
      <span class="theme-icon sun" aria-hidden="true">☀</span>
      <span class="theme-track" aria-hidden="true"><span class="theme-knob"></span></span>
      <span class="theme-icon moon" aria-hidden="true">☾</span>
    </button>
    <div class="topbar-admin" title="<?= htmlspecialchars($admin_name) ?>">
      <div class="topbar-avatar"><?= strtoupper(substr($admin_name, 0, 1)) ?></div>
      <span class="topbar-admin-name"><?= htmlspecialchars($admin_name) ?></span>
    </div>
    <a href="logout.php" class="topbar-logout" aria-label="Log out" title="Log out">
      <span class="logout-icon" aria-hidden="true">↪</span>
      <span class="logout-label">Log out</span>
    </a>
  </div>
</header>

<!-- KIOSK -->
<div class="kiosk-stage" id="kioskStage">
  <div id="idleView" class="kiosk">
    <div class="icon">🔓</div>
    <h1>FitX Training Club</h1>
    <h2>Tap your card to check in or out</h2>
    <div class="idle-text">Waiting for RFID scan…</div>
  </div>
  <div id="resultView" class="kiosk" style="display:none;">
    <div class="result-avatar" id="resultAvatar" hidden>
      <img id="resultPhoto" alt="" hidden/>
      <div class="avatar-fallback" id="resultInitials" aria-hidden="true"></div>
      <span class="verified-badge" aria-hidden="true">✓</span>
    </div>
    <p class="photo-note" id="photoNote" hidden>No profile photo on file</p>
    <div class="icon" id="resultIcon"></div>
    <h1 id="resultTitle"></h1>
    <div class="result-meta" id="resultMeta" hidden>
      <span class="result-verified"><span class="tick" aria-hidden="true">✓</span>Identity Verified</span>
      <span class="meta-sep" aria-hidden="true">•</span>
      <span id="resultChecktime"></span>
      <span class="badge-tier" id="resultTier" hidden></span>
      <span class="badge-active" id="resultExpiry" hidden></span>
    </div>
    <h2 id="resultSubtitle"></h2>
  </div>
</div>

</div><!-- /.main -->

<input type="text" id="cardInput" autocomplete="off" autofocus>

<script>
  const input = document.getElementById('cardInput');
  const stage = document.getElementById('kioskStage');
  const idleView = document.getElementById('idleView');
  const resultView = document.getElementById('resultView');
  const resultIcon = document.getElementById('resultIcon');
  const resultTitle = document.getElementById('resultTitle');
  const resultSubtitle = document.getElementById('resultSubtitle');
  const resultAvatar = document.getElementById('resultAvatar');
  const resultPhoto = document.getElementById('resultPhoto');
  const resultInitials = document.getElementById('resultInitials');
  const resultMeta = document.getElementById('resultMeta');
  const resultChecktime = document.getElementById('resultChecktime');
  const resultTier = document.getElementById('resultTier');
  const resultExpiry = document.getElementById('resultExpiry');
  const photoNote = document.getElementById('photoNote');

  let resetTimer = null;
  let resultSeq = 0;

  function initialsOf(name) {
    const parts = String(name || '').trim().split(/\s+/).filter(Boolean);
    if (!parts.length) return '?';
    const first = parts[0].charAt(0);
    const last = parts.length > 1 ? parts[parts.length - 1].charAt(0) : '';
    return (first + last).toUpperCase();
  }

  function prettyTier(tier) {
    const t = String(tier || '').trim();
    if (!t) return '';
    return t.replace(/[_-]+/g, ' ').replace(/\b[a-z]/g, function (c) { return c.toUpperCase(); });
  }

  function prettyExpiry(value) {
    if (!value) return '';
    const d = new Date(String(value).replace(' ', 'T'));
    if (isNaN(d.getTime())) return '';
    return d.toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' });
  }

  function showMonogram(name, withNote) {
    resultPhoto.onerror = null;
    resultPhoto.removeAttribute('src');
    resultPhoto.hidden = true;
    resultInitials.textContent = initialsOf(name);
    resultInitials.hidden = false;
    photoNote.hidden = !withNote;
  }

  function showPhoto(url, name) {
    resultPhoto.onerror = function () { showMonogram(name, true); };
    resultInitials.hidden = true;
    photoNote.hidden = true;
    resultPhoto.alt = 'Profile photo of ' + name;
    resultPhoto.hidden = false;
    resultPhoto.src = url;
  }

  function refocus() { input.focus(); }
  document.addEventListener('click', refocus);
  setInterval(refocus, 1000);
  refocus();

  function showResult(status, title, subtitle) {
    resultSeq += 1;
    stage.className = 'kiosk-stage ' + status;
    idleView.style.display = 'none';
    resultView.style.display = 'block';
    resultTitle.textContent = title;
    resultSubtitle.textContent = subtitle;
    resultSubtitle.style.display = subtitle ? '' : 'none';

    const icons = {
      granted: '✅',
      denied: '⛔',
      unknown: '❓',
      checked_out: '👋',
      too_early: '⏳'
    };
    resultIcon.style.display = 'flex';
    resultIcon.textContent = icons[status] || '❓';

    resultAvatar.hidden = true;
    resultMeta.hidden = true;
    photoNote.hidden = true;

    clearTimeout(resetTimer);
    const duration = status === 'too_early' ? 6000 : 4000;
    resetTimer = setTimeout(resetToIdle, duration);
  }

  function showGranted(cardId, name, expiresAt) {
    const checkedAt = new Date().toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });
    showResult('granted', 'Welcome, ' + name + '!', '');
    const seq = resultSeq;

    resultIcon.style.display = 'none';
    resultAvatar.hidden = false;
    resultMeta.hidden = false;
    resultChecktime.textContent = 'Checked in at ' + checkedAt;

    const expiry = prettyExpiry(expiresAt);
    resultExpiry.textContent = expiry ? 'Active until ' + expiry : '';
    resultExpiry.hidden = !expiry;

    resultTier.textContent = '';
    resultTier.hidden = true;

    showMonogram(name, false);

    fetch('admin_checkin.php?lookup_photo=1&card=' + encodeURIComponent(cardId), {
      headers: { 'Accept': 'application/json' },
      cache: 'no-store'
    })
      .then(function (res) { return res.json(); })
      .then(function (info) {
        if (seq !== resultSeq) return;
        if (!info || !info.success) return;

        const tier = prettyTier(info.tier);
        if (tier) {
          resultTier.textContent = tier + ' Member';
          resultTier.hidden = false;
        }

        if (info.photo_url) {
          showPhoto(info.photo_url, name);
        } else {
          photoNote.hidden = false;
        }
      })
      .catch(function () {});
  }

  function resetToIdle() {
    resultSeq += 1;
    stage.className = 'kiosk-stage';
    resultView.style.display = 'none';
    idleView.style.display = 'block';
    resultPhoto.onerror = null;
    resultPhoto.removeAttribute('src');
    resultPhoto.hidden = true;
    photoNote.hidden = true;
    resultMeta.hidden = true;
    resultAvatar.hidden = true;
    input.value = '';
    refocus();
  }

  input.addEventListener('keydown', async (e) => {
    if (e.key === 'Enter') {
      const cardId = input.value.trim();
      input.value = '';
      if (!cardId) return;

      try {
        const res = await fetch('../api_admin_checkin.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ rfid_card_id: cardId })
        });
        const data = await res.json();

        if (data.status === 'granted') {
          showGranted(cardId, data.name || 'Member', data.expires_at || '');
        } else if (data.status === 'denied') {
          showResult('denied', data.name || 'Access Denied', data.message || 'Membership expired or inactive');
        } else if (data.status === 'checked_out') {
          showResult('checked_out', 'Goodbye, ' + (data.name || 'Member') + '!', data.message || 'Checked out');
        } else if (data.status === 'too_early') {
          showResult('too_early', data.name || 'Hold on', data.message || 'Too soon to check out');
        } else {
          showResult('unknown', 'Unknown Card', data.message || 'This card is not registered to any member');
        }
      } catch (err) {
        showResult('unknown', 'Connection Error', 'Could not reach the server');
      }
    }
  });

  (function () {
    var root = document.documentElement;
    var btn = document.getElementById('themeToggle');
    var meta = document.querySelector('meta[name="theme-color"]');
    var KEY = 'fitx-admin-theme';
    function saved() { try { return localStorage.getItem(KEY); } catch (e) { return null; } }
    function apply(theme) {
      var dark = theme === 'dark';
      root.setAttribute('data-theme', dark ? 'dark' : 'light');
      if (meta) meta.setAttribute('content', dark ? '#1E1F22' : '#F8F9FA');
      if (btn) {
        btn.setAttribute('aria-checked', dark ? 'true' : 'false');
        btn.title = dark ? 'Switch to light mode' : 'Switch to dark mode';
      }
    }
    apply(saved() === 'light' ? 'light' : 'dark');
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
    btn.addEventListener('click', function (e) {
      e.stopPropagation();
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
    bd.addEventListener('click', function (e) { e.stopPropagation(); closeMobile(); syncBtn(); });
    sb.addEventListener('click', function (e) {
      e.stopPropagation();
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
</script>
</body>
</html>
