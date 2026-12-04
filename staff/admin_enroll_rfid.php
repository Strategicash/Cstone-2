<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/guard.php';
staff_require_access('checkins');
$admin_name = $_SESSION['full_name'] ?? 'Admin';
$can_members = staff_can_access('members');
$can_payments = staff_can_access('payments');
$can_reports = staff_can_access('reports');
$can_settings = staff_can_access('settings');

$message = '';
$messageType = 'info';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? 'link';

    if ($action === 'unbind') {
        $user_id = $_POST['user_id'] ?? null;
        $card_id = trim($_POST['rfid_card_id'] ?? '');
        $member_name = $_POST['member_name'] ?? '';

        if (empty($user_id) || empty($card_id)) {
            $message = "Invalid unbind request.";
            $messageType = 'error';
        } else {
            $stmt = $conn->prepare("UPDATE users SET rfid_card_id = NULL WHERE id = ? AND rfid_card_id = ?");
            $stmt->bind_param("is", $user_id, $card_id);
            $stmt->execute();
            $unbound = $stmt->affected_rows;
            $stmt->close();

            if ($unbound > 0) {
                $message = "Card unlinked from " . htmlspecialchars($member_name) . ".";
                $messageType = 'success';
            } else {
                $message = "Unable to unbind card — it may already be unlinked.";
                $messageType = 'error';
            }
        }
    } else {
        $user_id = $_POST['user_id'] ?? null;
        $card_id = trim($_POST['rfid_card_id'] ?? '');

        if (empty($user_id) || empty($card_id)) {
            $message = "Select a member and scan a card first.";
            $messageType = 'error';
        } else {
            $check = $conn->prepare("SELECT id, full_name FROM users WHERE rfid_card_id = ? AND id != ?");
            $check->bind_param("si", $card_id, $user_id);
            $check->execute();
            $existing = $check->get_result()->fetch_assoc();
            $check->close();

            if ($existing) {
                $message = "This card is already linked to " . htmlspecialchars($existing['full_name']) . ".";
                $messageType = 'error';
            } else {
                $stmt = $conn->prepare("UPDATE users SET rfid_card_id = ? WHERE id = ?");
                $stmt->bind_param("si", $card_id, $user_id);
                $stmt->execute();
                $stmt->close();
                $message = "Card linked successfully.";
                $messageType = 'success';
            }
        }
    }
}

$perPage = 10;
$page = filter_input(INPUT_GET, 'page', FILTER_VALIDATE_INT);
if (!$page || $page < 1) {
    $page = 1;
}

$countStmt = $conn->prepare("SELECT COUNT(*) AS total FROM users WHERE role = 'member'");
$countStmt->execute();
$totalMembers = (int)$countStmt->get_result()->fetch_assoc()['total'];
$countStmt->close();

$totalPages = max(1, (int)ceil($totalMembers / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

$stmt = $conn->prepare("SELECT id, full_name, email, rfid_card_id FROM users WHERE role = 'member' ORDER BY full_name LIMIT ? OFFSET ?");
$stmt->bind_param("ii", $perPage, $offset);
$stmt->execute();
$enrolled = $stmt->get_result();

$allMembers = $conn->query("SELECT id, full_name, email FROM users WHERE role = 'member' ORDER BY full_name");
?>
<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
  <meta charset="UTF-8"/>
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover"/>
  <meta name="theme-color" content="#F8F9FA"/>
  <meta name="apple-mobile-web-app-capable" content="yes"/>
  <meta name="apple-mobile-web-app-status-bar-style" content="default"/>
  <title>FitX Admin &mdash; Enroll RFID</title>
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
      --red: #DC2626;
      --red-soft: rgba(220, 38, 38, 0.09);
      --neutral-soft: rgba(100, 116, 139, 0.10);
      --shadow-sm: 0 1px 2px rgba(15, 23, 42, 0.04);
      --shadow-md: 0 10px 30px rgba(15, 23, 42, 0.08);
      --sidebar-w: 240px;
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
      --red: #F23F43;
      --red-soft: rgba(242, 63, 67, 0.14);
      --neutral-soft: rgba(148, 163, 184, 0.14);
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
      overflow-x: hidden;
      -webkit-font-smoothing: antialiased;
      transition: background-color 0.2s ease, color 0.2s ease;
    }
    @supports (min-height: 100dvh) { body { min-height: 100dvh; } }
    button, input, select { font: inherit; }
    button { -webkit-tap-highlight-color: transparent; }

    .sidebar {
      position: fixed; top: 0; left: 0; bottom: 0;
      width: var(--sidebar-w);
      background: var(--surface);
      border-right: 1px solid var(--border);
      z-index: 300;
      display: flex; flex-direction: column;
      transform: translateX(-100%);
      visibility: hidden;
      transition: transform 0.28s cubic-bezier(0.4, 0, 0.2, 1), visibility 0s linear 0.28s, background-color 0.2s ease;
      will-change: transform;
    }
    .sidebar.open {
      transform: translateX(0);
      visibility: visible;
      box-shadow: 8px 0 32px rgba(0, 0, 0, 0.35);
      transition: transform 0.28s cubic-bezier(0.4, 0, 0.2, 1), visibility 0s, background-color 0.2s ease;
    }
    @media (min-width: 768px) {
      .sidebar {
        transform: translateX(0);
        visibility: visible;
        box-shadow: var(--shadow-sm);
        transition: transform 0.28s cubic-bezier(0.4, 0, 0.2, 1), visibility 0s, background-color 0.2s ease;
      }
      body.nav-collapsed .sidebar {
        transform: translateX(-100%);
        visibility: hidden;
        box-shadow: none;
        transition: transform 0.28s cubic-bezier(0.4, 0, 0.2, 1), visibility 0s linear 0.28s, background-color 0.2s ease;
      }
      body.nav-collapsed .main { margin-left: 0; }
    }
    .side-brand { display: flex; align-items: center; gap: 9px; padding: 16px 16px 12px; flex-shrink: 0; text-decoration: none; }
    .side-logo { width: 31px; height: 31px; border-radius: 8px; background: var(--accent); color: #fff; display: flex; align-items: center; justify-content: center; font-size: 11px; font-weight: 800; letter-spacing: 0.2px; flex-shrink: 0; }
    .side-brand-text { font-size: 14px; font-weight: 800; letter-spacing: -0.2px; color: var(--text); }
    .side-brand-text span { color: var(--accent); }
    .side-nav { flex: 1; padding: 2px 10px 10px; display: flex; flex-direction: column; gap: 2px; overflow-y: auto; overscroll-behavior: contain; -webkit-overflow-scrolling: touch; }
    .side-group-label { font-size: 9.5px; font-weight: 700; letter-spacing: 0.08em; text-transform: uppercase; color: var(--sub); padding: 0 10px; margin-top: 14px; margin-bottom: 5px; user-select: none; }
    .side-group-label:first-child { margin-top: 4px; }
    .side-link { display: flex; align-items: center; gap: 9px; padding: 9px 10px; border-radius: 8px; font-size: 12.5px; font-weight: 500; color: var(--muted); text-decoration: none; transition: background 0.15s, color 0.15s, box-shadow 0.15s; white-space: nowrap; }
    .side-link:hover { background: var(--accent-soft); color: var(--text); }
    .side-link.active { background: var(--accent); color: #fff; font-weight: 600; box-shadow: 0 5px 14px rgba(255, 87, 34, 0.25); }
    .side-nav::-webkit-scrollbar { width: 5px; }
    .side-nav::-webkit-scrollbar-thumb { background: var(--border2); border-radius: 3px; }
    .side-bottom { border-top: 1px solid var(--border); padding: 11px 12px; flex-shrink: 0; }
    .side-chip { display: flex; align-items: center; gap: 8px; background: var(--panel); border: 1px solid var(--border); border-radius: 18px; padding: 4px 10px 4px 5px; margin-bottom: 7px; min-width: 0; }
    .side-avatar { width: 24px; height: 24px; border-radius: 50%; background: var(--accent); color: #fff; font-size: 10px; font-weight: 700; display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
    .side-name { font-size: 11.5px; font-weight: 600; color: var(--text); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .side-logout { display: block; text-align: center; font-size: 11.5px; color: var(--sub); text-decoration: none; padding: 6px 9px; border-radius: 6px; border: 1px solid var(--border); transition: color 0.15s, border-color 0.15s, background 0.15s; }
    .side-logout:hover { color: var(--red); border-color: var(--red); background: var(--red-soft); }

    .main { margin-left: 0; min-height: 100vh; display: flex; flex-direction: column; transition: margin-left 0.28s cubic-bezier(0.4, 0, 0.2, 1); }
    @media (min-width: 768px) { .main { margin-left: var(--sidebar-w); } }
    @supports (min-height: 100dvh) { .main { min-height: 100dvh; } }

    .topbar { display: none; }
    .nav-toggle { width: 42px; height: 42px; flex-shrink: 0; display: flex; align-items: center; justify-content: center; border-radius: 8px; border: 1px solid var(--border); background: var(--panel); color: var(--text); font-size: 19px; line-height: 1; cursor: pointer; transition: border-color 0.15s, color 0.15s, background 0.15s; }
    .nav-toggle:hover { border-color: var(--accent-border); color: var(--accent); background: var(--accent-soft); }
    .topbar-brand { display: flex; align-items: center; gap: 9px; text-decoration: none; min-width: 0; flex: 1; }
    .topbar-title { font-size: 13.5px; font-weight: 800; letter-spacing: -0.2px; color: var(--text); white-space: nowrap; }
    .topbar-title span { color: var(--accent); }
    .topbar-avatar { width: 30px; height: 30px; border-radius: 50%; background: var(--accent); color: #fff; font-size: 12px; font-weight: 700; display: flex; align-items: center; justify-content: center; flex-shrink: 0; }

    .backdrop { display: none; position: fixed; inset: 0; z-index: 250; background: rgba(15, 23, 42, 0.45); opacity: 0; pointer-events: none; transition: opacity 0.25s ease; }

    .theme-switch { display: inline-flex; align-items: center; gap: 6px; height: 32px; padding: 0 8px; margin-top: 1px; border: 1px solid var(--border); border-radius: 999px; background: var(--panel); cursor: pointer; flex-shrink: 0; font-family: var(--font); transition: border-color 0.15s, background 0.2s; }
    .theme-switch:hover { border-color: var(--accent-border); }
    .theme-icon { font-size: 12px; line-height: 1; color: var(--sub); transition: color 0.2s, opacity 0.2s; }
    html:not([data-theme="dark"]) .theme-icon.sun { color: #F59E0B; }
    html[data-theme="dark"] .theme-icon.moon { color: var(--text); }
    .theme-track { position: relative; width: 34px; height: 18px; border-radius: 999px; background: var(--border2); transition: background 0.2s; flex-shrink: 0; }
    .theme-knob { position: absolute; top: 2px; left: 2px; width: 14px; height: 14px; border-radius: 50%; background: #fff; box-shadow: 0 1px 3px rgba(0, 0, 0, 0.25); transition: transform 0.25s cubic-bezier(0.4, 0, 0.2, 1); }
    html[data-theme="dark"] .theme-track { background: var(--accent); }
    html[data-theme="dark"] .theme-knob { transform: translateX(16px); }

    .pagehead { background: var(--surface); border-bottom: 1px solid var(--border); }
    .pagehead-inner { display: flex; align-items: center; justify-content: space-between; gap: 16px; padding: 22px 32px; }
    .pagehead-copy { min-width: 0; flex: 1; }
    .pagehead-toggle { margin-top: 1px; }
    .pagehead-eyebrow { display: inline-flex; align-items: center; gap: 6px; font-size: 9.5px; font-weight: 700; letter-spacing: 1.6px; text-transform: uppercase; color: var(--accent); margin-bottom: 5px; }
    .pagehead-eyebrow::before { content: ""; width: 12px; height: 2px; border-radius: 2px; background: var(--accent); }
    .pagehead-title { font-size: 23px; font-weight: 800; letter-spacing: -0.5px; line-height: 1.15; color: var(--text); }
    .pagehead-sub { font-size: 12px; color: var(--sub); margin-top: 4px; }

    .wrapper { width: 100%; max-width: 900px; margin: 0 auto; padding: 26px 32px 34px; flex: 1; }

    .alert { font-size: 12.5px; line-height: 1.5; padding: 11px 14px; border-radius: 8px; margin-bottom: 18px; font-weight: 600; border: 1px solid transparent; }
    .alert.success { background: var(--green-soft); border-color: rgba(22, 163, 74, 0.22); color: var(--green); }
    .alert.error { background: var(--red-soft); border-color: rgba(220, 38, 38, 0.22); color: var(--red); }

    .section { background: var(--card); border: 1px solid var(--border); border-radius: 10px; overflow: hidden; margin-bottom: 18px; min-width: 0; box-shadow: var(--shadow-sm); transition: box-shadow 0.18s ease, border-color 0.18s ease; }
    .section--picker { overflow: visible; }
    .section--picker .section-head { border-radius: 10px 10px 0 0; }
    .section-head { padding: 12px 18px; border-bottom: 1px solid var(--border); background: var(--panel); }
    .section-title { font-size: 12.5px; font-weight: 700; color: var(--text); }
    .section-body { padding: 20px; min-width: 0; }

    label { display: block; font-size: 10px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.08em; color: var(--sub); margin-bottom: 6px; margin-top: 16px; }
    .section-body form label:first-of-type { margin-top: 0; }
    select, input[type="text"] {
      width: 100%; min-width: 0; min-height: 44px;
      background-color: var(--panel);
      border: 1px solid var(--border);
      border-radius: 8px;
      padding: 10px 12px;
      font-family: var(--font);
      font-size: 14px;
      color: var(--text);
      outline: none;
      transition: border-color 0.15s, box-shadow 0.15s, background-color 0.15s;
    }
    select {
      appearance: none;
      -webkit-appearance: none;
      padding-right: 36px;
      cursor: pointer;
      background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='14' height='14' viewBox='0 0 24 24' fill='none' stroke='%2364748B' stroke-width='2.2' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='m6 9 6 6 6-6'/%3E%3C/svg%3E");
      background-repeat: no-repeat;
      background-position: right 12px center;
      background-size: 14px;
    }
    html[data-theme="dark"] select {
      background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='14' height='14' viewBox='0 0 24 24' fill='none' stroke='%23949BA4' stroke-width='2.2' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='m6 9 6 6 6-6'/%3E%3C/svg%3E");
    }
    select:hover, input[type="text"]:hover { border-color: var(--border2); }
    select:focus, input[type="text"]:focus { border-color: var(--accent); box-shadow: 0 0 0 3px var(--accent-soft); }
    input[type="text"]::placeholder { color: var(--sub); opacity: 0.8; }
    #cardInput { border: 1.5px solid var(--accent-border); background-color: var(--accent-soft); font-weight: 700; letter-spacing: 0.08em; }
    #cardInput:focus { border-color: var(--accent); box-shadow: 0 0 0 3px var(--accent-soft); }
    .hint { font-size: 11px; line-height: 1.5; color: var(--sub); margin-top: 7px; }

    .btn-primary {
      margin-top: 20px; width: 100%; min-height: 46px;
      display: inline-flex; align-items: center; justify-content: center;
      background: var(--accent); border: 1px solid var(--accent); border-radius: 9px;
      color: #fff; font-family: var(--font); font-size: 13.5px; font-weight: 700;
      cursor: pointer; box-shadow: 0 6px 16px rgba(255, 87, 34, 0.22);
      transition: background 0.15s, border-color 0.15s, box-shadow 0.15s, transform 0.15s;
    }
    .btn-primary:hover { background: var(--accent-hover); border-color: var(--accent-hover); box-shadow: 0 8px 20px rgba(255, 87, 34, 0.28); }
    .btn-primary:active { transform: translateY(1px); }

    .table-wrap { overflow-x: auto; -webkit-overflow-scrolling: touch; overscroll-behavior-x: contain; scrollbar-width: thin; scrollbar-color: var(--border2) transparent; }
    .table-wrap::-webkit-scrollbar { height: 8px; }
    .table-wrap::-webkit-scrollbar-track { background: transparent; }
    .table-wrap::-webkit-scrollbar-thumb { background: var(--border2); border-radius: 999px; }
    table { width: 100%; min-width: 520px; border-collapse: collapse; }
    thead th { padding: 10px 18px; text-align: left; font-size: 9.5px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.08em; color: var(--sub); border-bottom: 1px solid var(--border); background: var(--panel); white-space: nowrap; }
    tbody td { padding: 13px 18px; font-size: 12.5px; border-bottom: 1px solid var(--border); color: var(--muted); vertical-align: middle; white-space: nowrap; transition: background-color 0.12s ease; }
    tbody tr:last-child td { border-bottom: none; }
    tbody tr:hover td { background: var(--panel); }
    .td-name { font-weight: 600; color: var(--text); }
    .td-email { color: var(--muted); }
    .cell-ellip { display: inline; max-width: none; overflow: visible; white-space: nowrap; text-overflow: clip; }
    .pill { display: inline-flex; align-items: center; gap: 5px; padding: 3px 8px; border-radius: 999px; font-size: 10px; font-weight: 700; line-height: 1.4; white-space: nowrap; font-variant-numeric: tabular-nums; }
    .pill::before { content: ""; width: 5px; height: 5px; border-radius: 50%; background: currentColor; flex-shrink: 0; }
    .pill.linked { background: var(--green-soft); color: var(--green); }
    .pill.unlinked { background: var(--neutral-soft); color: var(--sub); }

    .member-picker { position: relative; }
    .combobox-field { position: relative; display: flex; align-items: center; }
    .combobox-field input[type="text"] { width: 100%; padding-left: 38px; padding-right: 38px; }
    .combobox-icon {
      position: absolute; left: 13px; top: 50%; transform: translateY(-50%);
      color: var(--sub); pointer-events: none; transition: color 0.15s;
    }
    .combobox-field input:focus ~ .combobox-icon,
    .member-picker.is-open .combobox-icon { color: var(--accent); }
    .combobox-clear {
      position: absolute; right: 8px; top: 50%; transform: translateY(-50%);
      width: 26px; height: 26px; display: inline-flex; align-items: center; justify-content: center;
      border: 0; border-radius: 50%; background: transparent; color: var(--sub);
      font-size: 18px; line-height: 1; cursor: pointer;
      transition: background 0.12s, color 0.12s;
    }
    .combobox-clear:hover { background: var(--neutral-soft); color: var(--text); }
    .combobox-clear:focus-visible { outline: 2px solid var(--accent); outline-offset: 1px; }
    .combobox-clear[hidden] { display: none; }

    .combobox-list {
      position: absolute; left: 0; right: 0; top: calc(100% + 6px);
      z-index: 150; max-height: 264px; overflow-y: auto; overscroll-behavior: contain;
      margin: 0; padding: 6px; list-style: none;
      background: var(--surface); border: 1px solid var(--border);
      border-radius: 10px; box-shadow: var(--shadow-md);
      scrollbar-width: thin; scrollbar-color: var(--border2) transparent;
    }
    .combobox-list[hidden] { display: none; }
    .combobox-list::-webkit-scrollbar { width: 8px; }
    .combobox-list::-webkit-scrollbar-track { background: transparent; }
    .combobox-list::-webkit-scrollbar-thumb { background: var(--border2); border-radius: 999px; }

    .combobox-option {
      display: flex; align-items: center; gap: 10px;
      padding: 8px 10px; border-radius: 8px; cursor: pointer;
      transition: background 0.12s, box-shadow 0.12s;
    }
    .combobox-option[hidden] { display: none; }
    .combobox-option:hover { background: var(--panel); }
    .combobox-option.active { background: var(--accent-soft); box-shadow: inset 0 0 0 1px var(--accent-border); }
    .combobox-avatar {
      width: 30px; height: 30px; border-radius: 50%;
      display: inline-flex; align-items: center; justify-content: center;
      background: var(--neutral-soft); color: var(--sub);
      font-size: 11.5px; font-weight: 800; flex-shrink: 0; text-transform: uppercase;
      transition: background 0.12s, color 0.12s;
    }
    .combobox-option:hover .combobox-avatar,
    .combobox-option.active .combobox-avatar { background: var(--accent); color: #fff; }
    .combobox-text { display: flex; flex-direction: column; min-width: 0; gap: 1px; }
    .combobox-name { font-size: 13px; font-weight: 600; color: var(--text); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .combobox-email { font-size: 11.5px; color: var(--sub); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .combobox-empty { padding: 14px 12px; text-align: center; font-size: 12px; font-weight: 500; color: var(--sub); }
    .combobox-empty[hidden] { display: none; }

    .cell-actions { display: flex; align-items: center; gap: 10px; white-space: nowrap; }

    .btn-unbind {
      width: auto; margin: 0; min-height: auto; padding: 4px 11px;
      font-size: 11.5px; font-weight: 700;
      background: var(--red-soft); border: 1px solid var(--red); color: var(--red);
      border-radius: 7px; cursor: pointer;
      transition: background 0.15s, border-color 0.15s, color 0.15s, transform 0.1s;
    }
    .btn-unbind:hover { background: var(--red); border-color: var(--red); color: #fff; }
    .btn-unbind:active { transform: translateY(1px); }
    .btn-unbind:focus-visible { outline: 2px solid var(--red); outline-offset: 2px; }

    .pagination {
      display: flex; align-items: center; gap: 6px; justify-content: flex-end;
      flex-wrap: wrap; padding: 12px 18px;
      border-top: 1px solid var(--border); background: var(--panel);
    }
    .pagination-count { margin-right: auto; font-size: 12px; color: var(--sub); font-weight: 600; white-space: nowrap; }
    .pagination-btn {
      display: inline-flex; align-items: center; justify-content: center;
      min-width: 30px; height: 30px; padding: 0 10px; border-radius: 7px;
      border: 1px solid var(--border); background: var(--surface); color: var(--text);
      font-size: 12.5px; font-weight: 600; text-decoration: none;
      transition: background 0.12s, border-color 0.12s, color 0.12s;
    }
    .pagination-btn:hover:not(.disabled) { border-color: var(--accent-border); color: var(--accent); background: var(--accent-soft); }
    .pagination-btn.current { background: var(--accent); border-color: var(--accent); color: #fff; box-shadow: 0 5px 14px rgba(255, 87, 34, 0.25); }
    .pagination-btn.disabled { opacity: 0.45; cursor: not-allowed; pointer-events: none; }
    .pagination-btn:focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; }

    .nav-toggle:focus-visible,
    .theme-switch:focus-visible,
    .side-brand:focus-visible,
    .topbar-brand:focus-visible,
    .side-link:focus-visible,
    .side-logout:focus-visible,
    .btn-primary:focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; }
    select:focus-visible, input[type="text"]:focus-visible { outline: none; }

    @media (min-width: 768px) and (max-width: 1024px) {
      .pagehead-inner { padding: 20px 24px; }
      .wrapper { padding: 22px 24px 30px; }
    }

    @media (max-width: 767px) {
      .topbar {
        display: flex; align-items: center; gap: 10px;
        position: sticky; top: 0; z-index: 200;
        height: calc(var(--top-h) + env(safe-area-inset-top));
        padding: env(safe-area-inset-top) max(14px, env(safe-area-inset-right)) 0 max(14px, env(safe-area-inset-left));
        background: var(--surface); border-bottom: 1px solid var(--border);
      }
      .sidebar {
        width: min(272px, 84vw);
        padding-top: env(safe-area-inset-top);
      }
      .side-bottom { padding-bottom: calc(11px + env(safe-area-inset-bottom)); }
      .side-link { min-height: 44px; padding: 12px 10px; }
      .side-logout { padding: 11px 9px; }
      .backdrop { display: block; }
      .backdrop.show { opacity: 1; pointer-events: auto; }
      body.nav-open { overflow: hidden; }
      .pagehead-inner { padding: 18px max(16px, env(safe-area-inset-right)) 18px max(16px, env(safe-area-inset-left)); gap: 10px; }
      .pagehead-toggle { width: 38px; height: 38px; font-size: 18px; }
      .pagehead-title { font-size: 21px; }
      .pagehead-sub { font-size: 11.5px; }
      .wrapper { padding: 18px max(14px, env(safe-area-inset-right)) max(26px, env(safe-area-inset-bottom)) max(14px, env(safe-area-inset-left)); }
      .section-head { padding: 11px 16px; }
      .section-body { padding: 16px; }
      label { font-size: 9.5px; margin-top: 15px; }
      select, input[type="text"] { font-size: 16px; min-height: 46px; }
      .btn-primary { margin-top: 18px; min-height: 48px; font-size: 14px; }
      .combobox-list { max-height: 240px; }
      .pagination { padding: 10px 16px; }
    }

    @media (max-width: 600px) {
      .table-wrap { overflow: visible; }
      table, thead, tbody, tr, td { display: block; width: 100%; }
      table { min-width: 0; }
      thead { display: none; }
      tbody tr { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: 4px 12px; padding: 13px 16px; border-bottom: 1px solid var(--border); }
      tbody tr:last-child { border-bottom: none; }
      tbody tr:hover { background: var(--panel); }
      tbody tr:hover td { background: transparent; }
      tbody td { padding: 0; border-bottom: 0; white-space: normal; }
      tbody td:nth-child(1) { grid-column: 1; grid-row: 1; font-size: 13px; }
      tbody td:nth-child(2) { grid-column: 1; grid-row: 2; font-size: 12px; overflow-wrap: anywhere; }
      tbody td:nth-child(3) { grid-column: 2; grid-row: 1 / span 2; align-self: center; justify-self: end; }
      .cell-ellip { white-space: normal; overflow-wrap: anywhere; }
      .table-wrap::-webkit-scrollbar { display: none; }
    }

    @media (max-width: 400px) {
      .topbar { gap: 8px; padding-left: 12px; padding-right: 12px; }
      .topbar-title { font-size: 12.5px; }
      .pagehead-inner { padding: 16px 14px; gap: 8px; }
      .pagehead-title { font-size: 20px; }
      .pagehead-sub { font-size: 11px; }
      .theme-switch { padding: 0 6px; gap: 4px; }
      .theme-track { width: 30px; height: 16px; }
      .theme-knob { width: 12px; height: 12px; }
      html[data-theme="dark"] .theme-knob { transform: translateX(14px); }
      .section { border-radius: 9px; }
      .section--picker .section-head { border-radius: 9px 9px 0 0; }
      .section-head { padding: 10px 14px; }
      .section-body { padding: 14px; }
      .combobox-list { max-height: 220px; }
      .pagination { padding: 10px 14px; gap: 4px; }
      .pagination-btn { min-width: 28px; height: 28px; padding: 0 8px; }
      tbody tr { padding: 12px 14px; gap: 3px 10px; }
      tbody td:nth-child(1) { font-size: 12.5px; }
      tbody td:nth-child(2) { font-size: 11.5px; }
      .pill { font-size: 9.5px; padding: 3px 7px; }
    }

    @media (prefers-reduced-motion: reduce) {
      *, *::before, *::after { transition-duration: 0.01ms !important; animation-duration: 0.01ms !important; }
    }
  </style>
</head>
<body>

<header class="topbar">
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
    <a href="admin.php" class="side-link">⊞ Dashboard</a>

    <?php if ($can_members || $can_payments): ?>
    <div class="side-group-label">Membership &amp; Sales</div>
    <?php if ($can_members): ?>
    <a href="all_members.php" class="side-link">👥 Members</a>
    <?php endif; ?>
    <?php if ($can_payments): ?>
    <a href="payments.php" class="side-link">💳 Payments</a>
    <?php endif; ?>
    <?php endif; ?>

    <div class="side-group-label">Access &amp; Hardware</div>
    <a href="admin_access_codes.php" class="side-link">🔑 Access Codes</a>
    <a href="admin_enroll_rfid.php" class="side-link active">🏷️ Enroll RFID</a>
    <a href="admin_checkin.php" class="side-link">🚪 Check-In Kiosk</a>

    <?php if ($can_reports || $can_settings): ?>
    <div class="side-group-label">System</div>
    <?php if ($can_reports): ?>
    <a href="analytics.php" class="side-link">📊 Analytics</a>
    <?php endif; ?>
    <?php if ($can_settings): ?>
    <a href="settings.php" class="side-link">⚙️ Settings</a>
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

<div class="main">

<!-- PAGE HEAD -->
<div class="pagehead">
  <div class="pagehead-inner">
    <button type="button" class="nav-toggle pagehead-toggle" id="navToggle" aria-label="Open menu" aria-controls="sidebar" aria-expanded="false">&#9776;</button>
    <div class="pagehead-copy">
      <div class="pagehead-eyebrow">RFID Access Control</div>
      <div class="pagehead-title">Enroll RFID Card</div>
      <div class="pagehead-sub">Link a member's physical access card to their account.</div>
    </div>
    <button type="button" class="theme-switch" id="themeToggle" role="switch" aria-checked="false" aria-label="Toggle dark mode" title="Switch to dark mode">
      <span class="theme-icon sun" aria-hidden="true">&#9728;</span>
      <span class="theme-track" aria-hidden="true"><span class="theme-knob"></span></span>
      <span class="theme-icon moon" aria-hidden="true">&#9790;</span>
    </button>
  </div>
</div>

<div class="wrapper">
  <?php if ($message): ?>
    <div class="alert <?= $messageType === 'success' ? 'success' : 'error' ?>"><?= htmlspecialchars($message) ?></div>
  <?php endif; ?>

  <div class="section section--picker">
    <div class="section-head"><span class="section-title">Link a Card</span></div>
    <div class="section-body">
      <form method="POST">
        <label for="memberSearch">Member</label>
        <div class="member-picker" id="memberPicker">
          <div class="combobox-field">
            <input type="text" name="member_search" id="memberSearch" role="combobox"
                   placeholder="Search name or email…" required autocomplete="off" spellcheck="false"
                   aria-expanded="false" aria-controls="memberOptions" aria-autocomplete="list" aria-haspopup="listbox">
            <svg class="combobox-icon" aria-hidden="true" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="7"></circle><path d="m21 21-4.35-4.35"></path></svg>
            <button type="button" class="combobox-clear" id="memberClear" aria-label="Clear member selection" hidden>&times;</button>
          </div>
          <ul class="combobox-list" id="memberOptions" role="listbox" aria-label="Members" hidden>
            <?php while ($m = $allMembers->fetch_assoc()): ?>
              <li class="combobox-option" role="option" id="member-opt-<?= (int)$m['id'] ?>" aria-selected="false"
                  data-id="<?= (int)$m['id'] ?>"
                  data-value="<?= htmlspecialchars($m['full_name'] . ' (' . $m['email'] . ')') ?>">
                <span class="combobox-avatar" aria-hidden="true"><?= htmlspecialchars(strtoupper(substr($m['full_name'], 0, 1))) ?></span>
                <span class="combobox-text">
                  <span class="combobox-name"><?= htmlspecialchars($m['full_name']) ?></span>
                  <span class="combobox-email"><?= htmlspecialchars($m['email']) ?></span>
                </span>
              </li>
            <?php endwhile; $allMembers->data_seek(0); ?>
            <li class="combobox-empty" id="memberEmpty" role="presentation" hidden>No members match your search.</li>
          </ul>
          <input type="hidden" name="user_id" id="memberId">
        </div>
        <p class="hint">Start typing a member's name or email, then pick from the list.</p>

        <label>Scan Card Now</label>
        <input type="text" name="rfid_card_id" id="cardInput" autocomplete="off" autofocus placeholder="Waiting for scan...">
        <div class="hint">This field stays focused &mdash; just tap the card on the USB reader.</div>

        <button type="submit" class="btn-primary">Link Card</button>
      </form>
    </div>
  </div>

  <div class="section">
    <div class="section-head"><span class="section-title">Currently Enrolled</span></div>
    <div class="table-wrap">
    <table>
      <thead><tr><th>Name</th><th>Email</th><th>Card Status</th></tr></thead>
      <tbody data-live="rfid-enrolled">
        <?php while ($m = $enrolled->fetch_assoc()): ?>
          <tr>
            <td class="td-name"><span class="cell-ellip"><?= htmlspecialchars($m['full_name']) ?></span></td>
            <td class="td-email"><span class="cell-ellip"><?= htmlspecialchars($m['email']) ?></span></td>
            <td>
              <div class="cell-actions">
                <?php if ($m['rfid_card_id']): ?>
                  <span class="pill linked"><?= htmlspecialchars($m['rfid_card_id']) ?></span>
                  <form method="POST" class="unbind-form" onsubmit="return confirmUnbind(this)">
                    <input type="hidden" name="action" value="unbind">
                    <input type="hidden" name="user_id" value="<?= (int)$m['id'] ?>">
                    <input type="hidden" name="rfid_card_id" value="<?= htmlspecialchars($m['rfid_card_id']) ?>">
                    <input type="hidden" name="member_name" value="<?= htmlspecialchars($m['full_name']) ?>">
                    <button type="submit" class="btn-unbind" title="Unbind card from <?= htmlspecialchars($m['full_name']) ?>">Unbind</button>
                  </form>
                <?php else: ?>
                  <span class="pill unlinked">Not linked</span>
                <?php endif; ?>
              </div>
            </td>
          </tr>
        <?php endwhile; ?>
      </tbody>
    </table>
    </div>
    <?php if ($totalPages > 1): ?>
      <nav class="pagination" aria-label="Enrolled members pagination">
        <span class="pagination-count">Page <?= htmlspecialchars((string)$page) ?> of <?= htmlspecialchars((string)$totalPages) ?></span>
        <?php $base = array_merge($_GET ?? [], ['page' => 1]); ?>
        <a href="<?= 'admin_enroll_rfid.php?' . http_build_query($base) ?>" class="pagination-btn <?= $page === 1 ? 'disabled' : '' ?>" aria-label="First page" aria-disabled="<?= $page === 1 ? 'true' : 'false' ?>">First</a>
        <a href="<?= 'admin_enroll_rfid.php?' . http_build_query(array_merge($_GET ?? [], ['page' => $page - 1])) ?>" class="pagination-btn <?= $page === 1 ? 'disabled' : '' ?>" aria-label="Previous page" aria-disabled="<?= $page === 1 ? 'true' : 'false' ?>">Previous</a>
        <?php
        $start = max(1, $page - 2);
        $end = min($totalPages, $page + 2);
        for ($p = $start; $p <= $end; $p++):
        ?>
          <a href="<?= 'admin_enroll_rfid.php?' . http_build_query(array_merge($_GET ?? [], ['page' => $p])) ?>" class="pagination-btn <?= $p === $page ? 'current' : '' ?>"><?= (int)$p ?></a>
        <?php endfor; ?>
        <a href="<?= 'admin_enroll_rfid.php?' . http_build_query(array_merge($_GET ?? [], ['page' => $page + 1])) ?>" class="pagination-btn <?= $page === $totalPages ? 'disabled' : '' ?>" aria-label="Next page" aria-disabled="<?= $page === $totalPages ? 'true' : 'false' ?>">Next</a>
        <a href="<?= 'admin_enroll_rfid.php?' . http_build_query(array_merge($_GET ?? [], ['page' => $totalPages])) ?>" class="pagination-btn <?= $page === $totalPages ? 'disabled' : '' ?>" aria-label="Last page" aria-disabled="<?= $page === $totalPages ? 'true' : 'false' ?>">Last</a>
      </nav>
    <?php endif; ?>
  </div>
</div>
</div>
</div><!-- /.main -->
<script>
  (function () {
    var input = document.getElementById('cardInput');
    if (!input) return;
    input.focus();
    document.addEventListener('click', function (e) {
      if (e.target.closest('select, button, a, input, label, .sidebar, .topbar, .backdrop, .member-picker')) return;
      input.focus();
    });
  })();

  (function () {
    var picker = document.getElementById('memberPicker');
    if (!picker) return;
    var search = document.getElementById('memberSearch');
    var hidden = document.getElementById('memberId');
    var list = document.getElementById('memberOptions');
    var clearBtn = document.getElementById('memberClear');
    var empty = document.getElementById('memberEmpty');
    var cardInput = document.getElementById('cardInput');
    var form = search ? search.closest('form') : null;
    if (!search || !hidden || !list) return;

    var members = [];
    Array.prototype.forEach.call(list.querySelectorAll('.combobox-option'), function (el) {
      var nameEl = el.querySelector('.combobox-name');
      var emailEl = el.querySelector('.combobox-email');
      var item = {
        el: el,
        id: el.getAttribute('data-id'),
        value: el.getAttribute('data-value') || '',
        name: nameEl ? nameEl.textContent : '',
        email: emailEl ? emailEl.textContent : ''
      };
      el.setAttribute('aria-selected', 'false');
      el.addEventListener('click', function () { choose(item); });
      members.push(item);
    });

    var visible = members.slice();
    var activeIndex = -1;

    function syncClear() {
      if (clearBtn) clearBtn.hidden = !search.value;
    }

    function setActive(index) {
      if (activeIndex > -1 && visible[activeIndex]) {
        visible[activeIndex].el.classList.remove('active');
        visible[activeIndex].el.setAttribute('aria-selected', 'false');
      }
      activeIndex = index;
      if (activeIndex > -1 && visible[activeIndex]) {
        var el = visible[activeIndex].el;
        el.classList.add('active');
        el.setAttribute('aria-selected', 'true');
        search.setAttribute('aria-activedescendant', el.id);
        if (el.scrollIntoView) el.scrollIntoView({ block: 'nearest' });
      } else {
        search.removeAttribute('aria-activedescendant');
      }
    }

    function filter() {
      var q = search.value.trim().toLowerCase();
      var exactId = '';
      visible = [];
      members.forEach(function (item) {
        var match = !q ||
          item.name.toLowerCase().indexOf(q) > -1 ||
          item.email.toLowerCase().indexOf(q) > -1 ||
          item.value.toLowerCase().indexOf(q) > -1;
        item.el.hidden = !match;
        if (match) {
          visible.push(item);
          if (item.value === search.value.trim()) exactId = item.id;
        }
      });
      hidden.value = exactId;
      if (empty) empty.hidden = visible.length > 0;
      setActive(visible.length ? 0 : -1);
    }

    function open() {
      if (!list.hidden) return;
      list.hidden = false;
      picker.classList.add('is-open');
      search.setAttribute('aria-expanded', 'true');
      filter();
    }

    function close() {
      if (list.hidden) return;
      list.hidden = true;
      picker.classList.remove('is-open');
      search.setAttribute('aria-expanded', 'false');
      search.removeAttribute('aria-activedescendant');
      if (activeIndex > -1 && visible[activeIndex]) {
        visible[activeIndex].el.classList.remove('active');
        visible[activeIndex].el.setAttribute('aria-selected', 'false');
      }
      activeIndex = -1;
    }

    function choose(item) {
      hidden.value = item.id;
      search.value = item.value;
      search.setCustomValidity('');
      syncClear();
      close();
      if (cardInput) cardInput.focus();
    }

    search.addEventListener('focus', open);
    search.addEventListener('click', open);
    search.addEventListener('input', function () {
      hidden.value = '';
      search.setCustomValidity('');
      syncClear();
      if (list.hidden) open();
      else filter();
    });

    search.addEventListener('keydown', function (e) {
      if (e.key === 'ArrowDown') {
        e.preventDefault();
        if (list.hidden) { open(); return; }
        if (visible.length) setActive(activeIndex < visible.length - 1 ? activeIndex + 1 : 0);
      } else if (e.key === 'ArrowUp') {
        e.preventDefault();
        if (list.hidden) { open(); return; }
        if (visible.length) setActive(activeIndex > 0 ? activeIndex - 1 : visible.length - 1);
      } else if (e.key === 'Enter') {
        if (!list.hidden) {
          e.preventDefault();
          if (activeIndex > -1 && visible[activeIndex]) choose(visible[activeIndex]);
          else if (visible.length) choose(visible[0]);
        }
      } else if (e.key === 'Escape') {
        if (!list.hidden) {
          e.preventDefault();
          e.stopPropagation();
          close();
        }
      } else if (e.key === 'Tab') {
        close();
      }
    });

    if (clearBtn) {
      clearBtn.addEventListener('click', function (e) {
        e.preventDefault();
        search.value = '';
        hidden.value = '';
        search.setCustomValidity('');
        syncClear();
        if (list.hidden) open();
        else filter();
        search.focus();
      });
    }

    document.addEventListener('click', function (e) {
      if (!picker.contains(e.target)) close();
    });

    if (form) {
      form.addEventListener('submit', function (e) {
        if (!hidden.value) {
          e.preventDefault();
          search.setCustomValidity('Please choose a member from the list.');
          search.reportValidity();
          if (list.hidden) open();
          else filter();
          search.focus();
        }
      });
    }

    syncClear();
  })();

  function confirmUnbind(form) {
    var btn = form.querySelector('button[type="submit"]');
    var name = btn && btn.getAttribute('title') ? btn.getAttribute('title') : 'this member';
    return confirm('Unbind the RFID card from ' + name + '?\nThis cannot be undone — the member will need to re-scan their card.');
  }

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
    var sb = document.getElementById('sidebar'),
        bd = document.getElementById('navBackdrop'),
        btn = document.getElementById('navToggle');
    if (!sb || !bd || !btn) return;
    var body = document.body;
    var mq = window.matchMedia('(min-width: 768px)');

    function syncBtn() {
      var open = mq.matches
        ? !body.classList.contains('nav-collapsed')
        : sb.classList.contains('open');
      btn.setAttribute('aria-expanded', open ? 'true' : 'false');
      btn.setAttribute('aria-label', open ? 'Close menu' : 'Open menu');
    }
    function closeMobile() {
      sb.classList.remove('open');
      bd.classList.remove('show');
      body.classList.remove('nav-open');
    }
    function onBreakpoint() {
      body.classList.remove('nav-collapsed');
      closeMobile();
      syncBtn();
    }

    closeMobile();
    syncBtn();

    btn.addEventListener('click', function () {
      if (mq.matches) {
        body.classList.toggle('nav-collapsed');
      } else {
        var open = !sb.classList.contains('open');
        sb.classList.toggle('open', open);
        bd.classList.toggle('show', open);
        body.classList.toggle('nav-open', open);
      }
      syncBtn();
    });
    bd.addEventListener('click', function () { closeMobile(); syncBtn(); });
    sb.addEventListener('click', function (e) {
      if (e.target.closest('a') && !mq.matches) { closeMobile(); syncBtn(); }
    });
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape' && !mq.matches) { closeMobile(); syncBtn(); }
    });
    if (mq.addEventListener) mq.addEventListener('change', onBreakpoint);
    else mq.addListener(onBreakpoint);
  })();
</script>
</body>
</html>
