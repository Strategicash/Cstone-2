<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/guard.php';
staff_require_access('checkins');
$admin_name = $_SESSION['full_name'] ?? 'Admin';
$can_members = staff_can_access('members');
$can_payments = staff_can_access('payments');
$can_reports = staff_can_access('reports');
$can_settings = staff_can_access('settings');

$codes = $conn->query("SELECT ac.id, ac.code, ac.status, ac.generated_at, ac.used_at, u.full_name AS used_by_name
                        FROM access_codes ac
                        LEFT JOIN users u ON u.id = ac.used_by_user_id
                        ORDER BY ac.generated_at DESC LIMIT 50");
?>
<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
  <meta charset="UTF-8"/>
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover"/>
  <meta name="theme-color" content="#F8F9FA"/>
  <meta name="apple-mobile-web-app-capable" content="yes"/>
  <meta name="apple-mobile-web-app-status-bar-style" content="default"/>
  <title>FitX Admin &mdash; Access Codes</title>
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
      --neutral-soft: rgba(100, 116, 139, 0.10);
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
      --neutral-soft: rgba(148, 163, 184, 0.14);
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
      overflow-x: hidden;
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
    @media (min-width: 768px) {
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
    @media (min-width: 768px) { body:not(.nav-collapsed) .main { margin-left: var(--sidebar-w); } }
    @supports (min-height: 100dvh) { .main { min-height: 100dvh; } }

    .topbar { position: sticky; top: 0; z-index: 150; display: flex; align-items: center; gap: 10px; height: calc(var(--top-h) + env(safe-area-inset-top)); padding: env(safe-area-inset-top) max(16px, env(safe-area-inset-right)) 0 max(16px, env(safe-area-inset-left)); background: var(--surface); border-bottom: 1px solid var(--border); flex-shrink: 0; }
    .nav-toggle { width: 36px; height: 36px; flex-shrink: 0; display: flex; align-items: center; justify-content: center; border-radius: 8px; border: 1px solid var(--border); background: var(--panel); color: var(--text); font-size: 18px; line-height: 1; cursor: pointer; transition: border-color 0.15s, color 0.15s, background 0.15s; -webkit-tap-highlight-color: transparent; }
    .nav-toggle:hover { border-color: var(--accent-border); color: var(--accent); background: var(--accent-soft); }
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
    @media (min-width: 768px) { .backdrop { display: none; } }
    .page-header { background: var(--surface); border-bottom: 1px solid var(--border); }
    .page-header-inner { max-width: 1360px; margin: 0 auto; padding: 17px 24px; display: flex; align-items: center; justify-content: space-between; gap: 16px; }
    .page-header-copy { min-width: 0; }
    .banner-eyebrow { display: inline-flex; align-items: center; gap: 6px; font-size: 9.5px; font-weight: 700; letter-spacing: 1.6px; text-transform: uppercase; color: var(--accent); margin-bottom: 3px; }
    .banner-eyebrow::before { content: ""; width: 12px; height: 2px; border-radius: 2px; background: var(--accent); }
    .banner-title { font-size: 23px; font-weight: 800; letter-spacing: -0.5px; line-height: 1.15; color: var(--text); }
    .banner-sub { font-size: 12px; color: var(--sub); margin-top: 3px; }
    .banner-sub strong { color: var(--muted); font-weight: 600; }
    .banner-right { flex-shrink: 0; }
    .btn-generate { display: inline-flex; align-items: center; justify-content: center; gap: 7px; height: 40px; padding: 0 16px; background: var(--accent); border: 1px solid var(--accent); border-radius: 8px; color: #fff; font-family: var(--font); font-size: 12.5px; font-weight: 700; cursor: pointer; white-space: nowrap; box-shadow: 0 6px 16px rgba(255, 87, 34, 0.22); transition: background 0.15s, border-color 0.15s, box-shadow 0.15s, transform 0.15s; -webkit-tap-highlight-color: transparent; }
    .btn-generate svg { width: 16px; height: 16px; flex-shrink: 0; }
    .btn-generate:hover { background: var(--accent-hover); border-color: var(--accent-hover); box-shadow: 0 8px 20px rgba(255, 87, 34, 0.28); }
    .btn-generate:active { transform: translateY(1px); }

    .wrapper { width: 100%; max-width: 1360px; margin: 0 auto; padding: 18px 24px 26px; flex: 1; }

    .stats-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px; margin-bottom: 16px; }
    .scard { background: var(--card); border: 1px solid var(--border); border-radius: 10px; padding: 14px 16px; display: flex; align-items: center; gap: 12px; min-width: 0; box-shadow: var(--shadow-sm); transition: border-color 0.15s, background 0.2s, transform 0.15s; }
    .scard:hover { border-color: var(--border2); }
    .scard-icon { width: 40px; height: 40px; border-radius: 9px; display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
    .scard-icon svg { width: 19px; height: 19px; }
    .scard-icon.ic-orange { background: var(--accent-soft); color: var(--accent); }
    .scard-icon.ic-green { background: var(--green-soft); color: var(--green); }
    .scard-icon.ic-blue { background: var(--blue-soft); color: var(--blue); }
    .scard-icon.ic-red { background: var(--red-soft); color: var(--red); }
    .scard-copy { min-width: 0; }
    .scard-val { font-size: 23px; font-weight: 800; letter-spacing: -0.6px; line-height: 1.05; color: var(--text); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .scard-val.accent { color: var(--accent); }
    .scard-val.green { color: var(--green); }
    .scard-val.blue { color: var(--blue); }
    .scard-val.red { color: var(--red); }
    .scard-lbl { font-size: 11.5px; color: var(--muted); margin-top: 2px; font-weight: 600; }
    .scard-note { font-size: 10px; color: var(--sub); margin-top: 1px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .section { background: var(--card); border: 1px solid var(--border); border-radius: 10px; overflow: hidden; min-width: 0; box-shadow: var(--shadow-sm); }
    .section-head { padding: 11px 16px; border-bottom: 1px solid var(--border); display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px; background: var(--panel); }
    .head-left { display: flex; align-items: center; gap: 8px; min-width: 0; flex-wrap: wrap; }
    .section-title { font-size: 12.5px; font-weight: 700; letter-spacing: 0.1px; }
    .section-meta { display: inline-flex; align-items: center; padding: 2px 8px; border: 1px solid var(--border); border-radius: 999px; background: var(--card); font-size: 9.5px; font-weight: 600; color: var(--sub); white-space: nowrap; }

    .toolbar { display: flex; align-items: center; flex-wrap: wrap; gap: 8px; padding: 10px 16px; border-bottom: 1px solid var(--border); background: var(--card); }
    .search-field { position: relative; display: flex; align-items: center; min-width: 190px; flex: 1 1 260px; max-width: 360px; }
    .search-field svg { position: absolute; left: 10px; width: 14px; height: 14px; color: var(--sub); pointer-events: none; }
    .search-input { width: 100%; height: 34px; padding: 0 11px 0 31px; background: var(--card); border: 1px solid var(--border); border-radius: 7px; color: var(--text); font-family: var(--font); font-size: 11.5px; outline: none; transition: border-color 0.15s, box-shadow 0.15s; }
    .search-input::placeholder { color: var(--sub); }
    .search-input:focus { border-color: var(--accent-border); box-shadow: 0 0 0 3px var(--accent-soft); }
    .search-input::-webkit-search-cancel-button { cursor: pointer; }
    .select-wrap { position: relative; display: inline-flex; align-items: center; flex: 0 1 auto; }
    .select-wrap::after { content: ""; position: absolute; right: 11px; top: 50%; width: 6px; height: 6px; border-right: 1.5px solid var(--sub); border-bottom: 1.5px solid var(--sub); transform: translateY(-70%) rotate(45deg); pointer-events: none; }
    .filter-select { appearance: none; -webkit-appearance: none; height: 34px; min-width: 148px; padding: 0 28px 0 10px; background: var(--card); border: 1px solid var(--border); border-radius: 7px; color: var(--text); font-family: var(--font); font-size: 11.5px; font-weight: 600; cursor: pointer; outline: none; transition: border-color 0.15s, box-shadow 0.15s; }
    .filter-select:focus { border-color: var(--accent-border); box-shadow: 0 0 0 3px var(--accent-soft); }
    .btn-filter { display: inline-flex; align-items: center; justify-content: center; gap: 5px; height: 34px; padding: 0 14px; background: var(--accent); border: 1px solid var(--accent); border-radius: 7px; color: #fff; font-family: var(--font); font-size: 11.5px; font-weight: 700; cursor: pointer; transition: background 0.15s, border-color 0.15s, box-shadow 0.15s; }
    .btn-filter svg { width: 13px; height: 13px; }
    .btn-filter:hover { background: var(--accent-hover); border-color: var(--accent-hover); box-shadow: 0 4px 12px rgba(255, 87, 34, 0.22); }
    .btn-reset { display: inline-flex; align-items: center; justify-content: center; gap: 5px; height: 34px; padding: 0 12px; background: transparent; border: 1px solid var(--border); border-radius: 7px; color: var(--sub); font-family: var(--font); font-size: 11.5px; font-weight: 600; cursor: pointer; transition: color 0.15s, border-color 0.15s, background 0.15s; }
    .btn-reset svg { width: 12px; height: 12px; }
    .btn-reset:hover { color: var(--text); border-color: var(--border2); background: var(--panel); }

    .section-body { min-width: 0; padding: 0 16px; }
    .table-wrap { overflow-x: auto; padding: 4px 0; -webkit-overflow-scrolling: touch; }
    .codes-table { width: 100%; min-width: 680px; border-collapse: collapse; }
    .codes-table thead th { padding: 9px 8px; text-align: left; font-size: 9px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.08em; color: var(--sub); border-bottom: 1px solid var(--border); white-space: nowrap; }
    .codes-table thead th:first-child { padding-left: 2px; }
    .codes-table thead th.th-actions { text-align: right; padding-right: 2px; }
    .codes-table tbody td { padding: 11px 8px; font-size: 11.5px; color: var(--muted); border-bottom: 1px solid var(--border); vertical-align: middle; }
    .codes-table tbody td:first-child { padding-left: 2px; }
    .codes-table tbody td.col-actions { padding-right: 2px; text-align: right; }
    .code-row:last-child td { border-bottom: none; }
    .code-row:hover td { background: var(--panel); }

    .code-badge { display: inline-flex; align-items: center; font-family: 'SFMono-Regular', Consolas, 'Liberation Mono', monospace; font-size: 12px; font-weight: 800; letter-spacing: 0.08em; color: var(--accent); background: var(--accent-soft); border: 1px solid var(--accent-border); border-radius: 6px; padding: 4px 8px; white-space: nowrap; }
    .type-pill { display: inline-flex; align-items: center; gap: 5px; padding: 3px 7px; border-radius: 5px; background: var(--blue-soft); color: var(--blue); font-size: 9.5px; font-weight: 700; line-height: 1.4; white-space: nowrap; }
    .type-pill svg { width: 10px; height: 10px; }
    .pill { display: inline-flex; align-items: center; gap: 5px; padding: 3px 7px; border-radius: 5px; font-size: 9.5px; font-weight: 700; line-height: 1.4; white-space: nowrap; }
    .pill-dot { width: 5px; height: 5px; border-radius: 50%; background: currentColor; flex-shrink: 0; }
    .pill.status-active { background: var(--green-soft); color: var(--green); }
    .pill.status-used { background: var(--neutral-soft); color: var(--sub); }
    .pill.status-expired { background: var(--red-soft); color: var(--red); }
    .date-main { font-size: 11px; font-weight: 600; color: var(--text); white-space: nowrap; }
    .date-sub { font-size: 9.5px; color: var(--sub); margin-top: 2px; white-space: nowrap; }
    .used-name { display: block; max-width: 170px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: 11.5px; font-weight: 600; color: var(--text); }
    .used-name.used-empty { color: var(--sub); font-weight: 500; }
    .expiry-pill { display: inline-flex; align-items: center; padding: 3px 7px; border-radius: 5px; background: var(--panel); border: 1px solid var(--border); color: var(--sub); font-size: 9.5px; font-weight: 600; line-height: 1.4; white-space: nowrap; }
    .btn-copy { display: inline-flex; align-items: center; justify-content: center; gap: 5px; min-height: 30px; padding: 5px 10px; background: var(--accent-soft); border: 1px solid var(--accent-border); border-radius: 6px; color: var(--accent); font-family: var(--font); font-size: 10.5px; font-weight: 700; cursor: pointer; white-space: nowrap; transition: background 0.15s, border-color 0.15s, color 0.15s, box-shadow 0.15s; }
    .btn-copy svg { width: 12px; height: 12px; flex-shrink: 0; }
    .btn-copy:hover { background: var(--accent); border-color: var(--accent); color: #fff; box-shadow: 0 4px 12px rgba(255, 87, 34, 0.22); }
    .btn-copy.copied { background: var(--green-soft); border-color: var(--green); color: var(--green); box-shadow: none; }
    .empty-row td, .no-results-row td { border-bottom: none; }
    .empty-state { padding: 34px 16px; text-align: center; }
    .empty-icon { width: 48px; height: 48px; margin: 0 auto 10px; border-radius: 12px; background: var(--accent-soft); border: 1px solid var(--accent-border); color: var(--accent); display: flex; align-items: center; justify-content: center; }
    .empty-icon svg { width: 22px; height: 22px; }
    .empty-title { font-size: 13px; font-weight: 700; color: var(--text); }
    .empty-copy { font-size: 11px; line-height: 1.55; color: var(--sub); margin-top: 3px; }
    .empty-action { display: inline-flex; align-items: center; justify-content: center; gap: 5px; height: 34px; padding: 0 14px; margin-top: 12px; background: var(--accent); border: 1px solid var(--accent); border-radius: 7px; color: #fff; font-family: var(--font); font-size: 11.5px; font-weight: 700; cursor: pointer; transition: background 0.15s, border-color 0.15s; }
    .empty-action:hover { background: var(--accent-hover); border-color: var(--accent-hover); }

    .table-foot { display: flex; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap; padding: 9px 16px; border-top: 1px solid var(--border); background: var(--panel); color: var(--sub); font-size: 10px; font-weight: 500; }
    .table-foot strong { color: var(--text); font-weight: 700; }
    .overlay { display: none; position: fixed; inset: 0; z-index: 500; padding: 20px; background: rgba(15, 23, 42, 0.48); align-items: center; justify-content: center; backdrop-filter: blur(4px); }
    .overlay.open { display: flex; animation: fadeIn 0.18s ease; }
    .modal { position: relative; width: 460px; max-width: 100%; max-height: calc(100vh - 32px); max-height: calc(100dvh - 32px); overflow-y: auto; padding: 22px; background: var(--card); border: 1px solid var(--border); border-radius: 12px; box-shadow: var(--shadow-md); animation: modalIn 0.2s ease; }
    .modal-tag { display: inline-flex; align-items: center; gap: 5px; font-size: 9px; font-weight: 700; letter-spacing: 1.5px; text-transform: uppercase; color: var(--accent); margin-bottom: 6px; }
    .modal-tag::before { content: ""; width: 10px; height: 2px; border-radius: 2px; background: var(--accent); }
    .modal-title { font-size: 17px; font-weight: 800; letter-spacing: -0.2px; color: var(--text); margin-bottom: 4px; padding-right: 32px; }
    .modal .sub { font-size: 11.5px; line-height: 1.6; color: var(--sub); margin-bottom: 14px; }
    .modal .sub strong { color: var(--text); font-weight: 600; }
    .modal-close { position: absolute; top: 12px; right: 12px; width: 28px; height: 28px; display: flex; align-items: center; justify-content: center; border: 1px solid var(--border); border-radius: 7px; background: var(--panel); color: var(--sub); font-family: var(--font); font-size: 16px; line-height: 1; cursor: pointer; transition: color 0.15s, border-color 0.15s; }
    .modal-close:hover { color: var(--text); border-color: var(--border2); }
    .generate-panel { display: flex; align-items: center; gap: 11px; padding: 12px; background: var(--panel); border: 1px solid var(--border); border-radius: 9px; margin-bottom: 14px; }
    .generate-icon { width: 38px; height: 38px; border-radius: 9px; background: var(--accent-soft); border: 1px solid var(--accent-border); color: var(--accent); display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
    .generate-icon svg { width: 18px; height: 18px; }
    .generate-copy { min-width: 0; }
    .generate-copy strong { display: block; font-size: 12px; font-weight: 700; color: var(--text); }
    .generate-copy span { display: block; font-size: 10px; color: var(--sub); margin-top: 1px; line-height: 1.5; }
    .generated-code { margin: 0 0 14px; padding: 14px; background: var(--accent-soft); border: 1px dashed var(--accent-border); border-radius: 9px; text-align: center; }
    .generated-label { font-size: 9px; font-weight: 700; letter-spacing: 0.1em; text-transform: uppercase; color: var(--sub); }
    .code-display { margin: 5px 0 3px; font-family: 'SFMono-Regular', Consolas, 'Liberation Mono', monospace; font-size: clamp(24px, 8vw, 34px); font-weight: 800; letter-spacing: 0.16em; line-height: 1.2; color: var(--accent); overflow-wrap: anywhere; }
    .code-hint { font-size: 10.5px; line-height: 1.5; color: var(--sub); margin-bottom: 10px; }
    .generated-code .btn-primary { width: 100%; justify-content: center; }
    .form-error { font-size: 11px; line-height: 1.5; color: var(--red); background: var(--red-soft); border: 1px solid var(--red); border-radius: 7px; padding: 8px 10px; margin-bottom: 12px; }
    .modal-btns { display: flex; gap: 8px; margin-top: 16px; }
    .btn-primary { flex: 1; display: inline-flex; align-items: center; justify-content: center; gap: 6px; min-height: 38px; padding: 9px 14px; background: var(--accent); border: 1px solid var(--accent); border-radius: 7px; color: #fff; font-family: var(--font); font-size: 12px; font-weight: 700; cursor: pointer; transition: background 0.15s, border-color 0.15s, box-shadow 0.15s; }
    .btn-primary svg { width: 14px; height: 14px; flex-shrink: 0; }
    .btn-primary:hover { background: var(--accent-hover); border-color: var(--accent-hover); box-shadow: 0 4px 12px rgba(255, 87, 34, 0.22); }
    .btn-primary:disabled { opacity: 0.7; cursor: wait; box-shadow: none; }
    .btn-cancel { padding: 9px 15px; background: transparent; border: 1px solid var(--border2); border-radius: 7px; color: var(--muted); font-family: var(--font); font-size: 12px; font-weight: 600; cursor: pointer; transition: color 0.15s, background 0.15s, border-color 0.15s; }
    .btn-cancel:hover { color: var(--text); background: var(--panel); border-color: var(--border2); }
    .nav-toggle:focus-visible, .theme-switch:focus-visible, .side-link:focus-visible, .side-logout:focus-visible, .btn-generate:focus-visible, .btn-filter:focus-visible, .btn-reset:focus-visible, .btn-copy:focus-visible, .empty-action:focus-visible, .modal-close:focus-visible, .btn-primary:focus-visible, .btn-cancel:focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; }

    @keyframes fadeIn { from { opacity: 0; } to { opacity: 1; } }
    @keyframes modalIn { from { opacity: 0; transform: translateY(6px) scale(0.99); } to { opacity: 1; transform: none; } }

    @media (max-width: 1100px) {
      .stats-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
      .codes-table thead th, .codes-table tbody td { padding-left: 6px; padding-right: 6px; }
      .codes-table thead th:first-child, .codes-table tbody td:first-child { padding-left: 2px; }
      .codes-table thead th:last-child, .codes-table tbody td:last-child { padding-right: 2px; }
      .used-name { max-width: 140px; }
      .search-field { flex: 1 1 100%; max-width: none; }
      .select-wrap { flex: 1 1 calc(50% - 4px); }
      .filter-select { width: 100%; }
      .btn-filter, .btn-reset { flex: 1 1 calc(50% - 4px); }
    }
    @media (max-width: 1024px) {
      .wrapper { padding: 16px max(16px, env(safe-area-inset-right)) 24px max(16px, env(safe-area-inset-left)); }
    }
    @media (max-width: 1024px) {
      .codes-table { min-width: 0; display: block; }
      .codes-table thead { display: none; }
      .codes-table tbody { display: block; }
      .codes-table tr.code-row { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px 14px; padding: 12px; margin-bottom: 9px; background: var(--card); border: 1px solid var(--border); border-radius: 10px; }
      .codes-table tr.code-row:last-child { margin-bottom: 0; }
      .codes-table tr.code-row:hover td { background: transparent; }
      .codes-table tbody td { display: block; padding: 0; border: 0; background: transparent !important; min-width: 0; font-size: 11.5px; }
      .codes-table tbody td::before { content: attr(data-label); display: block; margin-bottom: 3px; font-size: 8.5px; font-weight: 700; letter-spacing: 0.06em; text-transform: uppercase; color: var(--sub); }
      .col-code, .col-used, .col-actions { grid-column: 1 / -1; }
      .col-code { padding-bottom: 8px !important; border-bottom: 1px solid var(--border) !important; }
      .col-used { padding-bottom: 1px !important; }
      .col-actions { padding-top: 9px !important; border-top: 1px solid var(--border) !important; }
      .codes-table tbody td.col-actions::before { display: none; }
      .col-actions .btn-copy { width: 100%; min-height: 36px; justify-content: center; }
      .used-name { max-width: 100%; }
      .col-generated .date-main, .col-generated .date-sub { white-space: normal; }
      .codes-table tr.no-results-row { display: block; border: 1px dashed var(--border); border-radius: 10px; background: var(--card); }
      .codes-table tr.no-results-row td { display: block; width: 100%; padding: 0 !important; text-align: center; }
      .codes-table tr.no-results-row td::before { display: none; }
      .empty-state { padding: 26px 12px; }
      .table-wrap { overflow: visible; padding: 10px 0; }
      .search-field { flex: 1 1 100%; max-width: none; }
      .select-wrap { flex: 1 1 calc(50% - 4px); }
      .filter-select { width: 100%; }
      .btn-filter, .btn-reset { flex: 1 1 calc(50% - 4px); }
    }
    @media (max-width: 768px) {
      .banner-title { font-size: 21px; }
      .page-header-inner { gap: 12px; }
    }
    @media (max-width: 767px) {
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
    @media (max-width: 700px) {
      .page-header-inner { flex-wrap: wrap; }
      .banner-right { width: 100%; }
      .btn-generate { width: 100%; }
    }
    @media (max-width: 640px) {
      .toolbar { padding: 10px 13px; }
      .select-wrap { flex: 1 1 140px; }
      .filter-select { width: 100%; }
      .btn-filter, .btn-reset { flex: 1 1 120px; }
      .search-input, .filter-select, .btn-filter, .btn-reset { height: 38px; }
      .section-head { padding: 10px 13px; }
      .section-body { padding: 0 13px; }
      .table-foot { padding: 9px 13px; }
      .banner-sub { font-size: 11.5px; }
    }
    @media (max-width: 600px) {
      .stats-grid { grid-template-columns: minmax(0, 1fr); gap: 10px; margin-bottom: 12px; }
      .scard { padding: 12px 14px; gap: 10px; }
      .scard-icon { width: 36px; height: 36px; border-radius: 8px; }
      .scard-icon svg { width: 17px; height: 17px; }
      .scard-val { font-size: 21px; }
      .scard-lbl { font-size: 11px; }
      .scard-note { font-size: 9.5px; }
    }
    @media (max-width: 520px) {
      .overlay { align-items: flex-end; padding: 0; }
      .modal { width: 100%; max-width: none; max-height: 90dvh; border-radius: 16px 16px 0 0; border-bottom: none; padding: 20px 18px max(20px, env(safe-area-inset-bottom)); }
      .modal-btns { flex-direction: column-reverse; }
      .modal-btns .btn-cancel, .modal-btns .btn-primary { width: 100%; }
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
      .codes-table tr.code-row { grid-template-columns: minmax(0, 1fr); }
      .code-row td[data-label] { grid-column: 1 / -1; }
    }

    @media print {
      @page { margin: 14mm; }
      body { background: #fff !important; color: #000 !important; }
      .sidebar, .backdrop, .topbar, .page-header, .stats-grid, .section-head, .toolbar, .table-foot, .col-actions, .overlay { display: none !important; }
      .main { margin: 0 !important; }
      .wrapper { max-width: none !important; padding: 0 !important; }
      .section { border: 0 !important; box-shadow: none !important; }
      .section-body { padding: 0 !important; }
      .table-wrap { overflow: visible !important; padding: 0 !important; }
      .codes-table { display: table !important; width: 100% !important; min-width: 0 !important; }
      .codes-table thead { display: table-header-group !important; }
      .codes-table tbody { display: table-row-group !important; }
      .codes-table tr.code-row { display: table-row !important; }
      .codes-table th, .codes-table td { display: table-cell !important; color: #000 !important; border-color: #ddd !important; font-size: 9.5px !important; padding: 6px 4px !important; background: #fff !important; }
      .codes-table tbody td::before { display: none !important; }
      .codes-table th.th-actions { display: none !important; }
      .code-badge, .type-pill, .expiry-pill, .pill { background: #fff !important; color: #000 !important; border: 1px solid #999 !important; }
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
    <a href="admin_access_codes.php" class="side-link active" aria-current="page"><span class="side-ico" aria-hidden="true">🔑</span> Access Codes</a>
    <a href="admin_enroll_rfid.php" class="side-link"><span class="side-ico" aria-hidden="true">🏷️</span> Enroll RFID</a>
    <a href="admin_checkin.php" class="side-link"><span class="side-ico" aria-hidden="true">🚪</span> Check-In Kiosk</a>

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
      <div class="banner-eyebrow">Admin &mdash; Access &amp; Hardware</div>
      <h1 class="banner-title">Access Codes</h1>
      <div class="banner-sub">Generate single-use codes and follow every redemption</div>
    </div>
    <div class="banner-right">
      <button type="button" class="btn-generate" id="openGenerateModal" aria-haspopup="dialog" aria-controls="generateModal">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 5v14"></path><path d="M5 12h14"></path></svg>
        Generate Code
      </button>
    </div>
  </div>
</div>

<div class="wrapper">

  <div class="stats-grid">
    <article class="scard">
      <div class="scard-icon ic-orange">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m21 2-2 2m-7.61 7.61a5.5 5.5 0 1 1-7.778 7.778 5.5 5.5 0 0 1 7.777-7.777zm0 0L15.5 7.5m0 0 3 3L22 7l-3-3m-3.5 3.5L19 4"></path></svg>
      </div>
      <div class="scard-copy">
        <div class="scard-val accent" id="statTotal">0</div>
        <div class="scard-lbl">Total Codes</div>
        <div class="scard-note">Latest 50 records</div>
      </div>
    </article>
    <article class="scard">
      <div class="scard-icon ic-green">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path><path d="m9 11 3 3L22 4"></path></svg>
      </div>
      <div class="scard-copy">
        <div class="scard-val green" id="statActive">0</div>
        <div class="scard-lbl">Active / Unused</div>
        <div class="scard-note">Ready to redeem</div>
      </div>
    </article>
    <article class="scard">
      <div class="scard-icon ic-blue">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle><path d="m16 11 2 2 4-4"></path></svg>
      </div>
      <div class="scard-copy">
        <div class="scard-val blue" id="statUsed">0</div>
        <div class="scard-lbl">Redeemed / Used</div>
        <div class="scard-note">Used by members</div>
      </div>
    </article>
    <article class="scard">
      <div class="scard-icon ic-red">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"></circle><path d="M12 6v6l4 2"></path></svg>
      </div>
      <div class="scard-copy">
        <div class="scard-val red" id="statExpired">0</div>
        <div class="scard-lbl">Expired</div>
        <div class="scard-note">No expiry policy</div>
      </div>
    </article>
  </div>

  <section class="section">
    <div class="section-head">
      <div class="head-left">
        <div class="section-title">Access code registry</div>
        <span class="section-meta" id="visibleMeta" aria-live="polite">0 codes</span>
      </div>
    </div>

    <div class="toolbar">
      <div class="search-field">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="8"></circle><path d="m21 21-4.35-4.35"></path></svg>
        <input type="search" class="search-input" id="codeSearch" placeholder="Search code or member" autocomplete="off" aria-label="Search access codes or members"/>
      </div>
      <div class="select-wrap">
        <select class="filter-select" id="statusFilter" aria-label="Filter by status">
          <option value="all">All statuses</option>
          <option value="active">Active</option>
          <option value="used">Used</option>
          <option value="expired">Expired</option>
        </select>
      </div>
      <div class="select-wrap">
        <select class="filter-select" id="typeFilter" aria-label="Filter by code type">
          <option value="all">All types</option>
          <option value="single-use">Single-use</option>
        </select>
      </div>
      <button type="button" class="btn-filter" id="applyFilters">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M22 3H2l8 9.46V19l4 2v-8.54L22 3z"></path></svg>
        Filter
      </button>
      <button type="button" class="btn-reset" id="clearFilters">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 12a9 9 0 1 0 3-6.7L3 8"></path><path d="M3 3v5h5"></path></svg>
        Reset
      </button>
    </div>

    <div class="section-body">
      <div class="table-wrap">
        <table class="codes-table" id="codesTable" aria-label="Access codes">
          <thead>
            <tr>
              <th class="col-code">Code</th>
              <th class="col-type">Type</th>
              <th class="col-status">Status</th>
              <th class="col-generated">Generated</th>
              <th class="col-expiry">Expiry</th>
              <th class="col-used">Used By</th>
              <th class="col-actions th-actions">Actions</th>
            </tr>
          </thead>
          <tbody data-live="codes-rows">
            <?php while ($row = $codes->fetch_assoc()): ?>
            <tr class="code-row"
                data-status="<?= htmlspecialchars($row['status']) ?>"
                data-type="single-use"
                data-code="<?= htmlspecialchars($row['code']) ?>"
                data-member="<?= $row['used_by_name'] ? htmlspecialchars($row['used_by_name']) : '' ?>">
              <td class="col-code" data-label="Code">
                <span class="code-badge"><?= htmlspecialchars($row['code']) ?></span>
              </td>
              <td class="col-type" data-label="Type">
                <span class="type-pill">
                  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 12V8H6a2 2 0 0 1-2-2c0-1.1.9-2 2-2h12v4"></path><path d="M4 6v12c0 1.1.9 2 2 2h14v-4"></path><path d="M18 12a2 2 0 0 0-2 2c0 1.1.9 2 2 2h4v-4z"></path></svg>
                  Single-use
                </span>
              </td>
              <td class="col-status" data-label="Status">
                <?php if ($row['status'] === 'used'): ?>
                  <span class="pill status-used"><span class="pill-dot"></span>Used</span>
                <?php else: ?>
                  <span class="pill status-active"><span class="pill-dot"></span>Active</span>
                <?php endif; ?>
              </td>
              <td class="col-generated" data-label="Generated">
                <div class="date-main"><?= date('M j, Y g:i A', strtotime($row['generated_at'])) ?></div>
              </td>
              <td class="col-expiry" data-label="Expiry">
                <span class="expiry-pill">No expiry</span>
              </td>
              <td class="col-used" data-label="Used By">
                <span class="used-name"><?= $row['used_by_name'] ? htmlspecialchars($row['used_by_name']) : '—' ?></span>
              </td>
              <td class="col-actions" data-label="Actions">
                <button type="button" class="btn-copy copy-btn" data-copy="<?= htmlspecialchars($row['code']) ?>" aria-label="Copy access code <?= htmlspecialchars($row['code']) ?>">
                  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="9" y="9" width="13" height="13" rx="2" ry="2"></rect><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"></path></svg>
                  <span class="copy-label">Copy Code</span>
                </button>
              </td>
            </tr>
            <?php endwhile; ?>

            <tr class="no-results-row" id="noResultsRow" hidden>
              <td colspan="7">
                <div class="empty-state">
                  <div class="empty-icon">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m21 2-2 2m-7.61 7.61a5.5 5.5 0 1 1-7.778 7.778 5.5 5.5 0 0 1 7.777-7.777zm0 0L15.5 7.5m0 0 3 3L22 7l-3-3m-3.5 3.5L19 4"></path></svg>
                  </div>
                  <div class="empty-title" id="emptyTitle">No codes match your filters</div>
                  <div class="empty-copy" id="emptyCopy">Try another search, status, or code type.</div>
                  <button type="button" class="empty-action" id="emptyAction" data-mode="clear">Clear filters</button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>
    <div class="table-foot">
      <span><strong id="footVisibleCount">0</strong> of <strong id="footTotalCount">0</strong> codes shown</span>
      <span>Single-use &middot; No expiry</span>
    </div>
  </section>

</div>

</div>

<div class="overlay" id="generateModal" aria-hidden="true">
  <div class="modal" role="dialog" aria-modal="true" aria-labelledby="generateTitle">
    <button type="button" class="modal-close" data-close aria-label="Close">&times;</button>
    <div class="modal-tag">Access control</div>
    <h2 class="modal-title" id="generateTitle">Generate access code</h2>
    <p class="sub">Create a <strong>single-use</strong> code for a new member. Share it after payment verification &mdash; it can be redeemed only once.</p>

    <div class="generate-panel">
      <div class="generate-icon">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m21 2-2 2m-7.61 7.61a5.5 5.5 0 1 1-7.778 7.778 5.5 5.5 0 0 1 7.777-7.777zm0 0L15.5 7.5m0 0 3 3L22 7l-3-3m-3.5 3.5L19 4"></path></svg>
      </div>
      <div class="generate-copy">
        <strong>Single-use access code</strong>
        <span>8 characters &middot; No expiry &middot; Redeemed on registration</span>
      </div>
    </div>

    <div class="generated-code" id="generatedCode" aria-live="polite" hidden>
      <div class="generated-label">Your new code</div>
      <div class="code-display" id="codeText"></div>
      <div class="code-hint">Copy and share with the member. One-time use only.</div>
      <button type="button" class="btn-primary" id="copyGenerated">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="9" y="9" width="13" height="13" rx="2" ry="2"></rect><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"></path></svg>
        <span id="copyGeneratedLabel">Copy Code</span>
      </button>
    </div>

    <div class="form-error" id="generateError" role="alert" hidden></div>

    <div class="modal-btns">
      <button type="button" class="btn-cancel" data-close>Cancel</button>
      <button type="button" class="btn-primary" id="generateBtn">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 5v14"></path><path d="M5 12h14"></path></svg>
        <span class="btn-label">Generate Code</span>
      </button>
    </div>
  </div>
</div>

<template id="newCodeTemplate">
  <tr class="code-row" data-status="active" data-type="single-use" data-code="" data-member="">
    <td class="col-code" data-label="Code">
      <span class="code-badge"></span>
    </td>
    <td class="col-type" data-label="Type">
      <span class="type-pill">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 12V8H6a2 2 0 0 1-2-2c0-1.1.9-2 2-2h12v4"></path><path d="M4 6v12c0 1.1.9 2 2 2h14v-4"></path><path d="M18 12a2 2 0 0 0-2 2c0 1.1.9 2 2 2h4v-4z"></path></svg>
        Single-use
      </span>
    </td>
    <td class="col-status" data-label="Status">
      <span class="pill status-active"><span class="pill-dot"></span>Active</span>
    </td>
    <td class="col-generated" data-label="Generated">
      <div class="date-main"></div>
    </td>
    <td class="col-expiry" data-label="Expiry">
      <span class="expiry-pill">No expiry</span>
    </td>
    <td class="col-used" data-label="Used By">
      <span class="used-name">—</span>
    </td>
    <td class="col-actions" data-label="Actions">
      <button type="button" class="btn-copy copy-btn" data-copy="" aria-label="Copy access code">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="9" y="9" width="13" height="13" rx="2" ry="2"></rect><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"></path></svg>
        <span class="copy-label">Copy Code</span>
      </button>
    </td>
  </tr>
</template>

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
  var mq = window.matchMedia('(min-width: 768px)');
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
  var modal = document.getElementById('generateModal');
  var openBtn = document.getElementById('openGenerateModal');
  var lastFocus = null;

  function openModal() {
    if (!modal) return;
    lastFocus = document.activeElement;
    modal.classList.add('open');
    modal.setAttribute('aria-hidden', 'false');
    document.body.classList.add('modal-open');
    var target = modal.querySelector('.modal-close') || modal.querySelector('button, a, input');
    if (target) window.setTimeout(function () { target.focus(); }, 30);
  }

  function closeModal() {
    if (!modal) return;
    modal.classList.remove('open');
    modal.setAttribute('aria-hidden', 'true');
    if (!document.querySelector('.overlay.open')) document.body.classList.remove('modal-open');
    if (lastFocus) {
      try { lastFocus.focus(); } catch (e) {}
      lastFocus = null;
    }
  }

  if (openBtn) openBtn.addEventListener('click', openModal);
  if (modal) {
    modal.addEventListener('click', function (e) {
      if (e.target === modal) closeModal();
    });
    modal.querySelectorAll('[data-close]').forEach(function (btn) {
      btn.addEventListener('click', closeModal);
    });
  }
  document.addEventListener('keydown', function (e) {
    if (e.key !== 'Escape') return;
    var open = document.querySelector('.overlay.open');
    if (open) closeModal();
  });

  var generateBtn = document.getElementById('generateBtn');
  var codeText = document.getElementById('codeText');
  var generatedCode = document.getElementById('generatedCode');
  var generateError = document.getElementById('generateError');
  var copyGenerated = document.getElementById('copyGenerated');
  var copyGeneratedLabel = document.getElementById('copyGeneratedLabel');

  function showError(message) {
    if (!generateError) return;
    generateError.textContent = message;
    generateError.hidden = false;
  }

  function formatDate(date) {
    var months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    var hours = date.getHours();
    var suffix = hours >= 12 ? 'PM' : 'AM';
    hours = hours % 12;
    if (hours === 0) hours = 12;
    var minutes = date.getMinutes();
    return months[date.getMonth()] + ' ' + date.getDate() + ', ' + date.getFullYear() + ' ' + hours + ':' + (minutes < 10 ? '0' : '') + minutes + ' ' + suffix;
  }

  function addGeneratedRow(code) {
    var template = document.getElementById('newCodeTemplate');
    var tbody = document.querySelector('#codesTable tbody');
    if (!template || !tbody) return;
    var row = template.content.firstElementChild.cloneNode(true);
    row.dataset.code = code;
    row.dataset.member = '';
    var badge = row.querySelector('.code-badge');
    if (badge) badge.textContent = code;
    var date = row.querySelector('.date-main');
    if (date) date.textContent = formatDate(new Date());
    var copy = row.querySelector('.copy-btn');
    if (copy) {
      copy.setAttribute('data-copy', code);
      copy.setAttribute('aria-label', 'Copy access code ' + code);
    }
    tbody.insertBefore(row, tbody.firstElementChild);
  }

  async function generateCode() {
    if (!generateBtn) return;
    var label = generateBtn.querySelector('.btn-label');
    var original = label ? label.textContent : 'Generate Code';
    generateBtn.disabled = true;
    if (label) label.textContent = 'Generating...';
    if (generateError) generateError.hidden = true;

    try {
      var res = await fetch('../api_generate_access_code.php', {
        method: 'POST',
        headers: { 'Accept': 'application/json' },
        credentials: 'same-origin'
      });
      var data = await res.json();
      if (data && data.success && data.code) {
        if (codeText) {
          codeText.textContent = data.code;
          codeText.dataset.code = data.code;
        }
        if (generatedCode) generatedCode.hidden = false;
        addGeneratedRow(data.code);
        if (typeof window.fitxRefreshCodes === 'function') window.fitxRefreshCodes();
        if (label) label.textContent = 'Generate Another';
      } else {
        showError(data && data.message ? data.message : 'Failed to generate code.');
        if (label) label.textContent = original;
      }
    } catch (e) {
      showError('Unable to generate a code right now. Please try again.');
      if (label) label.textContent = original;
    } finally {
      generateBtn.disabled = false;
    }
  }

  if (generateBtn) generateBtn.addEventListener('click', generateCode);

  function legacyCopy(text) {
    var area = document.createElement('textarea');
    area.value = text;
    area.setAttribute('readonly', '');
    area.style.position = 'fixed';
    area.style.top = '-9999px';
    area.style.opacity = '0';
    document.body.appendChild(area);
    area.select();
    area.setSelectionRange(0, area.value.length);
    var ok = false;
    try { ok = document.execCommand('copy'); } catch (e) {}
    document.body.removeChild(area);
    return ok;
  }

  function copyText(text) {
    if (!text) return Promise.resolve(false);
    if (navigator.clipboard && window.isSecureContext) {
      return navigator.clipboard.writeText(text).then(function () { return true; }).catch(function () { return legacyCopy(text); });
    }
    return Promise.resolve(legacyCopy(text));
  }

  function flashCopied(btn, label, original, ok) {
    if (!btn) return;
    if (!ok) {
      if (label) label.textContent = 'Copy failed';
    } else {
      btn.classList.add('copied');
      if (label) label.textContent = 'Copied!';
    }
    clearTimeout(btn._copyTimer);
    btn._copyTimer = window.setTimeout(function () {
      btn.classList.remove('copied');
      if (label) label.textContent = original;
    }, 1600);
  }

  document.addEventListener('click', function (e) {
    var btn = e.target.closest('.copy-btn');
    if (!btn) return;
    var code = btn.getAttribute('data-copy') || '';
    var label = btn.querySelector('.copy-label');
    copyText(code).then(function (ok) { flashCopied(btn, label, 'Copy Code', ok); });
  });

  if (copyGenerated) {
    copyGenerated.addEventListener('click', function () {
      var code = codeText ? (codeText.dataset.code || codeText.textContent.trim()) : '';
      copyText(code).then(function (ok) { flashCopied(copyGenerated, copyGeneratedLabel, 'Copy Code', ok); });
    });
  }
})();
(function () {
  var search = document.getElementById('codeSearch');
  var statusFilter = document.getElementById('statusFilter');
  var typeFilter = document.getElementById('typeFilter');
  var applyBtn = document.getElementById('applyFilters');
  var resetBtn = document.getElementById('clearFilters');
  var visibleMeta = document.getElementById('visibleMeta');
  var footVisible = document.getElementById('footVisibleCount');
  var footTotal = document.getElementById('footTotalCount');
  var statTotal = document.getElementById('statTotal');
  var statActive = document.getElementById('statActive');
  var statUsed = document.getElementById('statUsed');
  var statExpired = document.getElementById('statExpired');

  function getRows() {
    return Array.prototype.slice.call(document.querySelectorAll('#codesTable tbody tr.code-row'));
  }

  function updateStats() {
    var rows = getRows();
    var active = 0, used = 0, expired = 0;
    rows.forEach(function (row) {
      if (row.dataset.status === 'active') active++;
      else if (row.dataset.status === 'used') used++;
      else if (row.dataset.status === 'expired') expired++;
    });
    if (statTotal) statTotal.textContent = rows.length;
    if (statActive) statActive.textContent = active;
    if (statUsed) statUsed.textContent = used;
    if (statExpired) statExpired.textContent = expired;
  }

  function applyFilters() {
    var query = search ? search.value.trim().toLowerCase() : '';
    var chosenStatus = statusFilter ? statusFilter.value : 'all';
    var chosenType = typeFilter ? typeFilter.value : 'all';
    var rows = getRows();
    var shown = 0;

    rows.forEach(function (row) {
      var haystack = [
        row.dataset.code || '',
        row.dataset.member || '',
        row.dataset.type || '',
        row.dataset.status || ''
      ].join(' ').toLowerCase();
      var ok = (!query || haystack.indexOf(query) !== -1);
      if (ok && chosenStatus !== 'all' && row.dataset.status !== chosenStatus) ok = false;
      if (ok && chosenType !== 'all' && row.dataset.type !== chosenType) ok = false;
      row.hidden = !ok;
      if (ok) shown++;
    });

    var total = rows.length;
    var noResults = document.getElementById('noResultsRow');
    var emptyTitle = document.getElementById('emptyTitle');
    var emptyCopy = document.getElementById('emptyCopy');
    var emptyAction = document.getElementById('emptyAction');
    if (visibleMeta) visibleMeta.textContent = total === 0 ? 'No codes' : shown + ' of ' + total + (total === 1 ? ' code' : ' codes');
    if (footVisible) footVisible.textContent = shown;
    if (footTotal) footTotal.textContent = total;
    if (noResults) noResults.hidden = shown !== 0;

    if (shown === 0) {
      if (total === 0) {
        if (emptyTitle) emptyTitle.textContent = 'No access codes yet';
        if (emptyCopy) emptyCopy.textContent = 'Generate your first single-use code and share it with a new member.';
        if (emptyAction) {
          emptyAction.textContent = 'Generate Code';
          emptyAction.dataset.mode = 'generate';
        }
      } else {
        if (emptyTitle) emptyTitle.textContent = 'No codes match your filters';
        if (emptyCopy) emptyCopy.textContent = 'Try another search, status, or code type.';
        if (emptyAction) {
          emptyAction.textContent = 'Clear filters';
          emptyAction.dataset.mode = 'clear';
        }
      }
    }
  }

  function resetFilters() {
    if (search) search.value = '';
    if (statusFilter) statusFilter.value = 'all';
    if (typeFilter) typeFilter.value = 'all';
    applyFilters();
    if (search) search.focus();
  }

  if (search) search.addEventListener('input', applyFilters);
  if (statusFilter) statusFilter.addEventListener('change', applyFilters);
  if (typeFilter) typeFilter.addEventListener('change', applyFilters);
  if (applyBtn) applyBtn.addEventListener('click', applyFilters);
  if (resetBtn) resetBtn.addEventListener('click', resetFilters);
  document.addEventListener('click', function (e) {
    var action = e.target && e.target.closest ? e.target.closest('#emptyAction') : null;
    if (!action) return;
    if (action.dataset.mode === 'generate') {
      var opener = document.getElementById('openGenerateModal');
      if (opener) opener.click();
    } else {
      resetFilters();
    }
  });

  window.fitxRefreshCodes = function () {
    updateStats();
    applyFilters();
  };

  updateStats();
  applyFilters();
})();

document.addEventListener('fitx:live-updated', function (e) {
  var key = e.detail && e.detail.key;
  if (key === 'codes-rows' && typeof window.fitxRefreshCodes === 'function') {
    window.fitxRefreshCodes();
  }
});
</script>
</body>
</html>
