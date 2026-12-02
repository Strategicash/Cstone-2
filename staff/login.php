<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/rbac.php';

staff_ensure_schema($conn);

if (isset($_SESSION['user_id']) && in_array($_SESSION['role'] ?? '', ['admin', 'staff'], true)) {
    header('Location: admin.php');
    exit;
}

$error = '';

$throttle_available = false;
$table_check = $conn->query("SHOW TABLES LIKE 'login_attempts'");
if ($table_check) {
    $throttle_available = $table_check->num_rows > 0;
    $table_check->close();
}

if (empty($_SESSION['staff_csrf'])) {
    $_SESSION['staff_csrf'] = bin2hex(random_bytes(32));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token    = (string)($_POST['csrf'] ?? '');
    $email    = trim($_POST['email'] ?? '');
    $password = trim($_POST['password'] ?? '');

    if (!hash_equals($_SESSION['staff_csrf'], $token)) {
        $error = 'Invalid credentials';
    } else {
        $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
        $blocked = false;

        if ($throttle_available) {
            $stmt = $conn->prepare("SELECT COUNT(*) AS c FROM login_attempts WHERE ip = ? AND attempted_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)");
            $stmt->bind_param("s", $ip);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            $blocked = $row && (int)$row['c'] >= 5;
        }

        if ($blocked) {
            $error = 'Too many failed attempts. Please try again in 15 minutes.';
        } else {
            $stmt = $conn->prepare("SELECT id, full_name, password, role, tier FROM users WHERE email = ? LIMIT 1");
            $stmt->bind_param("s", $email);
            $stmt->execute();
            $user = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$user || !in_array($user['role'], ['admin', 'staff'], true) || !password_verify($password, $user['password'])) {
                $error = 'Invalid credentials';

                if ($throttle_available) {
                    $ins = $conn->prepare("INSERT INTO login_attempts (ip, attempted_at) VALUES (?, NOW())");
                    if ($ins) {
                        $ins->bind_param("s", $ip);
                        $ins->execute();
                        $ins->close();
                    }
                }
            } else {
                session_regenerate_id(true);
                $_SESSION['user_id']   = $user['id'];
                $_SESSION['full_name'] = $user['full_name'];
                $_SESSION['role']      = $user['role'];
                $_SESSION['tier']      = $user['tier'];

                header('Location: admin.php');
                exit;
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8"/>
  <meta name="viewport" content="width=device-width, initial-scale=1.0"/>
  <title>FitX Training Club — Admin Sign In</title>
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet"/>
  <style>
    *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
    :root {
      --bg: #0a0a0a; --surface: #111111; --card: #161616; --border: #222222;
      --text: #f0f0f0; --sub: #666666; --accent: #f59e0b;
      --accent-dim: rgba(59,130,246,0.12); --green: #22c55e;
      --font: 'Plus Jakarta Sans', sans-serif;
    }
    body { font-family: var(--font); background: var(--bg); color: var(--text); min-height: 100vh; }
    .page-bg {
      min-height: 100vh;
      background-image: url('../equipment.jpg.jpg');
      background-size: cover;
      background-position: center;
      background-attachment: fixed;
      position: relative;
      display: flex;
      flex-direction: column;
    }
    .page-bg::before {
      content: '';
      position: absolute;
      inset: 0;
      background: rgba(0,0,0,0.75);
      z-index: 0;
    }
    .page-bg > * { position: relative; z-index: 1; }

    nav {
      padding: 0 48px; height: 60px;
      display: flex; align-items: center; justify-content: space-between;
      border-bottom: 1px solid rgba(255,255,255,0.06);
    }
    .logo { font-size: 17px; font-weight: 700; color: var(--text); text-decoration: none; }
    .logo span { color: var(--accent); }
    .nav-link { font-size: 13px; color: rgba(255,255,255,0.5); text-decoration: none; }

    .form-wrap {
      flex: 1; display: flex;
      align-items: center; justify-content: center;
      padding: 40px 24px;
    }
    .auth-card {
      background: var(--card);
      border: 1px solid var(--border);
      border-radius: 12px;
      padding: 32px;
      width: 100%;
      max-width: 380px;
    }
    .auth-title { font-size: 20px; font-weight: 700; margin-bottom: 6px; }
    .auth-sub { font-size: 13px; color: var(--sub); margin-bottom: 24px; }

    .field { margin-bottom: 14px; }
    .field label { display: block; font-size: 10px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.5px; color: var(--sub); margin-bottom: 5px; }
    .field input {
      width: 100%; background: var(--surface);
      border: 1px solid var(--border); border-radius: 6px;
      padding: 10px 12px; font-family: var(--font);
      font-size: 13px; color: var(--text); outline: none;
      transition: border-color 0.15s;
    }
    .field input:focus { border-color: var(--accent); }

    .btn-submit {
      width: 100%; background: var(--accent); color: #fff;
      border: none; border-radius: 6px; padding: 11px;
      font-family: var(--font); font-size: 14px; font-weight: 700;
      cursor: pointer; transition: opacity 0.15s; margin-top: 4px;
    }
    .btn-submit:hover { opacity: 0.85; }

    .alert-err { background: rgba(239,68,68,0.08); border: 1px solid rgba(239,68,68,0.2); color: #ef4444; font-size: 12px; padding: 9px 12px; border-radius: 6px; margin-bottom: 16px; }

    .auth-note { text-align: center; font-size: 12px; color: var(--sub); margin-top: 16px; }

    @media (max-width: 480px) { nav { padding: 0 20px; } }
  </style>
</head>
<body>
<div class="page-bg">

  <nav>
    <a href="../index.php" class="logo">FitX <span>Training Club</span></a>
    <a href="../index.php" class="nav-link">Back to site</a>
  </nav>

  <div class="form-wrap">
    <div class="auth-card">
      <div class="auth-title">Admin sign in</div>
      <div class="auth-sub">Staff access to the FitX admin panel</div>

      <?php if ($error): ?>
        <div class="alert-err"><?= htmlspecialchars($error) ?></div>
      <?php endif; ?>

      <form action="login.php" method="POST">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['staff_csrf']) ?>"/>
        <div class="field">
          <label>Email Address</label>
          <input type="email" name="email" placeholder="you@email.com" required autofocus/>
        </div>
        <div class="field">
          <label>Password</label>
          <input type="password" name="password" placeholder="••••••••" required/>
        </div>
        <button type="submit" class="btn-submit">Sign In</button>
      </form>

      <div class="auth-note">Authorized staff only.</div>
    </div>
  </div>

</div>
</body>
</html>
