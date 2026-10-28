<?php
require_once 'config.php';

if (isset($_SESSION['user_id'])) {
    if ($_SESSION['role'] === 'admin')     { header('Location: staff/admin.php');      exit; }
    elseif ($_SESSION['role'] === 'coach') { header('Location: coach_dashboard.php'); exit; }
    else                                   { header('Location: dashboard.php');        exit; }
}

$error      = $_GET['error'] ?? '';
$registered = isset($_GET['registered']);
$old_name   = trim($_GET['full_name'] ?? '');
$old_email  = trim($_GET['email'] ?? '');
$old_level  = trim($_GET['fitness_level'] ?? '');
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8"/>
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover"/>
  <meta name="theme-color" content="#0a0a0a"/>
  <meta name="apple-mobile-web-app-capable" content="yes"/>
  <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent"/>
  <meta name="apple-mobile-web-app-title" content="FitX"/>
  <link rel="manifest" href="manifest.json"/>
  <link rel="apple-touch-icon" href="icons/icon-180.png"/>
  <title>FitX Training Club — Register</title>
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet"/>
  <style>
    *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
    :root {
      --bg: #0a0a0a; --surface: #111111; --card: #161616; --border: #222222;
      --text: #f0f0f0; --sub: #666; --accent: #f59e0b;
      --accent-dim: rgba(245,158,11,0.1); --green: #22c55e;
      --green-dim: rgba(34,197,94,0.1); --blue: #3b82f6;
      --blue-dim: rgba(59,130,246,0.1); --red: #ef4444;
      --font: 'Plus Jakarta Sans', sans-serif;
    }
    body { font-family: var(--font); background: var(--bg); color: var(--text); min-height: 100vh; }
    .page-bg { min-height: 100vh; background-image: url('back.jpg'); background-size: cover; background-position: center; background-attachment: fixed; position: relative; display: flex; flex-direction: column; }
    .page-bg::before { content: ''; position: absolute; inset: 0; background: rgba(0,0,0,0.78); z-index: 0; }
    .page-bg > * { position: relative; z-index: 1; }
    nav { padding: 0 48px; height: 60px; display: flex; align-items: center; justify-content: space-between; border-bottom: 1px solid rgba(255,255,255,0.06); }
    .logo { font-size: 17px; font-weight: 700; color: var(--text); text-decoration: none; }
    .logo span { color: var(--accent); }
    .form-wrap { flex: 1; display: flex; align-items: flex-start; justify-content: center; padding: 36px 24px; gap: 24px; flex-wrap: wrap; }

    /* AUTH CARD */
    .auth-card { background: var(--card); border: 1px solid var(--border); border-radius: 12px; padding: 30px; width: 100%; max-width: 420px; flex-shrink: 0; }
    .auth-title { font-size: 20px; font-weight: 700; margin-bottom: 5px; }
    .auth-sub { font-size: 13px; color: var(--sub); margin-bottom: 22px; }
    .alert-err { background: rgba(239,68,68,0.08); border: 1px solid rgba(239,68,68,0.2); color: #ef4444; font-size: 12px; padding: 9px 12px; border-radius: 6px; margin-bottom: 14px; }

    /* FIELDS */
    .field { margin-bottom: 12px; }
    .field label { display: block; font-size: 10px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.5px; color: var(--sub); margin-bottom: 5px; }
    .field input, .field select { width: 100%; background: var(--surface); border: 1px solid var(--border); border-radius: 6px; padding: 10px 12px; font-family: var(--font); font-size: 13px; color: var(--text); outline: none; transition: border-color 0.15s; }
    .field input:focus, .field select:focus { border-color: var(--accent); }
    .field select option { background: var(--surface); }

    /* SUBMIT */
    .btn-submit { width: 100%; background: var(--accent); color: #fff; border: none; border-radius: 6px; padding: 11px; font-family: var(--font); font-size: 14px; font-weight: 700; cursor: pointer; transition: all 0.15s; margin-top: 6px; }
    .btn-submit:hover { opacity: 0.85; }
    .btn-submit:disabled { opacity: 0.4; cursor: not-allowed; }
    a.btn-submit { display: block; text-align: center; text-decoration: none; }
    .auth-switch { text-align: center; font-size: 12px; color: var(--sub); margin-top: 14px; }
    .auth-switch a { color: var(--accent); text-decoration: none; font-weight: 600; }

    @media (max-width: 820px) { .form-wrap { flex-direction: column; align-items: center; } }
    @media (max-width: 480px) { nav { padding: 0 20px; } }
  </style>
  <link rel="stylesheet" href="member-mobile.css"/>
</head>
<body>
<div class="page-bg">
  <nav>
    <a href="index.php" class="logo">FitX <span>Training Club</span></a>
  </nav>

  <div class="form-wrap">

    <?php if ($registered): ?>
    <!-- REGISTRATION SUCCESS -->
    <div class="auth-card">
      <div class="auth-title">Account created</div>
      <div class="auth-sub">Your account has been created. You can now sign in.</div>
      <a href="login_page.php" class="btn-submit">Sign in</a>
      <div class="auth-switch">Need another account? <a href="register_page.php">Register</a></div>
    </div>

    <?php else: ?>
    <!-- REGISTRATION FORM -->
    <div class="auth-card">
      <div class="auth-title">Create your account</div>
      <div class="auth-sub">Join FitX Training Club today</div>

      <?php if ($error): ?>
        <div class="alert-err"><?= htmlspecialchars($error) ?></div>
      <?php endif; ?>

      <form action="register.php" method="POST" id="reg-form">
        <div class="field"><label>Full Name</label><input type="text" name="full_name" placeholder="Juan dela Cruz" value="<?= htmlspecialchars($old_name) ?>" required/></div>
        <div class="field"><label>Email Address</label><input type="email" name="email" placeholder="you@email.com" value="<?= htmlspecialchars($old_email) ?>" required/></div>
        <div class="field"><label>Access Code</label><input type="text" name="access_code" placeholder="Enter your gym access code" autocomplete="off" spellcheck="false" required/></div>
        <div class="field">
          <label>Fitness Level</label>
          <select name="fitness_level" required>
            <option value="" disabled <?= $old_level === '' ? 'selected' : '' ?>>Select level</option>
            <option value="beginner"     <?= $old_level === 'beginner'     ? 'selected' : '' ?>>Beginner</option>
            <option value="intermediate" <?= $old_level === 'intermediate' ? 'selected' : '' ?>>Intermediate</option>
            <option value="advanced"     <?= $old_level === 'advanced'     ? 'selected' : '' ?>>Advanced</option>
          </select>
        </div>
        <div class="field"><label>Password</label><input type="password" name="password" placeholder="Create a password (min. 8 characters)" required/></div>
        <div class="field"><label>Confirm Password</label><input type="password" name="confirm_password" placeholder="Repeat password" required/></div>

        <button type="submit" class="btn-submit">Create Account</button>
      </form>

      <div class="auth-switch">Already have an account? <a href="login_page.php">Sign in</a></div>
    </div>
    <?php endif; ?>

  </div>
</div>
</body>
</html>
