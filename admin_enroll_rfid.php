<?php
require_once 'config.php';
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    header('Location: index.php'); exit;
}
$admin_name = $_SESSION['full_name'] ?? 'Admin';

$message = '';
$messageType = 'info';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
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

$members = $conn->query("SELECT id, full_name, email, rfid_card_id FROM users WHERE role = 'member' ORDER BY full_name");
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8"/>
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover"/>
  <meta name="theme-color" content="#0d0d0d"/>
  <meta name="apple-mobile-web-app-capable" content="yes"/>
  <meta name="apple-mobile-web-app-status-bar-style" content="black"/>
  <title>FitX Admin — Enroll RFID</title>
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

    /* HEADER STRIP */
    .pagehead { border-bottom: 1px solid var(--border); padding: 22px 32px; background: linear-gradient(135deg, #130303 0%, #1c0505 50%, #0d0d0d 100%); }
    .pagehead-eyebrow { font-size: 10px; font-weight: 700; letter-spacing: 2px; text-transform: uppercase; color: var(--red); margin-bottom: 6px; }
    .pagehead-title { font-size: 22px; font-weight: 700; letter-spacing: -0.5px; }
    .pagehead-sub { font-size: 13px; color: var(--muted); margin-top: 5px; }

    /* MAIN */
    .wrapper { max-width: 900px; margin: 0 auto; padding: 28px 32px; }
    .alert { font-size: 13px; padding: 10px 16px; border-radius: 7px; margin-bottom: 20px; font-weight: 500; }
    .alert.success { background: var(--green-dim); border: 1px solid rgba(22,163,74,0.2); color: #4ade80; }
    .alert.error   { background: var(--red-dim);   border: 1px solid rgba(220,38,38,0.25); color: #f87171; }

    /* Section */
    .section { background: var(--card); border: 1px solid var(--border); border-radius: 8px; overflow: hidden; margin-bottom: 20px; }
    .section-head { padding: 13px 20px; border-bottom: 1px solid var(--border); background: rgba(255,255,255,0.018); }
    .section-title { font-size: 13px; font-weight: 700; }
    .section-body { padding: 20px; }

    label { display: block; font-size: 10px; font-weight: 700; text-transform: uppercase; letter-spacing: 1px; color: var(--sub); margin-bottom: 6px; margin-top: 16px; }
    label:first-of-type { margin-top: 0; }
    select, input[type="text"] {
        width: 100%; background: var(--surface); border: 1px solid var(--border2); border-radius: 6px;
        padding: 11px 12px; font-family: var(--font); font-size: 14px; color: var(--text); outline: none;
    }
    select:focus, input[type="text"]:focus { border-color: #60a5fa; }
    #cardInput { border: 2px solid var(--red); background: var(--red-dim); font-weight: 700; letter-spacing: 1px; }
    #cardInput:focus { border-color: var(--red); box-shadow: 0 0 0 3px rgba(220,38,38,0.15); }
    .hint { font-size: 11px; color: var(--sub); margin-top: 6px; }

    .btn-primary {
        margin-top: 20px; width: 100%; background: var(--red); color: #fff; border: none; border-radius: 6px;
        padding: 12px; font-family: var(--font); font-size: 14px; font-weight: 700; cursor: pointer; transition: background 0.15s;
    }
    .btn-primary:hover { background: var(--red-mid); }

    table { width: 100%; border-collapse: collapse; }
    thead th { text-align: left; padding: 12px 20px 10px; font-size: 10px; font-weight: 700; text-transform: uppercase; letter-spacing: 1px; color: var(--sub); border-bottom: 1px solid var(--border); }
    tbody td { padding: 11px 20px; font-size: 13px; border-bottom: 1px solid var(--border); color: var(--muted); vertical-align: middle; }
    tbody tr:last-child td { border-bottom: none; }
    .td-name { font-weight: 600; color: var(--text); }
    .pill { display: inline-block; font-size: 10px; font-weight: 700; padding: 3px 8px; border-radius: 4px; }
    .pill.linked    { background: var(--green-dim); color: #4ade80; }
    .pill.unlinked  { background: var(--red-dim);   color: #f87171; }

    /* ===== RESPONSIVE (iPhone / iPad) ===== */
    html { -webkit-text-size-adjust: 100%; }
    .topbar, .backdrop { display: none; }
    .section-body { overflow-x: auto; -webkit-overflow-scrolling: touch; }
    .td-name, .td-email { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 240px; }
    .cell-ellip { display: inline-block; vertical-align: top; min-width: 0; max-width: 240px; overflow: hidden; white-space: nowrap; text-overflow: ellipsis; }
    @supports (height: 100dvh) { body, .main { min-height: 100dvh; } .sidebar { height: 100dvh; } }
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
      .side-link { min-height: 44px; padding: 12px 14px; }
      .side-logout { padding: 12px; }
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
    <a href="payments.php" class="side-link">💳 Payments</a>

    <div class="side-group-label">Access &amp; Hardware</div>
    <a href="admin_access_codes.php" class="side-link">🔑 Access Codes</a>
    <a href="admin_enroll_rfid.php" class="side-link active">🏷️ Enroll RFID</a>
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

<!-- PAGE HEAD -->
<div class="pagehead">
  <div class="pagehead-eyebrow">RFID Access Control</div>
  <div class="pagehead-title">Enroll RFID Card</div>
  <div class="pagehead-sub">Link a member's physical access card to their account.</div>
</div>

<div class="wrapper">
  <?php if ($message): ?>
    <div class="alert <?= $messageType === 'success' ? 'success' : 'error' ?>"><?= htmlspecialchars($message) ?></div>
  <?php endif; ?>

  <div class="section">
    <div class="section-head"><span class="section-title">Link a Card</span></div>
    <div class="section-body">
      <form method="POST">
        <label>Member</label>
        <select name="user_id" required>
          <option value="" disabled selected>Choose a member</option>
          <?php foreach ($members as $m): ?>
            <option value="<?= $m['id'] ?>"><?= htmlspecialchars($m['full_name']) ?> (<?= htmlspecialchars($m['email']) ?>)</option>
          <?php endforeach; $members->data_seek(0); ?>
        </select>

        <label>Scan Card Now</label>
        <input type="text" name="rfid_card_id" id="cardInput" autocomplete="off" autofocus placeholder="Waiting for scan...">
        <div class="hint">This field stays focused — just tap the card on the USB reader.</div>

        <button type="submit" class="btn-primary">Link Card</button>
      </form>
    </div>
  </div>

  <div class="section">
    <div class="section-head"><span class="section-title">Currently Enrolled</span></div>
    <div style="overflow-x:auto;-webkit-overflow-scrolling:touch;">
    <table>
      <thead><tr><th>Name</th><th>Email</th><th>Card Status</th></tr></thead>
      <tbody>
        <?php while ($m = $members->fetch_assoc()): ?>
          <tr>
            <td class="td-name"><span class="cell-ellip"><?= htmlspecialchars($m['full_name']) ?></span></td>
            <td><span class="cell-ellip"><?= htmlspecialchars($m['email']) ?></span></td>
            <td>
              <?php if ($m['rfid_card_id']): ?>
                <span class="pill linked"><?= htmlspecialchars($m['rfid_card_id']) ?></span>
              <?php else: ?>
                <span class="pill unlinked">Not linked</span>
              <?php endif; ?>
            </td>
          </tr>
        <?php endwhile; ?>
      </tbody>
    </table>
    </div>
  </div>
</div>

<script>
  document.getElementById('cardInput').focus();
  document.addEventListener('click', function (e) {
    if (e.target.tagName !== 'SELECT' && e.target.tagName !== 'BUTTON') {
      document.getElementById('cardInput').focus();
    }
  });
</script>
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