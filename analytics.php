<?php
require_once 'config.php';
if (!isset($_SESSION['user_id'])) { header('Location: index.php'); exit; }
if (($_SESSION['role'] ?? '') !== 'admin') { header('Location: index.php'); exit; }
$admin_name = $_SESSION['full_name'] ?? 'Admin';

$r=$conn->query("SELECT COUNT(*) c FROM users WHERE role='member'"); $total_members=(int)$r->fetch_assoc()['c']; $r->close();
$r=$conn->query("SELECT COUNT(*) c FROM users WHERE role='member' AND MONTH(created_at)=MONTH(NOW()) AND YEAR(created_at)=YEAR(NOW())"); $new_members_month=(int)$r->fetch_assoc()['c']; $r->close();
$r=$conn->query("SELECT COUNT(*) c FROM users WHERE role='member' AND MONTH(created_at)=MONTH(NOW()-INTERVAL 1 MONTH) AND YEAR(created_at)=YEAR(NOW()-INTERVAL 1 MONTH)"); $new_members_last=(int)$r->fetch_assoc()['c']; $r->close();
$r=$conn->query("SELECT COALESCE(SUM(amount),0) t FROM payments WHERE status='paid' AND MONTH(paid_at)=MONTH(NOW()) AND YEAR(paid_at)=YEAR(NOW())"); $revenue_month=(float)$r->fetch_assoc()['t']; $r->close();
$r=$conn->query("SELECT COALESCE(SUM(amount),0) t FROM payments WHERE status='paid' AND MONTH(paid_at)=MONTH(NOW()-INTERVAL 1 MONTH) AND YEAR(paid_at)=YEAR(NOW()-INTERVAL 1 MONTH)"); $revenue_last=(float)$r->fetch_assoc()['t']; $r->close();
$r=$conn->query("SELECT COALESCE(SUM(amount),0) t FROM payments WHERE status='paid'"); $revenue_total=(float)$r->fetch_assoc()['t']; $r->close();
$r=$conn->query("SELECT COUNT(*) c FROM payments WHERE status='pending'"); $pending_payments=(int)$r->fetch_assoc()['c']; $r->close();
$r=$conn->query("SELECT COUNT(*) c FROM workout_logs WHERE MONTH(logged_at)=MONTH(NOW()) AND YEAR(logged_at)=YEAR(NOW())"); $workouts_month=(int)$r->fetch_assoc()['c']; $r->close();

// Charts data
$r=$conn->query("SELECT DATE_FORMAT(created_at,'%b') mn, DATE_FORMAT(created_at,'%Y-%m') mk, COUNT(*) c FROM users WHERE role='member' AND created_at>=DATE_SUB(NOW(),INTERVAL 6 MONTH) GROUP BY mk,mn ORDER BY mk ASC");
$reg_raw=$r->fetch_all(MYSQLI_ASSOC); $r->close();
$reg_data=[]; for($i=5;$i>=0;$i--){$k=date('Y-m',strtotime("-$i months"));$reg_data[$k]=['n'=>date('M',strtotime("-$i months")),'c'=>0];}
foreach($reg_raw as $row){if(isset($reg_data[$row['mk']]))$reg_data[$row['mk']]['c']=$row['c'];}
$reg_max=max(array_column($reg_data,'c')?:[1]);

$r=$conn->query("SELECT DATE_FORMAT(paid_at,'%b') mn, DATE_FORMAT(paid_at,'%Y-%m') mk, SUM(amount) t FROM payments WHERE status='paid' AND paid_at>=DATE_SUB(NOW(),INTERVAL 6 MONTH) GROUP BY mk,mn ORDER BY mk ASC");
$rev_raw=$r->fetch_all(MYSQLI_ASSOC); $r->close();
$rev_data=[]; for($i=5;$i>=0;$i--){$k=date('Y-m',strtotime("-$i months"));$rev_data[$k]=['n'=>date('M',strtotime("-$i months")),'t'=>0];}
foreach($rev_raw as $row){if(isset($rev_data[$row['mk']]))$rev_data[$row['mk']]['t']=(float)$row['t'];}
$rev_max=max(array_column($rev_data,'t')?:[1]);

$r=$conn->query("SELECT DATE_FORMAT(logged_at,'%b') mn, DATE_FORMAT(logged_at,'%Y-%m') mk, COUNT(*) c FROM workout_logs WHERE logged_at>=DATE_SUB(NOW(),INTERVAL 6 MONTH) GROUP BY mk,mn ORDER BY mk ASC");
$wk_raw=$r->fetch_all(MYSQLI_ASSOC); $r->close();
$wk_data=[]; for($i=5;$i>=0;$i--){$k=date('Y-m',strtotime("-$i months"));$wk_data[$k]=['n'=>date('M',strtotime("-$i months")),'c'=>0];}
foreach($wk_raw as $row){if(isset($wk_data[$row['mk']]))$wk_data[$row['mk']]['c']=$row['c'];}
$wk_max=max(array_column($wk_data,'c')?:[1]);

$r=$conn->query("SELECT u.full_name,COUNT(w.id) wc FROM users u JOIN workout_logs w ON w.user_id=u.id WHERE u.role='member' GROUP BY u.id,u.full_name ORDER BY wc DESC LIMIT 5");
$top_members=$r->fetch_all(MYSQLI_ASSOC); $r->close();

$r=$conn->query("SELECT exercise,COUNT(*) c FROM workout_logs GROUP BY exercise ORDER BY c DESC LIMIT 6");
$top_exercises=$r->fetch_all(MYSQLI_ASSOC); $r->close();

$rev_diff=$revenue_month-$revenue_last;
$rev_diff_pct=$revenue_last>0?round(($rev_diff/$revenue_last)*100):0;
$mem_diff=$new_members_month-$new_members_last;
$avg_workouts=$total_members>0?round($workouts_month/$total_members,1):0;

// New members this month
$r=$conn->query("SELECT full_name,email,created_at FROM users WHERE role='member' AND MONTH(created_at)=MONTH(NOW()) AND YEAR(created_at)=YEAR(NOW()) ORDER BY created_at DESC");
$new_this_month=$r->fetch_all(MYSQLI_ASSOC); $r->close();

// Revenue summary
$r=$conn->query("SELECT DATE_FORMAT(paid_at,'%M %Y') ml, SUM(amount) t, COUNT(*) tx FROM payments WHERE status='paid' GROUP BY DATE_FORMAT(paid_at,'%Y-%m') ORDER BY paid_at DESC LIMIT 8");
$rev_summary=$r->fetch_all(MYSQLI_ASSOC); $r->close();

$conn->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8"/>
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover"/>
  <meta name="theme-color" content="#0d0d0d"/>
  <meta name="apple-mobile-web-app-capable" content="yes"/>
  <meta name="apple-mobile-web-app-status-bar-style" content="black"/>
  <title>FitX Admin — Analytics</title>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet"/>
  <style>
    *,*::before,*::after{box-sizing:border-box;margin:0;padding:0}
    :root{--bg:#0d0d0d;--surface:#141414;--card:#1a1a1a;--border:#252525;--border2:#303030;--text:#f0f0f0;--sub:#666;--muted:#999;--red:#dc2626;--red-dim:rgba(220,38,38,0.12);--green:#16a34a;--green-dim:rgba(22,163,74,0.12);--blue:#2563eb;--blue-dim:rgba(37,99,235,0.12);--amber:#d97706;--amber-dim:rgba(217,119,6,0.12);--font:'Inter',sans-serif;--nav-h:56px;--banner-h:140px}
    body{font-family:var(--font);background:var(--bg);color:var(--text);min-height:100vh}
    .sidebar{position:fixed;top:0;left:0;width:240px;height:100vh;background:var(--surface);border-right:1px solid var(--border);z-index:200;display:flex;flex-direction:column}
    .side-brand{display:flex;align-items:center;gap:10px;text-decoration:none;padding:18px 18px 14px;flex-shrink:0}
    .side-logo{width:32px;height:32px;border-radius:6px;background:var(--red);display:flex;align-items:center;justify-content:center;font-weight:700;font-size:13px;color:#fff;flex-shrink:0}
    .side-brand-text{font-size:14px;font-weight:700;color:var(--text)}.side-brand-text span{color:var(--red)}
    .side-nav{flex:1;padding:4px 12px;display:flex;flex-direction:column;gap:2px;overflow-y:auto}
    .side-group-label{font-size:11px;font-weight:700;letter-spacing:0.05em;text-transform:uppercase;color:#888888;padding:0 12px;margin-top:16px;margin-bottom:6px;user-select:none}.side-group-label:first-child{margin-top:4px}
    .side-link{display:flex;align-items:center;gap:9px;padding:9px 12px;border-radius:0 6px 6px 0;font-size:13px;font-weight:500;color:var(--muted);text-decoration:none;border-left:3px solid transparent;transition:all 0.15s;white-space:nowrap}
    .side-link:hover{background:var(--card);color:var(--text)}.side-link.active{background:var(--red-dim);color:var(--red);font-weight:600;border-left-color:var(--red)}
    .side-bottom{border-top:1px solid var(--border);padding:14px;flex-shrink:0}
    .side-chip{display:flex;align-items:center;gap:8px;background:var(--card);border:1px solid var(--border2);border-radius:20px;padding:4px 12px 4px 5px;margin-bottom:8px;min-width:0}
    .side-avatar{width:24px;height:24px;border-radius:50%;background:var(--red);color:#fff;font-size:11px;font-weight:700;display:flex;align-items:center;justify-content:center;flex-shrink:0}
    .side-name{font-size:12px;font-weight:600;color:var(--text);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
    .side-logout{display:block;text-align:center;font-size:12px;color:var(--sub);text-decoration:none;padding:6px 9px;border-radius:5px;border:1px solid var(--border);transition:all 0.15s}
    .side-logout:hover{color:var(--text);border-color:var(--border2)}
    .main{margin-left:240px;min-height:100vh}
    .banner{position:relative;height:var(--banner-h);overflow:hidden;border-bottom:1px solid var(--border)}
    .banner-fallback{position:absolute;inset:0;background:repeating-linear-gradient(90deg,rgba(220,38,38,0.05) 0,rgba(220,38,38,0.05) 1px,transparent 1px,transparent 64px),repeating-linear-gradient(0deg,rgba(220,38,38,0.05) 0,rgba(220,38,38,0.05) 1px,transparent 1px,transparent 64px),linear-gradient(135deg,#130303 0%,#1c0505 50%,#0d0d0d 100%)}
    .banner-overlay{position:absolute;inset:0;background:linear-gradient(to right,rgba(13,13,13,0.88) 0%,rgba(13,13,13,0.5) 55%,rgba(13,13,13,0.15) 100%)}
    .banner-content{position:absolute;inset:0;display:flex;align-items:center;justify-content:space-between;padding:0 40px}
    .banner-eyebrow{font-size:10px;font-weight:700;letter-spacing:2px;text-transform:uppercase;color:var(--red);margin-bottom:6px}
    .banner-title{font-size:22px;font-weight:700;letter-spacing:-0.5px}.banner-sub{font-size:13px;color:var(--muted);margin-top:5px}
    .banner-right{text-align:right}.banner-stat-val{font-size:22px;font-weight:700;line-height:1}.banner-stat-lbl{font-size:11px;color:var(--sub);margin-top:3px}
    .wrapper{max-width:1400px;margin:0 auto;padding:24px 32px}
    .stats-grid{display:grid;grid-template-columns:repeat(4,1fr);gap:12px;margin-bottom:22px}
    .scard{background:var(--card);border:1px solid var(--border);border-radius:8px;padding:18px 20px;display:flex;align-items:center;gap:14px;transition:border-color 0.15s}
    .scard:hover{border-color:var(--border2)}
    .scard-icon{width:44px;height:44px;border-radius:10px;display:flex;align-items:center;justify-content:center;font-size:20px;flex-shrink:0}
    .ic-blue{background:var(--blue-dim)}.ic-green{background:var(--green-dim)}.ic-amber{background:var(--amber-dim)}.ic-red{background:var(--red-dim)}
    .scard-val{font-size:26px;font-weight:700;letter-spacing:-0.5px;line-height:1}
    .scard-lbl{font-size:12px;color:var(--sub);margin-top:3px;font-weight:500}
    .scard-note{font-size:11px;color:var(--muted);margin-top:2px}
    .scard-note.up{color:#4ade80}.scard-note.dn{color:#f87171}
    .section{background:var(--card);border:1px solid var(--border);border-radius:8px;overflow:hidden;margin-bottom:14px}
    .section-head{padding:13px 20px;border-bottom:1px solid var(--border);display:flex;align-items:center;justify-content:space-between;background:rgba(255,255,255,0.018)}
    .section-title{font-size:13px;font-weight:700}
    .section-body{padding:16px 20px}
    .section-empty{padding:28px 20px;text-align:center;font-size:13px;color:var(--sub)}
    .three-col{display:grid;grid-template-columns:1fr 1fr 1fr;gap:14px;margin-bottom:14px}
    .two-col{display:grid;grid-template-columns:1fr 1fr;gap:14px;margin-bottom:14px}
    table{width:100%;border-collapse:collapse}
    thead th{text-align:left;padding:12px 0 10px;font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:1px;color:var(--sub);border-bottom:1px solid var(--border)}
    tbody td{padding:10px 0;font-size:13px;border-bottom:1px solid var(--border);color:var(--muted);vertical-align:middle}
    tbody tr:last-child td{border-bottom:none}
    tbody tr{transition:background 0.1s}
    tbody tr:hover td{color:var(--text)}
    .td-name{font-weight:600;color:var(--text)}.td-email{font-size:11px;color:var(--sub);margin-top:1px}
    .bar-chart{display:flex;align-items:flex-end;gap:8px;height:100px}
    .bar-col{display:flex;flex-direction:column;align-items:center;gap:4px;flex:1;height:100%;justify-content:flex-end}
    .bar-fill{width:100%;border-radius:3px 3px 0 0;min-height:4px;transition:opacity 0.15s}
    .bar-col:hover .bar-fill{opacity:0.8}
    .bar-fill.c-blue{background:#2563eb}.bar-fill.c-green{background:#16a34a}.bar-fill.c-amber{background:#d97706}
    .bar-lbl{font-size:10px;color:var(--sub);font-weight:600}.bar-val{font-size:9px;color:var(--muted)}
    .prog-row{margin-bottom:12px}
    .prog-row:last-child{margin-bottom:0}
    .prog-top{display:flex;justify-content:space-between;font-size:12px;margin-bottom:5px}
    .prog-top span:last-child{color:var(--sub)}
    .prog-bar{height:5px;background:var(--border);border-radius:3px}
    .prog-fill{height:100%;border-radius:3px}
    .rank{width:20px;font-size:11px;font-weight:700;color:var(--sub)}
    .kpi-row{display:grid;grid-template-columns:repeat(3,1fr);gap:12px}
    .kpi-card{background:var(--surface);border:1px solid var(--border);border-radius:8px;padding:16px;text-align:center}
    .kpi-icon{font-size:18px;margin-bottom:6px}
    .kpi-val{font-size:22px;font-weight:700;margin-bottom:3px}
    .kpi-lbl{font-size:10px;color:var(--sub);font-weight:600;text-transform:uppercase;letter-spacing:0.5px}
    /* ===== RESPONSIVE (iPhone / iPad) ===== */
    html { -webkit-text-size-adjust: 100%; }
    .topbar, .backdrop { display: none; }
    .section-body { overflow-x: auto; -webkit-overflow-scrolling: touch; }
    .td-name, .td-email { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 240px; }
    .cell-ellip { display: inline-block; vertical-align: top; min-width: 0; max-width: 240px; overflow: hidden; white-space: nowrap; text-overflow: ellipsis; }
    @supports (height: 100dvh) { body, .main { min-height: 100dvh; } .sidebar { height: 100dvh; } }
    @media (max-width: 1100px) { .stats-grid, .three-col { grid-template-columns: 1fr 1fr !important; } }
    @media (max-width: 900px) { .two-col { grid-template-columns: 1fr !important; } .kpi-row { grid-template-columns: 1fr !important; } }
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
    }
    @media (max-width: 768px) { .banner-right { display: none; } }
    @media (max-width: 600px) {
      :root { --banner-h: 120px; }
      .stats-grid { grid-template-columns: repeat(2, 1fr) !important; gap: 10px; }
      .three-col { grid-template-columns: 1fr !important; }
      .banner-content { padding: 0 18px; }
      .banner-title { font-size: 22px; }
      .banner-sub { font-size: 12px; }
      .scard { padding: 14px; gap: 10px; }
      .scard-icon { width: 36px; height: 36px; font-size: 17px; }
      .scard-val { font-size: 22px; }
      .section-head { padding: 12px 16px; }
      .section-body { padding: 14px 16px; }
    }
  </style>
</head>
<body>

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
  <a href="admin.php" class="side-brand"><div class="side-logo">FX</div><div class="side-brand-text">FitX <span>Admin</span></div></a>
  <nav class="side-nav">
    <div class="side-group-label">Main</div>
    <a href="admin.php" class="side-link">⊞ Dashboard</a>

    <div class="side-group-label">Membership &amp; Sales</div>
    <a href="all_members.php" class="side-link">👥 Members</a>
    <a href="payments.php" class="side-link">💳 Payments</a>

    <div class="side-group-label">Access &amp; Hardware</div>
    <a href="admin_access_codes.php" class="side-link">🔑 Access Codes</a>
    <a href="admin_enroll_rfid.php" class="side-link">🏷️ Enroll RFID</a>
    <a href="admin_checkin.php" class="side-link">🚪 Check-In Kiosk</a>

    <div class="side-group-label">System</div>
    <a href="analytics.php" class="side-link active">📊 Analytics</a>
    <a href="settings.php" class="side-link">⚙️ Settings</a>
  </nav>
  <div class="side-bottom">
    <div class="side-chip"><div class="side-avatar"><?= strtoupper(substr($admin_name,0,1)) ?></div><span class="side-name"><?= htmlspecialchars($admin_name) ?></span></div>
    <a href="logout.php" class="side-logout">Log out</a>
  </div>
</aside>

<div class="main">

<div class="banner">
  <div class="banner-fallback"></div><div class="banner-overlay"></div>
  <div class="banner-content">
    <div>
      <div class="banner-eyebrow">Admin — Insights</div>
      <div class="banner-title">Analytics</div>
      <div class="banner-sub">System overview — <?= date('F Y') ?></div>
    </div>
    <div class="banner-right">
      <div class="banner-stat-val" style="color:#4ade80">₱<?= number_format($revenue_total,0) ?></div>
      <div class="banner-stat-lbl">Total verified revenue</div>
    </div>
  </div>
</div>

<div class="wrapper">

  <div class="stats-grid">
    <div class="scard"><div class="scard-icon ic-blue">👥</div><div><div class="scard-val" style="color:#60a5fa"><?= $total_members ?></div><div class="scard-lbl">Total Members</div><div class="scard-note <?= $mem_diff>=0?'up':'dn' ?>"><?= $mem_diff>=0?'↑':'↓' ?> <?= abs($mem_diff) ?> vs last month</div></div></div>
    <div class="scard"><div class="scard-icon ic-green">💰</div><div><div class="scard-val" style="color:#4ade80;font-size:20px;">₱<?= number_format($revenue_month,0) ?></div><div class="scard-lbl">Revenue This Month</div><div class="scard-note <?= $rev_diff>=0?'up':'dn' ?>"><?= $rev_diff>=0?'↑':'↓' ?> <?= abs($rev_diff_pct) ?>% vs last month</div></div></div>
    <div class="scard"><div class="scard-icon ic-amber">🏋️</div><div><div class="scard-val" style="color:#fbbf24"><?= $workouts_month ?></div><div class="scard-lbl">Workouts This Month</div><div class="scard-note">All members combined</div></div></div>
    <div class="scard"><div class="scard-icon ic-red">💳</div><div><div class="scard-val" style="color:#f87171;font-size:20px;">₱<?= number_format($revenue_total,0) ?></div><div class="scard-lbl">Total Revenue</div><div class="scard-note">All time verified</div></div></div>
  </div>

  <!-- Charts row -->
  <div class="three-col">
    <div class="section">
      <div class="section-head"><span class="section-title">New Members</span><span style="font-size:12px;color:var(--sub)">Last 6 months</span></div>
      <div class="section-body">
        <div class="bar-chart">
          <?php foreach($reg_data as $m): ?><div class="bar-col"><div class="bar-val"><?= $m['c']>0?$m['c']:'' ?></div><div class="bar-fill c-blue" style="height:<?= $reg_max>0?round(($m['c']/$reg_max)*100):4 ?>%"></div><div class="bar-lbl"><?= $m['n'] ?></div></div><?php endforeach; ?>
        </div>
      </div>
    </div>
    <div class="section">
      <div class="section-head"><span class="section-title">Revenue</span><span style="font-size:12px;color:var(--sub)">Last 6 months</span></div>
      <div class="section-body">
        <div class="bar-chart">
          <?php foreach($rev_data as $m): ?><div class="bar-col"><div class="bar-val"><?= $m['t']>0?'₱'.number_format($m['t'],0):'' ?></div><div class="bar-fill c-green" style="height:<?= $rev_max>0?round(($m['t']/$rev_max)*100):4 ?>%"></div><div class="bar-lbl"><?= $m['n'] ?></div></div><?php endforeach; ?>
        </div>
      </div>
    </div>
    <div class="section">
      <div class="section-head"><span class="section-title">Workouts Logged</span><span style="font-size:12px;color:var(--sub)">Last 6 months</span></div>
      <div class="section-body">
        <div class="bar-chart">
          <?php foreach($wk_data as $m): ?><div class="bar-col"><div class="bar-val"><?= $m['c']>0?$m['c']:'' ?></div><div class="bar-fill c-amber" style="height:<?= $wk_max>0?round(($m['c']/$wk_max)*100):4 ?>%"></div><div class="bar-lbl"><?= $m['n'] ?></div></div><?php endforeach; ?>
        </div>
      </div>
    </div>
  </div>

  <!-- Quick stats + Top members / exercises -->
  <div class="two-col">
    <div class="section">
      <div class="section-head"><span class="section-title">Quick Stats</span></div>
      <div class="section-body">
        <div class="kpi-row">
          <div class="kpi-card"><div class="kpi-icon">⏳</div><div class="kpi-val" style="color:#fbbf24"><?= $pending_payments ?></div><div class="kpi-lbl">Pending Payments</div></div>
          <div class="kpi-card"><div class="kpi-icon">📊</div><div class="kpi-val" style="color:#60a5fa"><?= $avg_workouts ?></div><div class="kpi-lbl">Avg Workouts / Member</div></div>
          <div class="kpi-card"><div class="kpi-icon"><?= $rev_diff_pct>=0?'📈':'📉' ?></div><div class="kpi-val" style="color:<?= $rev_diff_pct>=0?'#4ade80':'#f87171' ?>"><?= $rev_diff_pct>=0?'+':'' ?><?= $rev_diff_pct ?>%</div><div class="kpi-lbl">Revenue Growth</div></div>
        </div>
      </div>
    </div>

    <div style="display:flex;flex-direction:column;gap:14px;">
      <div class="section">
        <div class="section-head"><span class="section-title">Most Active Members</span><span style="font-size:12px;color:var(--sub)">By total workouts</span></div>
        <?php if(empty($top_members)): ?><div class="section-empty">No workout data yet.</div>
        <?php else: ?>
        <div class="section-body">
          <table>
            <thead><tr><th>Member</th><th>Workouts</th></tr></thead>
            <tbody>
              <?php foreach($top_members as $i=>$m): ?>
              <tr>
                <td><div style="display:flex;align-items:center;gap:8px;"><span class="rank"><?= $i+1 ?>.</span><span class="cell-ellip" style="font-weight:600;color:var(--text)"><?= htmlspecialchars($m['full_name']) ?></span></div></td>
                <td style="font-weight:700;color:var(--text)"><?= $m['wc'] ?></td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <?php endif; ?>
      </div>

      <div class="section">
        <div class="section-head"><span class="section-title">Top Exercises</span><span style="font-size:12px;color:var(--sub)">Most logged gym-wide</span></div>
        <?php if(empty($top_exercises)): ?><div class="section-empty">No exercise data yet.</div>
        <?php else: $ex_max=$top_exercises[0]['c']; ?>
        <div class="section-body">
          <?php foreach($top_exercises as $ex): ?>
          <div class="prog-row"><div class="prog-top"><span style="font-weight:600;color:var(--text)"><?= htmlspecialchars($ex['exercise']) ?></span><span><?= $ex['c'] ?> times</span></div><div class="prog-bar"><div class="prog-fill" style="width:<?= $ex_max>0?round(($ex['c']/$ex_max)*100):4 ?>%;background:#2563eb"></div></div></div>
          <?php endforeach; ?>
        </div>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <!-- New members + Revenue summary -->
  <div class="two-col">
    <div class="section">
      <div class="section-head"><span class="section-title">New Members This Month</span><span style="font-size:12px;color:var(--sub)"><?= date('F Y') ?></span></div>
      <?php if(empty($new_this_month)): ?><div class="section-empty">No new members this month.</div>
      <?php else: ?>
      <div class="section-body">
        <table>
          <thead><tr><th>Member</th><th>Joined</th></tr></thead>
          <tbody>
            <?php foreach($new_this_month as $m): ?>
            <tr>
              <td><div class="td-name"><?= htmlspecialchars($m['full_name']) ?></div><div class="td-email"><?= htmlspecialchars($m['email']) ?></div></td>
              <td style="font-size:12px;"><?= date('M j',strtotime($m['created_at'])) ?></td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php endif; ?>
    </div>

    <div class="section">
      <div class="section-head"><span class="section-title">Revenue Summary</span><span style="font-size:12px;color:var(--sub)">All time</span></div>
      <?php if(empty($rev_summary)): ?><div class="section-empty">No verified payments yet.</div>
      <?php else: ?>
      <div class="section-body">
        <table>
          <thead><tr><th>Month</th><th>Transactions</th><th>Revenue</th></tr></thead>
          <tbody>
            <?php foreach($rev_summary as $rs): ?>
            <tr><td style="font-weight:600;color:var(--text)"><span class="cell-ellip"><?= $rs['ml'] ?></span></td><td><?= $rs['tx'] ?></td><td style="font-weight:700;color:#4ade80">₱<?= number_format($rs['t'],0) ?></td></tr>
            <?php endforeach; ?>
            <tr><td style="font-weight:700;color:var(--text)">All Time Total</td><td></td><td style="font-weight:700;color:#4ade80;font-size:15px;">₱<?= number_format($revenue_total,0) ?></td></tr>
          </tbody>
        </table>
      </div>
      <?php endif; ?>
    </div>
  </div>

</div><!-- /.main -->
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
</script>
</body>
</html>