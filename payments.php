<?php
require_once 'config.php';
if (!isset($_SESSION['user_id'])) { header('Location: index.php'); exit; }
if (($_SESSION['role'] ?? '') !== 'admin') { header('Location: index.php'); exit; }
$admin_name = $_SESSION['full_name'] ?? 'Admin';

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

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['payment_id'])) {
    $payment_id = (int)($_POST['payment_id'] ?? 0);

    $stmt = $conn->prepare("SELECT id, user_id, description, amount FROM payments WHERE id = ? AND status = 'pending' LIMIT 1");
    $stmt->bind_param("i", $payment_id);
    $stmt->execute();
    $payment = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if ($payment) {
        $duration_days = payment_plan_days($payment['description'], (float)$payment['amount']);

        $stmt = $conn->prepare("SELECT MAX(expires_at) AS current_expiry FROM payments WHERE user_id = ? AND status = 'paid'");
        $stmt->bind_param("i", $payment['user_id']);
        $stmt->execute();
        $current_expiry = $stmt->get_result()->fetch_assoc()['current_expiry'] ?? null;
        $stmt->close();

        $stmt = $conn->prepare("UPDATE payments SET status = 'paid', paid_at = NOW(), expires_at = DATE_ADD(IF(? IS NULL OR ? < CURDATE(), CURDATE(), ?), INTERVAL ? DAY), plan_duration_days = ? WHERE id = ? AND status = 'pending'");
        $stmt->bind_param("sssiii", $current_expiry, $current_expiry, $current_expiry, $duration_days, $duration_days, $payment_id);
        $stmt->execute();
        $stmt->close();
    }

    header('Location: payments.php?approved=1');
    exit;
}

$filter = $_GET['status'] ?? 'pending';
if (!in_array($filter, ['all', 'paid', 'pending'], true)) $filter = 'pending';

$where = "1=1";
if ($filter === 'paid') $where = "p.status = 'paid'";
if ($filter === 'pending') $where = "p.status = 'pending'";

$r = $conn->query("
    SELECT p.id AS payment_id, p.description, p.amount, p.status, p.paid_at,
           p.proof_file, p.reference_number,
           u.id AS user_id, u.full_name, u.email, u.tier
    FROM payments p JOIN users u ON u.id = p.user_id
    WHERE $where ORDER BY (p.status='pending') DESC, p.paid_at DESC
");
$rows = $r ? $r->fetch_all(MYSQLI_ASSOC) : [];
if ($r) $r->close();

// Stats
$r = $conn->query("SELECT COUNT(*) c FROM payments WHERE status='pending'"); $pending_count = (int)$r->fetch_assoc()['c']; $r->close();
$r = $conn->query("SELECT COUNT(*) c FROM payments WHERE status='paid'"); $paid_count = (int)$r->fetch_assoc()['c']; $r->close();
$r = $conn->query("SELECT COUNT(*) c FROM users WHERE tier='premium'"); $premium_count = (int)$r->fetch_assoc()['c']; $r->close();
$r = $conn->query("SELECT COALESCE(SUM(amount),0) t FROM payments WHERE status='paid' AND MONTH(paid_at)=MONTH(NOW()) AND YEAR(paid_at)=YEAR(NOW())"); $revenue_month = (float)$r->fetch_assoc()['t']; $r->close();
$r = $conn->query("SELECT COALESCE(SUM(amount),0) t FROM payments WHERE status='paid'"); $revenue_all = (float)$r->fetch_assoc()['t']; $r->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8"/>
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover"/>
  <meta name="theme-color" content="#0d0d0d"/>
  <meta name="apple-mobile-web-app-capable" content="yes"/>
  <meta name="apple-mobile-web-app-status-bar-style" content="black"/>
  <title>FitX Admin — Payments</title>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet"/>
  <style>
    *,*::before,*::after{box-sizing:border-box;margin:0;padding:0}
    :root{
      --bg:#0d0d0d;--surface:#141414;--card:#1a1a1a;--border:#252525;--border2:#303030;
      --text:#f0f0f0;--sub:#666;--muted:#999;
      --red:#dc2626;--red-dim:rgba(220,38,38,0.12);
      --green:#16a34a;--green-dim:rgba(22,163,74,0.12);
      --blue:#2563eb;--blue-dim:rgba(37,99,235,0.12);
      --amber:#d97706;--amber-dim:rgba(217,119,6,0.12);
      --font:'Inter',sans-serif;--nav-h:56px;--banner-h:140px
    }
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
    .banner-title{font-size:22px;font-weight:700;letter-spacing:-0.5px}
    .banner-sub{font-size:13px;color:var(--muted);margin-top:5px}
    .banner-right{text-align:right}.banner-stat-val{font-size:22px;font-weight:700;line-height:1}
    .banner-stat-lbl{font-size:11px;color:var(--sub);margin-top:3px}

    .wrapper{max-width:1400px;margin:0 auto;padding:24px 32px}

    .info-bar{background:var(--blue-dim);border:1px solid rgba(37,99,235,0.25);border-radius:8px;padding:12px 16px;margin-bottom:20px;font-size:12px;color:#93c5fd;display:flex;align-items:center;gap:10px}
    .info-bar strong{color:#60a5fa}

    .stats-grid{display:grid;grid-template-columns:repeat(4,1fr);gap:12px;margin-bottom:22px}
    .scard{background:var(--card);border:1px solid var(--border);border-radius:8px;padding:18px 20px;display:flex;align-items:center;gap:14px}
    .scard-icon{width:44px;height:44px;border-radius:10px;display:flex;align-items:center;justify-content:center;font-size:20px;flex-shrink:0}
    .ic-blue{background:var(--blue-dim)}.ic-green{background:var(--green-dim)}.ic-amber{background:var(--amber-dim)}.ic-red{background:var(--red-dim)}
    .scard-val{font-size:26px;font-weight:700;letter-spacing:-0.5px;line-height:1}
    .scard-lbl{font-size:12px;color:var(--sub);margin-top:3px;font-weight:500}
    .scard-note{font-size:11px;color:var(--muted);margin-top:2px}

    .section{background:var(--card);border:1px solid var(--border);border-radius:8px;overflow:hidden;margin-bottom:14px}
    .section-head{padding:13px 20px;border-bottom:1px solid var(--border);display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;background:rgba(255,255,255,0.018)}
    .section-title{font-size:13px;font-weight:700}
    .section-body{padding:0 20px 16px}
    .section-empty{padding:28px 20px;text-align:center;font-size:13px;color:var(--sub)}
    .filter-bar{display:flex;gap:6px;align-items:center}
    .filter-link{font-size:12px;padding:5px 11px;border-radius:6px;border:1px solid var(--border);color:var(--muted);text-decoration:none;transition:all 0.15s}
    .filter-link:hover{color:var(--text);border-color:var(--border2)}.filter-link.on{background:var(--blue-dim);border-color:#60a5fa;color:#60a5fa;font-weight:600}

    .pill{display:inline-block;font-size:10px;font-weight:700;padding:3px 8px;border-radius:4px}
    .pill.paid{background:var(--green-dim);color:#4ade80}
    .pill.pending{background:var(--amber-dim);color:#fbbf24}
    table{width:100%;border-collapse:collapse}
    thead th{text-align:left;padding:12px 0 10px;font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:1px;color:var(--sub);border-bottom:1px solid var(--border)}
    tbody td{padding:11px 0;font-size:13px;border-bottom:1px solid var(--border);color:var(--muted);vertical-align:middle}
    tbody tr:last-child td{border-bottom:none}
    .td-name{font-weight:600;color:var(--text)}.td-email{font-size:11px;color:var(--sub);margin-top:1px}
    .btn-proof{display:inline-block;background:var(--blue-dim);color:#60a5fa;border:1px solid rgba(96,165,250,0.3);border-radius:5px;padding:5px 10px;font-size:11px;font-weight:600;text-decoration:none;transition:all 0.15s}
    .btn-proof:hover{background:rgba(37,99,235,0.2)}
    .tier-badge{display:inline-block;font-size:10px;font-weight:700;padding:2px 7px;border-radius:4px}
    .tier-premium{background:var(--amber-dim);color:#fbbf24}
    .tier-basic{background:var(--border);color:var(--muted)}
    .ref{display:inline-block;font-family:monospace;font-size:11px;background:var(--surface);border:1px solid var(--border2);color:#60a5fa;padding:3px 8px;border-radius:5px}
    .approve-form{display:flex;gap:6px;align-items:center}
    .pill.duration{background:var(--blue-dim);color:#60a5fa}
    .btn-approve{background:var(--green);color:#fff;border:none;border-radius:5px;padding:6px 12px;font-family:var(--font);font-size:12px;font-weight:700;cursor:pointer}
    .btn-approve:hover{background:#128a3c}

    /* ===== RESPONSIVE (iPhone / iPad) ===== */
    html { -webkit-text-size-adjust: 100%; }
    .topbar, .backdrop { display: none; }
    .section-body { overflow-x: auto; -webkit-overflow-scrolling: touch; }
    .td-name, .td-email { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 240px; }
    .cell-ellip { display: inline-block; vertical-align: top; min-width: 0; max-width: 240px; overflow: hidden; white-space: nowrap; text-overflow: ellipsis; }
    @supports (height: 100dvh) { body, .main { min-height: 100dvh; } .sidebar { height: 100dvh; } }
    @media (max-width: 1100px) { .stats-grid { grid-template-columns: 1fr 1fr !important; } }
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
      .banner-content { padding: 0 18px; }
      .banner-title { font-size: 22px; }
      .banner-sub { font-size: 12px; }
      .scard { padding: 14px; gap: 10px; }
      .scard-icon { width: 36px; height: 36px; font-size: 17px; }
      .scard-val { font-size: 22px; }
      .section-head { padding: 12px 16px; }
      .section-body { padding: 0 16px 14px; }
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
  <a href="admin.php" class="side-brand">
    <div class="side-logo">FX</div>
    <div class="side-brand-text">FitX <span>Admin</span></div>
  </a>
  <nav class="side-nav">
    <div class="side-group-label">Main</div>
    <a href="admin.php" class="side-link">⊞ Dashboard</a>

    <div class="side-group-label">Membership &amp; Sales</div>
    <a href="all_members.php" class="side-link">👥 Members</a>
    <a href="payments.php" class="side-link active">💳 Payments</a>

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

<div class="banner">
  <div class="banner-fallback"></div>
  <div class="banner-overlay"></div>
  <div class="banner-content">
    <div>
      <div class="banner-eyebrow">Admin — Finance</div>
      <div class="banner-title">Payments</div>
      <div class="banner-sub">Review reference numbers, approve pending payments, and track revenue</div>
    </div>
    <div class="banner-right">
      <div class="banner-stat-val" style="color:#4ade80">₱<?= number_format($revenue_month, 0) ?></div>
      <div class="banner-stat-lbl">Revenue this month</div>
    </div>
  </div>
</div>

<div class="wrapper">

  <?php if (isset($_GET['approved'])): ?>
    <div class="info-bar" style="background:var(--green-dim);border-color:rgba(22,163,74,0.25);color:#86efac;">
      <span style="font-size:18px;">✅</span>
      <span><strong>Payment approved</strong> — membership activated.</span>
    </div>
  <?php endif; ?>

  <div class="info-bar">
    <span style="font-size:18px;">🧾</span>
    <span>
      Members submit a <strong>reference number</strong> (plus optional proof photo) when they pay.
      Review it here and approve to activate their plan.
    </span>
  </div>

  <div class="stats-grid">

    <div class="scard">
      <div class="scard-icon ic-amber">⏳</div>
      <div>
        <div class="scard-val" style="color:#fbbf24"><?= $pending_count ?></div>
        <div class="scard-lbl">Pending Approval</div>
        <div class="scard-note">Needs review</div>
      </div>
    </div>

    <div class="scard">
      <div class="scard-icon ic-green">✅</div>
      <div>
        <div class="scard-val" style="color:#4ade80"><?= $paid_count ?></div>
        <div class="scard-lbl">Total Transactions</div>
        <div class="scard-note">All time</div>
      </div>
    </div>

    <div class="scard">
      <div class="scard-icon ic-blue">📅</div>
      <div>
        <div class="scard-val" style="color:#60a5fa;font-size:20px;">₱<?= number_format($revenue_month, 0) ?></div>
        <div class="scard-lbl">Revenue this month</div>
        <div class="scard-note"><?= date('F Y') ?></div>
      </div>
    </div>

    <div class="scard">
      <div class="scard-icon ic-red">💰</div>
      <div>
        <div class="scard-val" style="font-size:20px;">₱<?= number_format($revenue_all, 0) ?></div>
        <div class="scard-lbl">Total Revenue</div>
        <div class="scard-note">All time</div>
      </div>
    </div>

  </div>

  <div class="section">

    <div class="section-head">
      <span class="section-title">Transaction Records</span>
      <div class="filter-bar">
        <span style="font-size:12px;color:var(--sub)">Filter:</span>
        <a href="payments.php?status=pending" class="filter-link <?= $filter==='pending'?'on':'' ?>">Pending</a>
        <a href="payments.php?status=paid"    class="filter-link <?= $filter==='paid'?'on':'' ?>">Paid</a>
        <a href="payments.php?status=all"     class="filter-link <?= $filter==='all'?'on':'' ?>">All</a>
      </div>
    </div>

    <?php if (empty($rows)): ?>
      <div class="section-empty">No transactions found.</div>
    <?php else: ?>

    <div class="section-body" style="overflow-x:auto;">
      <table>
        <thead>
          <tr>
            <th>Member</th>
            <th>Description</th>
            <th>Amount</th>
            <th>Reference #</th>
            <th>Proof</th>
            <th>Status</th>
            <th>Date / Action</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($rows as $row): ?>
          <tr>

            <td>
              <div class="td-name"><?= htmlspecialchars($row['full_name']) ?></div>
              <div class="td-email"><?= htmlspecialchars($row['email']) ?></div>
            </td>

            <td><span class="cell-ellip"><?= htmlspecialchars($row['description']) ?></span></td>

            <td style="color:var(--text);font-weight:600;">
              ₱<?= number_format((float)$row['amount'], 0) ?>
            </td>

            <td><span class="ref">#<?= htmlspecialchars($row['reference_number'] ?? 'none') ?></span></td>

            <td>
              <?php if (!empty($row['proof_file'])):
                $raw  = $row['proof_file'];
                $base = (strpos($raw, 'uploads/') === false) ? 'uploads/proofs/' . $raw : $raw;
                $path = file_exists($base) ? $base : '../' . $base;
              ?>
                <a href="<?= htmlspecialchars($path) ?>" target="_blank" class="btn-proof">View Proof</a>
              <?php else: ?>
                <span style="font-size:11px;color:var(--sub);">No Upload</span>
              <?php endif; ?>
            </td>

            <td>
              <?php if ($row['status'] === 'paid'): ?>
                <span class="pill paid">✓ Paid</span>
              <?php else: ?>
                <span class="pill pending">⏳ Pending</span>
              <?php endif; ?>
            </td>

            <td style="font-size:12px;">
              <?php if ($row['status'] === 'paid'): ?>
                <?= date('M j, Y g:i A', strtotime($row['paid_at'])) ?>
              <?php else: ?>
                <div class="approve-form">
                  <span class="pill duration" title="Duration is set automatically from the member's purchased plan"><?= htmlspecialchars(payment_plan_label(payment_plan_days($row['description'], (float)$row['amount']))) ?></span>
                  <form method="POST">
                    <input type="hidden" name="payment_id" value="<?= (int)$row['payment_id'] ?>">
                    <button type="submit" class="btn-approve">Approve</button>
                  </form>
                </div>
              <?php endif; ?>
            </td>

          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>

    <?php endif; ?>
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