<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../membership_helpers.php';
require_once __DIR__ . '/guard.php';

$is_admin = staff_is_admin();
$staff_settings_allowed = staff_can_access('settings');
$can_payments = staff_can_access('payments');
$can_members  = staff_can_access('members');
$can_checkins = staff_can_access('checkins');
$can_reports  = staff_can_access('reports');

$admin_name = $_SESSION['full_name'];
$admin_id   = $_SESSION['user_id'];
$success=''; $error='';

if (empty($_SESSION['settings_csrf'])) {
    $_SESSION['settings_csrf'] = bin2hex(random_bytes(32));
}
$settings_csrf = $_SESSION['settings_csrf'];

staff_ensure_schema($conn);
ensure_membership_schema($conn);

if ($_SERVER['REQUEST_METHOD']==='POST'&&isset($_POST['update_profile'])) {
    $submitted_token = (string)($_POST['csrf_token'] ?? '');
    if (!hash_equals($settings_csrf, $submitted_token)) {
        $error = 'Invalid security token. Please reload the page and try again.';
    } else {
        $nn=trim($_POST['full_name']??''); $ne=trim($_POST['email']??'');
        if (empty($nn)||empty($ne)) { $error='Name and email cannot be empty.'; }
        elseif (!filter_var($ne,FILTER_VALIDATE_EMAIL)) { $error='Invalid email address.'; }
        else {
            $chk=$conn->prepare("SELECT id FROM users WHERE email=? AND id!=?"); $chk->bind_param("si",$ne,$admin_id); $chk->execute(); $chk->bind_result($_dummy_id); $emailExists=$chk->fetch(); $chk->close();
            if ($emailExists) { $error='That email is already used by another account.'; }
            else { $s=$conn->prepare("UPDATE users SET full_name=?,email=? WHERE id=?"); $s->bind_param("ssi",$nn,$ne,$admin_id); $s->execute(); $s->close(); $_SESSION['full_name']=$nn; $admin_name=$nn; $success='Profile updated successfully!'; }
        }
    }
}
if ($_SERVER['REQUEST_METHOD']==='POST'&&isset($_POST['change_password'])) {
    $submitted_token = (string)($_POST['csrf_token'] ?? '');
    if (!hash_equals($settings_csrf, $submitted_token)) {
        $error = 'Invalid security token. Please reload the page and try again.';
    } else {
        $cur=trim($_POST['current_password']??''); $np=trim($_POST['new_password']??''); $conf=trim($_POST['confirm_password']??'');
        $r=$conn->prepare("SELECT password FROM users WHERE id=?"); $r->bind_param("i",$admin_id); $r->execute(); $r->bind_result($_db_pw); $row=$r->fetch() ? ['password'=>$_db_pw] : null; $r->close();
        if (!$row || !password_verify($cur,$row['password'])) { $error='Current password is incorrect.'; }
        elseif ($np!==$conf) { $error='New passwords do not match.'; }
        elseif (strlen($np)<6) { $error='New password must be at least 6 characters.'; }
        else { $h=password_hash($np,PASSWORD_BCRYPT); $s=$conn->prepare("UPDATE users SET password=? WHERE id=?"); $s->bind_param("si",$h,$admin_id); $s->execute(); $s->close(); $success='Password changed successfully!'; }
    }
}

$conn->query("CREATE TABLE IF NOT EXISTS gym_settings (id INT AUTO_INCREMENT PRIMARY KEY, skey VARCHAR(100) NOT NULL UNIQUE, sval TEXT DEFAULT NULL, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP)");

if ($_SERVER['REQUEST_METHOD']==='POST'&&isset($_POST['update_gym'])) {
    $submitted_token = (string)($_POST['csrf_token'] ?? '');
    if (!hash_equals($settings_csrf, $submitted_token)) {
        $error = 'Invalid security token. Please reload the page and try again.';
    } elseif (!$staff_settings_allowed) {
        $error = 'Access restricted. Only administrators can change gym settings.';
    } else {
        $can_edit_sensitive = $is_admin;

        if (!isset($_POST['monthly_price']) && isset($_POST['premium_price'])) {
            $_POST['monthly_price'] = $_POST['premium_price'];
        }

        $priceKeys = membership_price_setting_keys();
        $planLabels = membership_plan_labels();
        $existingPrices = membership_current_prices($conn);
        $planPrices = [];
        if ($can_edit_sensitive) {
            foreach ($priceKeys as $days => $key) {
                if (!array_key_exists($key, $_POST)) {
                    $planPrices[$days] = number_format((float)($existingPrices[$days] ?? 0), 2, '.', '');
                    continue;
                }
                $raw = trim((string)($_POST[$key] ?? ''));
                if ($raw === '' || !is_numeric($raw) || (float)$raw < 0) {
                    $error = ($planLabels[$days] ?? ($days . '-day')) . ' price must be a valid non-negative number.';
                    break;
                }
                $planPrices[$days] = number_format((float)$raw, 2, '.', '');
            }
        }

        if (!$error) {
            $fields=['gym_name'=>trim($_POST['gym_name']??''),'gym_email'=>trim($_POST['gym_email']??''),'gym_phone'=>trim($_POST['gym_phone']??''),'gym_address'=>trim($_POST['gym_address']??'')];
            if ($can_edit_sensitive) {
                $fields += ['gcash_number'=>trim($_POST['gcash_number']??''),'gcash_name'=>trim($_POST['gcash_name']??''),'bank_name'=>trim($_POST['bank_name']??''),'bank_account'=>trim($_POST['bank_account']??''),'bank_account_name'=>trim($_POST['bank_account_name']??'')];
                foreach ($planPrices as $days => $price) {
                    $fields[$priceKeys[$days]] = $price;
                }
                $fields['premium_price'] = $planPrices[30] ?? '0.00';
            }

            $conn->begin_transaction();
            $saveOk = true;

            foreach ($fields as $k => $v) {
                if (!membership_set_setting($conn, $k, $v)) {
                    $saveOk = false;
                    break;
                }
            }

            if ($saveOk && $can_edit_sensitive) {
                $saveOk = membership_apply_plan_prices($conn, $planPrices);
            }
            if ($saveOk && $can_edit_sensitive) {
                $saveOk = membership_sync_price_settings($conn, $planPrices);
            }

            if ($saveOk && $can_edit_sensitive) {
                $storedPrices = membership_current_prices($conn);
                foreach ($planPrices as $days => $price) {
                    if (abs((float)($storedPrices[$days] ?? 0) - (float)$price) > 0.0001) {
                        $saveOk = false;
                        break;
                    }
                }
            }

            if ($saveOk) {
                $savedSettings = [];
                $savedResult = $conn->query("SELECT skey, sval FROM gym_settings");
                if ($savedResult) {
                    while ($savedRow = $savedResult->fetch_assoc()) {
                        $savedSettings[$savedRow['skey']] = (string)$savedRow['sval'];
                    }
                    $savedResult->close();
                } else {
                    $saveOk = false;
                }
                foreach ($fields as $k => $v) {
                    if (($savedSettings[$k] ?? null) !== (string)$v) {
                        $saveOk = false;
                        break;
                    }
                }
            }

            if ($saveOk) {
                $conn->commit();
                $success = $can_edit_sensitive
                    ? 'Gym settings and membership prices saved successfully!'
                    : 'Gym information saved successfully.';
            } else {
                $conn->rollback();
                $error='Could not save gym settings. No changes were applied.';
            }
        }
    }
}

$siteDraft = null;
if ($_SERVER['REQUEST_METHOD']==='POST'&&isset($_POST['update_site'])) {
    $submitted_token = (string)($_POST['csrf_token'] ?? '');
    if (!hash_equals($settings_csrf, $submitted_token)) {
        $error = 'Invalid security token. Please reload the page and try again.';
    } elseif (!$staff_settings_allowed) {
        $error = 'Access restricted. Only administrators can change website settings.';
    }
    $siteDraft = [
        'about_text' => trim((string)($_POST['about_text'] ?? '')),
        'hours_weekday' => trim((string)($_POST['hours_weekday'] ?? '')),
        'hours_saturday' => trim((string)($_POST['hours_saturday'] ?? '')),
        'hours_sunday' => trim((string)($_POST['hours_sunday'] ?? '')),
        'facebook_url' => trim((string)($_POST['facebook_url'] ?? '')),
        'instagram_url' => trim((string)($_POST['instagram_url'] ?? '')),
    ];

    if (!$error) {
        $strlen = function (string $value): int {
            return function_exists('mb_strlen') ? mb_strlen($value) : strlen($value);
        };

        if ($strlen($siteDraft['about_text']) > 600) {
            $error = 'About text must be 600 characters or fewer.';
        } elseif ($strlen($siteDraft['hours_weekday']) > 40) {
            $error = 'Weekday hours must be 40 characters or fewer.';
        } elseif ($strlen($siteDraft['hours_saturday']) > 40) {
            $error = 'Saturday hours must be 40 characters or fewer.';
        } elseif ($strlen($siteDraft['hours_sunday']) > 40) {
            $error = 'Sunday hours must be 40 characters or fewer.';
        } else {
            foreach (['facebook_url' => 'Facebook', 'instagram_url' => 'Instagram'] as $urlKey => $urlLabel) {
                $urlValue = $siteDraft[$urlKey];
                if ($strlen($urlValue) > 200) {
                    $error = $urlLabel . ' URL must be 200 characters or fewer.';
                    break;
                }
                if ($urlValue !== '') {
                    $scheme = strtolower((string)parse_url($urlValue, PHP_URL_SCHEME));
                    if (!filter_var($urlValue, FILTER_VALIDATE_URL) || $scheme !== 'https') {
                        $error = $urlLabel . ' URL must be a valid https:// link.';
                        break;
                    }
                }
            }
        }
    }

    if (!$error) {
        $saveOk = true;
        foreach ($siteDraft as $key => $value) {
            if (!membership_set_setting($conn, $key, $value)) {
                $saveOk = false;
                break;
            }
        }
        if ($saveOk) {
            $success = 'Website settings saved successfully!';
        } else {
            $error = 'Could not save website settings. Please try again.';
        }
    }
}

if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['update_staff_permissions'])) {
    if (!$is_admin) {
        http_response_code(403);
        exit('Access restricted.');
    }
    if (!hash_equals($settings_csrf, (string)($_POST['csrf_token'] ?? ''))) {
        $error = 'Invalid security token. Please reload the page and try again.';
    } else {
        $saveOk = true;
        $submitted = isset($_POST['permissions']) && is_array($_POST['permissions']) ? $_POST['permissions'] : [];
        foreach (staff_permission_defaults() as $key => $default) {
            $value = (isset($submitted[$key]) && (string)$submitted[$key] === '1') ? '1' : '0';
            if (!membership_set_setting($conn, $key, $value)) {
                $saveOk = false;
                break;
            }
        }
        if ($saveOk) {
            $success = 'Staff permissions updated successfully!';
        } else {
            $error = 'Could not save staff permissions. Please try again.';
        }
    }
}

if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['update_staff_account'])) {
    if (!$is_admin) {
        http_response_code(403);
        exit('Access restricted.');
    }
    if (!hash_equals($settings_csrf, (string)($_POST['csrf_token'] ?? ''))) {
        $error = 'Invalid security token. Please reload the page and try again.';
    } else {
        $staffName = trim((string)($_POST['staff_name'] ?? ''));
        $staffEmail = trim((string)($_POST['staff_email'] ?? ''));
        $staffPassword = trim((string)($_POST['staff_password'] ?? ''));

        if ($staffName === '' || $staffEmail === '' || $staffPassword === '') {
            $error = 'Name, email, and password are required.';
        } elseif (!filter_var($staffEmail, FILTER_VALIDATE_EMAIL)) {
            $error = 'Invalid email address.';
        } elseif (strlen($staffPassword) < 6) {
            $error = 'Staff password must be at least 6 characters.';
        } else {
            $check = $conn->prepare("SELECT id FROM users WHERE email = ? LIMIT 1");
            $check->bind_param("s", $staffEmail);
            $check->execute();
            $check->bind_result($_existing_user_id);
            $emailExists = $check->fetch();
            $check->close();

            if ($emailExists) {
                $error = 'That email is already used by another account.';
            } else {
                $hash = password_hash($staffPassword, PASSWORD_BCRYPT);
                $stmt = $conn->prepare("INSERT INTO users (full_name, email, password, role, tier) VALUES (?, ?, ?, 'staff', 'basic')");
                $stmt->bind_param("sss", $staffName, $staffEmail, $hash);
                if ($stmt->execute()) {
                    $success = 'Staff account created successfully!';
                } else {
                    $error = 'Could not create the staff account.';
                }
                $stmt->close();
            }
        }
    }
}

if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['delete_staff_account'])) {
    if (!$is_admin) {
        http_response_code(403);
        exit('Access restricted.');
    }
    if (!hash_equals($settings_csrf, (string)($_POST['csrf_token'] ?? ''))) {
        $error = 'Invalid security token. Please reload the page and try again.';
    } else {
        $staffId = (int)($_POST['staff_id'] ?? 0);
        $stmt = $conn->prepare("DELETE FROM users WHERE id = ? AND role = 'staff'");
        $stmt->bind_param("i", $staffId);
        $stmt->execute();
        if ($stmt->affected_rows > 0) {
            $success = 'Staff account removed.';
        } else {
            $error = 'That staff account could not be found.';
        }
        $stmt->close();
    }
}

$r=$conn->query("SELECT skey,sval FROM gym_settings"); $gs=[]; if($r){ while($row=$r->fetch_assoc()){ $gs[$row['skey']]=$row['sval']; } $r->close(); }

$staffPerms = [];
foreach (staff_permission_defaults() as $permKey => $permDefault) {
    $staffPerms[$permKey] = membership_get_setting($conn, $permKey, $permDefault) === '1';
}

$staffAccounts = [];
if ($is_admin) {
    $r = $conn->query("SELECT id, full_name, email, created_at FROM users WHERE role = 'staff' ORDER BY full_name ASC");
    if ($r) {
        $staffAccounts = $r->fetch_all(MYSQLI_ASSOC);
        $r->close();
    }
}

$gs+=['gym_name'=>'FitX Training Club Gym','gym_email'=>'','gym_phone'=>'','gym_address'=>'','gcash_number'=>'0917 123 4567','gcash_name'=>'FitX Training Club Gym','bank_name'=>'BDO','bank_account'=>'1234 5678 9012','bank_account_name'=>'FitX Training Club Gym','about_text'=>'','hours_weekday'=>'','hours_saturday'=>'','hours_sunday'=>'','facebook_url'=>'','instagram_url'=>''];

if ($siteDraft !== null) {
    $gs = array_merge($gs, $siteDraft);
}

$currentPlanPrices = membership_current_prices($conn);
foreach (membership_price_setting_keys() as $days => $key) {
    $gs[$key] = array_key_exists($days, $currentPlanPrices)
        ? number_format((float) $currentPlanPrices[$days], 2, '.', '')
        : '';
}
$gs['premium_price'] = $gs['monthly_price'] ?? '';

$r=$conn->prepare("SELECT full_name,email FROM users WHERE id=?"); $r->bind_param("i",$admin_id); $r->execute(); $r->bind_result($_ap_full_name,$_ap_email); $ap=$r->fetch() ? ['full_name'=>$_ap_full_name,'email'=>$_ap_email] : null; $r->close();
$r=$conn->query("SELECT COUNT(*) c FROM payments WHERE status='pending'"); $pending_payments=(int)$r->fetch_assoc()['c']; $r->close();
?>
<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
  <meta charset="UTF-8"/>
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover"/>
  <meta name="theme-color" content="#F8F9FA"/>
  <meta name="apple-mobile-web-app-capable" content="yes"/>
  <meta name="apple-mobile-web-app-status-bar-style" content="default"/>
  <title>FitX Admin — Settings</title>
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
      --red: #F23F43;
      --red-soft: rgba(242, 63, 67, 0.14);
      --shadow-sm: 0 1px 2px rgba(0, 0, 0, 0.18);
      --shadow-md: 0 12px 32px rgba(0, 0, 0, 0.28);
      color-scheme: dark;
    }

    html { -webkit-text-size-adjust: 100%; }
    body { font-family: var(--font); background: var(--bg); color: var(--text); min-height: 100vh; -webkit-font-smoothing: antialiased; transition: background-color 0.2s ease, color 0.2s ease; }
    @supports (min-height: 100dvh) { body { min-height: 100dvh; } }

    /* ===== SIDEBAR ===== */
    .sidebar { position: fixed; top: 0; left: 0; bottom: 0; width: var(--sidebar-w); background: var(--surface); border-right: 1px solid var(--border); z-index: 300; display: flex; flex-direction: column; transform: translateX(-100%); transition: transform 0.28s cubic-bezier(0.4, 0, 0.2, 1), background-color 0.2s ease; will-change: transform; }
    @media (min-width: 1025px) { body:not(.nav-collapsed) .sidebar { transform: translateX(0); box-shadow: var(--shadow-sm); } }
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

    /* ===== SHELL ===== */
    .main { margin-left: 0; min-height: 100vh; display: flex; flex-direction: column; transition: margin-left 0.28s cubic-bezier(0.4, 0, 0.2, 1); }
    @media (min-width: 1025px) { body:not(.nav-collapsed) .main { margin-left: var(--sidebar-w); } }
    @supports (min-height: 100dvh) { .main { min-height: 100dvh; } }

    /* ===== TOP BAR ===== */
    .topbar { position: sticky; top: 0; z-index: 150; display: flex; align-items: center; gap: 10px; height: calc(var(--top-h) + env(safe-area-inset-top)); padding: env(safe-area-inset-top) max(16px, env(safe-area-inset-right)) 0 max(16px, env(safe-area-inset-left)); background: var(--surface); border-bottom: 1px solid var(--border); flex-shrink: 0; }
    .nav-toggle { width: 36px; height: 36px; flex-shrink: 0; display: flex; align-items: center; justify-content: center; border-radius: 8px; border: 1px solid var(--border); background: var(--panel); color: var(--text); font-size: 18px; line-height: 1; cursor: pointer; transition: border-color 0.15s, color 0.15s, background 0.15s; -webkit-tap-highlight-color: transparent; }
    .nav-toggle:hover { border-color: var(--accent-border); color: var(--accent); background: var(--accent-soft); }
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
    .page-header-inner { max-width: 1180px; margin: 0 auto; padding: 17px 24px; display: flex; align-items: center; justify-content: space-between; gap: 16px; }
    .page-header-copy { min-width: 0; }
    .banner-eyebrow { display: inline-flex; align-items: center; gap: 6px; font-size: 9.5px; font-weight: 700; letter-spacing: 1.6px; text-transform: uppercase; color: var(--accent); margin-bottom: 3px; }
    .banner-eyebrow::before { content: ""; width: 12px; height: 2px; border-radius: 2px; background: var(--accent); }
    .banner-title { font-size: 23px; font-weight: 800; letter-spacing: -0.5px; line-height: 1.15; color: var(--text); }
    .banner-sub { font-size: 12px; color: var(--sub); margin-top: 3px; }
    .banner-sub strong { color: var(--muted); font-weight: 600; }
    .banner-right { flex-shrink: 0; }
    .header-chip { display: flex; align-items: center; gap: 10px; padding: 8px 13px; background: var(--accent-soft); border: 1px solid var(--accent-border); border-radius: 9px; text-decoration: none; transition: border-color 0.15s, box-shadow 0.15s; }
    .header-chip:hover { border-color: var(--accent); box-shadow: 0 4px 12px rgba(255, 87, 34, 0.18); }
    .header-chip-ico { width: 30px; height: 30px; border-radius: 8px; background: var(--card); display: flex; align-items: center; justify-content: center; font-size: 14px; flex-shrink: 0; }
    .header-chip-copy { display: flex; flex-direction: column; min-width: 0; }
    .header-chip-val { font-size: 18px; font-weight: 800; letter-spacing: -0.3px; line-height: 1.05; color: var(--accent); }
    .header-chip-lbl { font-size: 9px; font-weight: 600; letter-spacing: 0.06em; text-transform: uppercase; color: var(--sub); margin-top: 2px; }

    /* ===== CONTENT ===== */
    .wrapper { width: 100%; max-width: 1180px; margin: 0 auto; padding: 18px 24px 30px; flex: 1; }
    .alert-green { background: var(--green-soft); border: 1px solid var(--green); color: var(--green); font-size: 12px; padding: 9px 13px; border-radius: 8px; margin-bottom: 14px; font-weight: 600; }
    .alert-red { background: var(--red-soft); border: 1px solid var(--red); color: var(--red); font-size: 12px; padding: 9px 13px; border-radius: 8px; margin-bottom: 14px; font-weight: 600; }

    /* ===== TABS ===== */
    .settings-tabs { background: var(--card); border: 1px solid var(--border); border-radius: 10px; box-shadow: var(--shadow-sm); margin-bottom: 12px; overflow: hidden; }
    .tabs { display: flex; align-items: center; gap: 6px; flex-wrap: nowrap; overflow-x: auto; padding: 9px 12px; scrollbar-width: none; -webkit-overflow-scrolling: touch; }
    .tabs::-webkit-scrollbar { display: none; }
    .tab { flex: 0 0 auto; display: inline-flex; align-items: center; gap: 7px; min-height: 34px; padding: 7px 13px; border-radius: 7px; border: 1px solid var(--border); background: var(--card); color: var(--muted); font-family: var(--font); font-size: 11.5px; font-weight: 600; cursor: pointer; white-space: nowrap; transition: background 0.15s, border-color 0.15s, color 0.15s, box-shadow 0.15s; }
    .tab:hover { color: var(--text); border-color: var(--border2); background: var(--panel); }
    .tab.active { background: var(--accent); border-color: var(--accent); color: #fff; font-weight: 700; box-shadow: 0 4px 12px rgba(255, 87, 34, 0.18); }
    .tab-ico { font-size: 13px; line-height: 1; }
    .settings-tabs.tabs-ready ~ .tab-panels .tab-panel { display: none; }
    .settings-tabs.tabs-ready ~ .tab-panels .tab-panel.active { display: block; }

    /* ===== SETTINGS LAYOUT ===== */
    .settings-layout { display: grid; grid-template-columns: minmax(0, 1fr) minmax(280px, 336px); gap: 12px; align-items: start; }
    .settings-aside { display: flex; flex-direction: column; gap: 12px; min-width: 0; }
    @media (min-width: 1280px) { .settings-aside { position: sticky; top: calc(var(--top-h) + 14px); } }

    .section { background: var(--card); border: 1px solid var(--border); border-radius: 10px; overflow: hidden; min-width: 0; box-shadow: var(--shadow-sm); }
    .section-head { padding: 11px 16px; border-bottom: 1px solid var(--border); display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px; background: var(--panel); }
    .section-head-main { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; min-width: 0; }
    .section-title { display: inline-flex; align-items: center; gap: 7px; font-size: 12.5px; font-weight: 700; letter-spacing: 0.1px; }
    .section-title .s-ico { font-size: 12px; line-height: 1; color: var(--accent); }
    .section-sub { font-size: 10.5px; color: var(--sub); }
    .section-body { padding: 16px; min-width: 0; }

    .form-stack { display: flex; flex-direction: column; gap: 15px; }
    .form-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; }
    .form-grid.three { grid-template-columns: repeat(3, minmax(0, 1fr)); }
    .field { min-width: 0; }
    .field label { display: block; font-size: 9.5px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.07em; color: var(--sub); margin-bottom: 5px; }
    .field input, .field select, .field textarea { width: 100%; min-height: 38px; padding: 8px 11px; background: var(--card); border: 1px solid var(--border2); border-radius: 8px; color: var(--text); font-family: var(--font); font-size: 12.5px; outline: none; transition: border-color 0.15s, box-shadow 0.15s, background 0.2s; }
    .field textarea { min-height: 96px; resize: vertical; line-height: 1.5; }
    .field input::placeholder, .field textarea::placeholder { color: var(--sub); opacity: 0.8; }
    .field input:hover, .field select:hover, .field textarea:hover { border-color: var(--border2); }
    .field input:focus, .field select:focus, .field textarea:focus { border-color: var(--accent); box-shadow: 0 0 0 3px var(--accent-soft); }
    .field input[readonly] { background: var(--panel); color: var(--sub); cursor: not-allowed; }
    .field input[readonly]:focus { border-color: var(--border2); box-shadow: none; }
    .field-hint { font-size: 10px; color: var(--sub); margin-top: 5px; line-height: 1.5; }
    input[type="checkbox"] { accent-color: var(--accent); }

    .sec-label { display: flex; align-items: center; gap: 9px; font-size: 9.5px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.08em; color: var(--sub); }
    .sec-label::after { content: ""; flex: 1; height: 1px; background: var(--border); }

    .info-box { background: var(--panel); border: 1px solid var(--border); border-radius: 8px; padding: 11px 13px; font-size: 11.5px; color: var(--sub); line-height: 1.6; }

    .form-actions { display: flex; justify-content: flex-end; gap: 8px; margin-top: 16px; padding-top: 14px; border-top: 1px solid var(--border); }
    .btn-primary { display: inline-flex; align-items: center; justify-content: center; gap: 6px; min-height: 40px; padding: 9px 18px; background: var(--accent); border: 1px solid var(--accent); border-radius: 8px; color: #fff; font-family: var(--font); font-size: 12px; font-weight: 700; cursor: pointer; transition: background 0.15s, border-color 0.15s, box-shadow 0.15s; }
    .btn-primary:hover { background: var(--accent-hover); border-color: var(--accent-hover); box-shadow: 0 6px 16px rgba(255, 87, 34, 0.24); }
    .btn-primary:active { transform: translateY(1px); }
    .btn-primary:focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; }
    .btn-primary:disabled { opacity: 0.7; cursor: wait; box-shadow: none; }

    /* ===== SWITCH ===== */
    .switch { position: relative; display: inline-flex; align-items: center; gap: 8px; cursor: pointer; user-select: none; -webkit-tap-highlight-color: transparent; }
    .switch input { position: absolute; width: 1px; height: 1px; opacity: 0; margin: 0; }
    .switch-track { position: relative; width: 34px; height: 18px; border-radius: 999px; background: var(--border2); transition: background 0.2s; flex-shrink: 0; }
    .switch-knob { position: absolute; top: 2px; left: 2px; width: 14px; height: 14px; border-radius: 50%; background: #fff; box-shadow: 0 1px 3px rgba(0, 0, 0, 0.25); transition: transform 0.25s cubic-bezier(0.4, 0, 0.2, 1); }
    .switch input:checked + .switch-track { background: var(--accent); }
    .switch input:checked + .switch-track .switch-knob { transform: translateX(16px); }
    .switch input:focus-visible + .switch-track { outline: 2px solid var(--accent); outline-offset: 2px; }
    .switch-label { font-size: 11px; font-weight: 600; color: var(--sub); white-space: nowrap; }

    /* ===== STAFF PERMISSIONS ===== */
    .perm-list { display: flex; flex-direction: column; }
    .perm-item { display: flex; align-items: center; justify-content: space-between; gap: 18px; padding: 13px 0; border-bottom: 1px solid var(--border); }
    .perm-item:last-child { border-bottom: none; padding-bottom: 2px; }
    .perm-copy { min-width: 0; }
    .perm-name { font-size: 12.5px; font-weight: 700; color: var(--text); }
    .perm-desc { font-size: 10.5px; color: var(--sub); margin-top: 3px; line-height: 1.5; }
    .perm-accounts { margin-top: 12px; }
    .perm-remove { min-height: 32px; padding: 6px 12px; background: transparent; border: 1px solid var(--red); border-radius: 7px; color: var(--red); font-family: var(--font); font-size: 11px; font-weight: 700; cursor: pointer; transition: background 0.15s; }
    .perm-remove:hover { background: var(--red-soft); }

    /* ===== ASIDE WIDGETS ===== */
    .club-preview { display: flex; align-items: center; gap: 11px; padding-bottom: 13px; margin-bottom: 4px; border-bottom: 1px solid var(--border); }
    .club-logo { width: 42px; height: 42px; border-radius: 10px; background: var(--accent); color: #fff; display: flex; align-items: center; justify-content: center; font-size: 14px; font-weight: 800; letter-spacing: 0.2px; flex-shrink: 0; box-shadow: 0 6px 16px rgba(255, 87, 34, 0.24); }
    .club-copy { min-width: 0; }
    .club-name { font-size: 13px; font-weight: 800; line-height: 1.3; color: var(--text); overflow-wrap: anywhere; }
    .club-note { font-size: 10.5px; color: var(--sub); margin-top: 2px; }
    .kv { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 9px 0; border-bottom: 1px solid var(--border); font-size: 11.5px; }
    .kv:last-child { border-bottom: none; padding-bottom: 0; }
    .kv > span { color: var(--sub); flex-shrink: 0; }
    .kv strong, .kv a { color: var(--text); font-weight: 700; text-align: right; text-decoration: none; overflow-wrap: anywhere; }
    .kv a:hover { color: var(--accent); }
    .mini-note { font-size: 10.5px; color: var(--sub); line-height: 1.6; margin-top: 10px; }

    .account-card { display: flex; flex-direction: column; align-items: center; text-align: center; padding: 4px 0 14px; border-bottom: 1px solid var(--border); margin-bottom: 4px; }
    .account-avatar { width: 54px; height: 54px; border-radius: 50%; background: var(--accent); color: #fff; display: flex; align-items: center; justify-content: center; font-size: 20px; font-weight: 800; margin-bottom: 9px; box-shadow: 0 6px 16px rgba(255, 87, 34, 0.25); }
    .account-name { font-size: 14px; font-weight: 800; color: var(--text); overflow-wrap: anywhere; }
    .account-email { font-size: 11px; color: var(--sub); margin-top: 2px; overflow-wrap: anywhere; }
    .role-pill { display: inline-flex; margin-top: 8px; padding: 3px 9px; border-radius: 999px; background: var(--accent-soft); border: 1px solid var(--accent-border); color: var(--accent); font-size: 9.5px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em; }

    .tips { list-style: none; display: flex; flex-direction: column; gap: 9px; }
    .tips li { display: flex; gap: 8px; font-size: 11.5px; color: var(--muted); line-height: 1.5; }
    .tips li::before { content: "✓"; color: var(--green); font-weight: 800; flex-shrink: 0; }

    .quick-link { display: flex; align-items: center; gap: 9px; padding: 10px 0; border-bottom: 1px solid var(--border); color: var(--text); text-decoration: none; font-size: 12px; font-weight: 600; transition: color 0.15s; }
    .quick-link:last-of-type { border-bottom: none; padding-bottom: 2px; }
    .quick-link:hover { color: var(--accent); }
    .ql-ico { width: 26px; height: 26px; border-radius: 7px; background: var(--panel); border: 1px solid var(--border); display: flex; align-items: center; justify-content: center; font-size: 12px; flex-shrink: 0; }
    .ql-arrow { margin-left: auto; color: var(--sub); font-size: 14px; }
    .quick-link:hover .ql-arrow { color: var(--accent); }

    .nav-toggle:focus-visible, .theme-switch:focus-visible, .side-link:focus-visible, .side-logout:focus-visible, .tab:focus-visible, .header-chip:focus-visible, .kv a:focus-visible, .quick-link:focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; }

    /* ===== RESPONSIVE ===== */
    @media (max-width: 1279px) {
      .form-grid.three { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    }
    @media (max-width: 1024px) {
      .topbar { z-index: 210; }
      .sidebar { top: calc(var(--top-h) + env(safe-area-inset-top)); width: min(272px, 86vw); z-index: 200; padding-bottom: env(safe-area-inset-bottom); box-shadow: 16px 0 40px rgba(15, 23, 42, 0.18); }
      body.nav-open .sidebar { transform: translateX(0); }
      body.nav-open { overflow: hidden; }
      .backdrop { top: calc(var(--top-h) + env(safe-area-inset-top)); z-index: 190; }
      .backdrop.show { opacity: 1; pointer-events: auto; }
      .main { margin-left: 0 !important; }
      .wrapper { padding: 15px max(14px, env(safe-area-inset-right)) max(26px, env(safe-area-inset-bottom)) max(14px, env(safe-area-inset-left)); }
      .page-header-inner { padding: 15px max(16px, env(safe-area-inset-right)) 15px max(16px, env(safe-area-inset-left)); }
      .side-link { min-height: 42px; padding: 10px 11px; }
      .side-logout { padding: 10px; }
      .nav-toggle { width: 38px; height: 38px; }
    }
    @media (max-width: 900px) {
      .settings-layout { grid-template-columns: 1fr; }
      .settings-aside { position: static; }
    }
    @media (max-width: 768px) {
      .banner-title { font-size: 21px; }
      .page-header-inner { gap: 12px; }
    }
    @media (max-width: 700px) {
      .page-header-inner { flex-wrap: wrap; }
      .banner-right { width: 100%; }
      .header-chip { width: 100%; }
      .form-grid, .form-grid.three { grid-template-columns: 1fr; }
      .form-actions { justify-content: stretch; }
      .form-actions .btn-primary { width: 100%; }
      .settings-tabs { border-radius: 9px; }
    }
    @media (max-width: 600px) {
      .section-head { padding: 10px 13px; }
      .section-body { padding: 13px; }
      .tabs { padding: 8px 10px; }
      .tab { padding: 7px 11px; }
      .banner-sub { font-size: 11.5px; }
      .section-head-main { gap: 4px 9px; }
    }
    @media (max-width: 400px) {
      .topbar { padding-left: 12px; padding-right: 12px; gap: 8px; }
      .topbar-brand-text { font-size: 12.5px; }
      .theme-switch { padding: 0 6px; gap: 4px; }
      .theme-track { width: 30px; height: 16px; }
      .theme-knob { width: 12px; height: 12px; }
      html[data-theme="dark"] .theme-knob { transform: translateX(14px); }
      .section-body { padding: 12px; }
      .switch-label { font-size: 10.5px; }
    }
    @media (prefers-reduced-motion: reduce) {
      *, *::before, *::after { transition-duration: 0.01ms !important; animation-duration: 0.01ms !important; }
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

    <?php if ($can_checkins): ?>
    <div class="side-group-label">Access &amp; Hardware</div>
    <a href="admin_access_codes.php" class="side-link"><span class="side-ico" aria-hidden="true">🔑</span> Access Codes</a>
    <a href="admin_enroll_rfid.php" class="side-link"><span class="side-ico" aria-hidden="true">🏷️</span> Enroll RFID</a>
    <a href="admin_checkin.php" class="side-link"><span class="side-ico" aria-hidden="true">🚪</span> Check-In Kiosk</a>
    <?php endif; ?>

    <?php if ($can_reports || $staff_settings_allowed): ?>
    <div class="side-group-label">System</div>
    <?php if ($can_reports): ?>
    <a href="analytics.php" class="side-link"><span class="side-ico" aria-hidden="true">📊</span> Analytics</a>
    <?php endif; ?>
    <?php if ($staff_settings_allowed): ?>
    <a href="settings.php" class="side-link active" aria-current="page"><span class="side-ico" aria-hidden="true">⚙️</span> Settings</a>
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

<!-- PAGE HEADER -->
<div class="page-header">
  <div class="page-header-inner">
    <div class="page-header-copy">
      <div class="banner-eyebrow"><?= $is_admin ? 'Admin' : 'Staff' ?> — System</div>
      <h1 class="banner-title">Settings</h1>
      <div class="banner-sub">Manage the club profile, your account, and system preferences</div>
    </div>
    <?php if ($can_payments): ?>
    <div class="banner-right">
      <a class="header-chip" href="payments.php" title="Review pending payments">
        <span class="header-chip-ico" aria-hidden="true">⏳</span>
        <span class="header-chip-copy">
          <span class="header-chip-val"><?= $pending_payments ?></span>
          <span class="header-chip-lbl">Pending payments</span>
        </span>
      </a>
    </div>
    <?php endif; ?>
  </div>
</div>

<div class="wrapper">
  <?php if($success): ?><div class="alert-green">✓ <?= htmlspecialchars($success) ?></div><?php endif; ?>
  <?php if($error): ?><div class="alert-red">✗ <?= htmlspecialchars($error) ?></div><?php endif; ?>

  <?php $default_tab = $staff_settings_allowed ? 'general' : 'profile'; ?>
  <div class="settings-tabs" id="settingsTabs">
    <div class="tabs" role="tablist" aria-label="Settings sections">
      <?php if ($staff_settings_allowed): ?>
      <button type="button" class="tab<?= $default_tab === 'general' ? ' active' : '' ?>" id="tab-general" role="tab" aria-controls="panel-general" aria-selected="<?= $default_tab === 'general' ? 'true' : 'false' ?>"<?= $default_tab === 'general' ? '' : ' tabindex="-1"' ?> data-tab="general"><span class="tab-ico" aria-hidden="true">🏢</span> General</button>
      <button type="button" class="tab" id="tab-website" role="tab" aria-controls="panel-website" aria-selected="false" tabindex="-1" data-tab="website"><span class="tab-ico" aria-hidden="true">🌐</span> Website</button>
      <?php endif; ?>
      <button type="button" class="tab<?= $default_tab === 'profile' ? ' active' : '' ?>" id="tab-profile" role="tab" aria-controls="panel-profile" aria-selected="<?= $default_tab === 'profile' ? 'true' : 'false' ?>"<?= $default_tab === 'profile' ? '' : ' tabindex="-1"' ?> data-tab="profile"><span class="tab-ico" aria-hidden="true">👤</span> Profile</button>
      <button type="button" class="tab" id="tab-security" role="tab" aria-controls="panel-security" aria-selected="false" tabindex="-1" data-tab="security"><span class="tab-ico" aria-hidden="true">🔒</span> Security</button>
      <?php if ($is_admin): ?>
      <button type="button" class="tab" id="tab-system" role="tab" aria-controls="panel-system" aria-selected="false" tabindex="-1" data-tab="system"><span class="tab-ico" aria-hidden="true">🖥️</span> System</button>
      <button type="button" class="tab" id="tab-permissions" role="tab" aria-controls="panel-permissions" aria-selected="false" tabindex="-1" data-tab="permissions"><span class="tab-ico" aria-hidden="true">🛡️</span> Staff Permissions</button>
      <?php endif; ?>
    </div>
  </div>

  <div class="tab-panels">

    <?php if ($staff_settings_allowed): ?>
    <!-- GENERAL -->
    <section class="tab-panel<?= $default_tab === 'general' ? ' active' : '' ?>" id="panel-general" role="tabpanel" aria-labelledby="tab-general">
      <div class="settings-layout">
        <div class="section">
          <div class="section-head">
            <div class="section-head-main">
              <span class="section-title"><span class="s-ico" aria-hidden="true">🏢</span> Gym Information</span>
              <span class="section-sub">Displayed across the system</span>
            </div>
          </div>
          <div class="section-body">
            <form method="POST">
              <input type="hidden" name="update_gym" value="1"/>
              <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($settings_csrf); ?>"/>
              <div class="form-stack">
                <div class="sec-label">Basic Info</div>
                <div class="form-grid">
                  <div class="field">
                    <label for="gym_name">Gym Name</label>
                    <input type="text" id="gym_name" name="gym_name" value="<?= htmlspecialchars($gs['gym_name']) ?>" placeholder="FitX Training Club Gym"/>
                  </div>
                  <div class="field">
                    <label for="gym_email">Contact Email</label>
                    <input type="email" id="gym_email" name="gym_email" value="<?= htmlspecialchars($gs['gym_email']) ?>" placeholder="info@rediron.com"/>
                  </div>
                  <div class="field">
                    <label for="gym_phone">Phone Number</label>
                    <input type="text" id="gym_phone" name="gym_phone" value="<?= htmlspecialchars($gs['gym_phone']) ?>" placeholder="+63 912 345 6789"/>
                  </div>
                  <div class="field">
                    <label for="gym_address">Address</label>
                    <input type="text" id="gym_address" name="gym_address" value="<?= htmlspecialchars($gs['gym_address']) ?>" placeholder="123 Gym St, City"/>
                  </div>
                </div>

                <?php if ($is_admin): ?>
                <div class="sec-label">Pricing</div>
                <div class="info-box">These rates are served to the mobile app's Membership screen. The Monthly price is also used as the Premium price. Members can only read these prices — checkout always uses the server value.</div>
                <?php if (!$currentPlanPrices): ?>
                <div class="info-box">No membership prices are configured yet. Enter all five prices below and save to create the plans.</div>
                <?php endif; ?>
                <div class="form-grid three">
                  <div class="field">
                    <label for="daily_price">Daily Pass Price (₱)</label>
                    <input type="number" id="daily_price" name="daily_price" value="<?= htmlspecialchars($gs['daily_price']) ?>" min="0" step="0.01"/>
                    <div class="field-hint">1 day access</div>
                  </div>
                  <div class="field">
                    <label for="weekly_price">Weekly Price (₱)</label>
                    <input type="number" id="weekly_price" name="weekly_price" value="<?= htmlspecialchars($gs['weekly_price']) ?>" min="0" step="0.01"/>
                    <div class="field-hint">7 days access</div>
                  </div>
                  <div class="field">
                    <label for="monthly_price">Monthly Price (₱)</label>
                    <input type="number" id="monthly_price" name="monthly_price" value="<?= htmlspecialchars($gs['monthly_price']) ?>" min="0" step="0.01"/>
                    <div class="field-hint">30 days access + Premium tier rate</div>
                  </div>
                  <div class="field">
                    <label for="quarterly_price">3 Months Price (₱)</label>
                    <input type="number" id="quarterly_price" name="quarterly_price" value="<?= htmlspecialchars($gs['quarterly_price']) ?>" min="0" step="0.01"/>
                    <div class="field-hint">90 days access</div>
                  </div>
                  <div class="field">
                    <label for="annual_price">Annual Price (₱)</label>
                    <input type="number" id="annual_price" name="annual_price" value="<?= htmlspecialchars($gs['annual_price']) ?>" min="0" step="0.01"/>
                    <div class="field-hint">365 days access</div>
                  </div>
                </div>

                <div class="sec-label">Payment Details</div>
                <div class="info-box">These details are shown to members on the mobile payment screen.</div>
                <div class="form-grid three">
                  <div class="field">
                    <label for="gcash_number">GCash Number</label>
                    <input type="text" id="gcash_number" name="gcash_number" value="<?= htmlspecialchars($gs['gcash_number']) ?>" placeholder="0917 123 4567"/>
                  </div>
                  <div class="field">
                    <label for="gcash_name">GCash Account Name</label>
                    <input type="text" id="gcash_name" name="gcash_name" value="<?= htmlspecialchars($gs['gcash_name']) ?>" placeholder="FitX Training Club"/>
                  </div>
                  <div class="field">
                    <label for="gcash_platform">Platform</label>
                    <input type="text" id="gcash_platform" value="GCash" readonly/>
                  </div>
                  <div class="field">
                    <label for="bank_name">Bank Name</label>
                    <input type="text" id="bank_name" name="bank_name" value="<?= htmlspecialchars($gs['bank_name']) ?>" placeholder="BDO"/>
                  </div>
                  <div class="field">
                    <label for="bank_account">Bank Account Number</label>
                    <input type="text" id="bank_account" name="bank_account" value="<?= htmlspecialchars($gs['bank_account']) ?>" placeholder="1234 5678 9012"/>
                  </div>
                  <div class="field">
                    <label for="bank_account_name">Bank Account Name</label>
                    <input type="text" id="bank_account_name" name="bank_account_name" value="<?= htmlspecialchars($gs['bank_account_name']) ?>" placeholder="FitX Training Club"/>
                  </div>
                </div>
                <?php else: ?>
                <div class="info-box">Pricing, GCash, and bank details are restricted to administrators.</div>
                <?php endif; ?>
              </div>
              <div class="form-actions">
                <button type="submit" class="btn-primary">Save Changes</button>
              </div>
            </form>
          </div>
        </div>

        <aside class="settings-aside">
          <div class="section">
            <div class="section-head">
              <div class="section-head-main">
                <span class="section-title"><span class="s-ico" aria-hidden="true">✨</span> Club Profile</span>
              </div>
            </div>
            <div class="section-body">
              <div class="club-preview">
                <div class="club-logo">FX</div>
                <div class="club-copy">
                  <div class="club-name"><?= htmlspecialchars($gs['gym_name']) ?></div>
                  <div class="club-note">Premium membership</div>
                </div>
              </div>
              <?php if ($is_admin): ?>
              <div class="kv"><span>Monthly price</span><strong><?= $gs['monthly_price'] !== '' ? '₱' . htmlspecialchars($gs['monthly_price']) : '—' ?></strong></div>
              <div class="kv"><span>GCash</span><strong><?= htmlspecialchars($gs['gcash_number']) ?></strong></div>
              <div class="kv"><span>Bank</span><strong><?= htmlspecialchars($gs['bank_name']) ?></strong></div>
              <?php endif; ?>
              <div class="mini-note">Only the gym name, contact info, opening hours, about text, and prices appear on the public site. GCash and bank details are never shown on the public site.</div>
            </div>
          </div>
        </aside>
      </div>
    </section>

    <!-- WEBSITE -->
    <section class="tab-panel" id="panel-website" role="tabpanel" aria-labelledby="tab-website">
      <div class="settings-layout">
        <div class="section">
          <div class="section-head">
            <div class="section-head-main">
              <span class="section-title"><span class="s-ico" aria-hidden="true">🌐</span> Public Website</span>
              <span class="section-sub">Content shown on index.php</span>
            </div>
          </div>
          <div class="section-body">
            <form method="POST">
              <input type="hidden" name="update_site" value="1"/>
              <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($settings_csrf); ?>"/>
              <div class="form-stack">
                <div class="field">
                  <label for="about_text">About Text</label>
                  <textarea id="about_text" name="about_text" maxlength="600" placeholder="Tell visitors about the gym..."><?= htmlspecialchars($gs['about_text']) ?></textarea>
                  <div class="field-hint">Up to 600 characters. Shown in the About section of the public site.</div>
                </div>

                <div class="sec-label">Opening Hours</div>
                <div class="form-grid three">
                  <div class="field">
                    <label for="hours_weekday">Monday – Friday</label>
                    <input type="text" id="hours_weekday" name="hours_weekday" maxlength="40" value="<?= htmlspecialchars($gs['hours_weekday']) ?>" placeholder="6:00 AM – 9:00 PM"/>
                  </div>
                  <div class="field">
                    <label for="hours_saturday">Saturday</label>
                    <input type="text" id="hours_saturday" name="hours_saturday" maxlength="40" value="<?= htmlspecialchars($gs['hours_saturday']) ?>" placeholder="6:00 AM – 9:00 PM"/>
                  </div>
                  <div class="field">
                    <label for="hours_sunday">Sunday</label>
                    <input type="text" id="hours_sunday" name="hours_sunday" maxlength="40" value="<?= htmlspecialchars($gs['hours_sunday']) ?>" placeholder="Closed"/>
                  </div>
                </div>
                <div class="field-hint">Use "Closed" or a time range such as 6:00 AM – 9:00 PM.</div>

                <div class="sec-label">Social Links</div>
                <div class="form-grid">
                  <div class="field">
                    <label for="facebook_url">Facebook URL</label>
                    <input type="url" id="facebook_url" name="facebook_url" maxlength="200" value="<?= htmlspecialchars($gs['facebook_url']) ?>" placeholder="https://www.facebook.com/yourgym"/>
                  </div>
                  <div class="field">
                    <label for="instagram_url">Instagram URL</label>
                    <input type="url" id="instagram_url" name="instagram_url" maxlength="200" value="<?= htmlspecialchars($gs['instagram_url']) ?>" placeholder="https://www.instagram.com/yourgym"/>
                  </div>
                </div>
                <div class="field-hint">Optional. Only https:// links are accepted. Links appear in the public footer when set.</div>
              </div>
              <div class="form-actions">
                <button type="submit" class="btn-primary">Save Website</button>
              </div>
            </form>
          </div>
        </div>

        <aside class="settings-aside">
          <div class="section">
            <div class="section-head">
              <div class="section-head-main">
                <span class="section-title"><span class="s-ico" aria-hidden="true">👁️</span> What Is Public</span>
              </div>
            </div>
            <div class="section-body">
              <ul class="tips">
                <li>Gym name, contact info, opening hours, about text, and membership prices appear on the public site.</li>
                <li>GCash and bank details are never shown on the public site.</li>
                <li>Social links appear in the footer only when set.</li>
                <li>Photos stay as static files in the images folder.</li>
              </ul>
            </div>
          </div>
        </aside>
      </div>
    </section>
    <?php endif; ?>

    <!-- PROFILE -->
    <section class="tab-panel<?= $default_tab === 'profile' ? ' active' : '' ?>" id="panel-profile" role="tabpanel" aria-labelledby="tab-profile">
      <div class="settings-layout">
        <div class="section">
          <div class="section-head">
            <div class="section-head-main">
              <span class="section-title"><span class="s-ico" aria-hidden="true">👤</span> <?= $is_admin ? 'Admin' : 'Staff' ?> Profile</span>
              <span class="section-sub">Your login account</span>
            </div>
          </div>
          <div class="section-body">
            <form method="POST">
              <input type="hidden" name="update_profile" value="1"/>
              <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($settings_csrf); ?>"/>
              <div class="form-stack">
                <div class="form-grid">
                  <div class="field">
                    <label for="full_name">Full Name</label>
                    <input type="text" id="full_name" name="full_name" value="<?= htmlspecialchars($ap['full_name']) ?>" required/>
                  </div>
                  <div class="field">
                    <label for="email">Email Address</label>
                    <input type="email" id="email" name="email" value="<?= htmlspecialchars($ap['email']) ?>" required/>
                  </div>
                </div>
                <div class="field">
                  <label for="profile_role">Role</label>
                  <input type="text" id="profile_role" value="<?= htmlspecialchars(staff_role_label()) ?>" readonly/>
                </div>
              </div>
              <div class="form-actions">
                <button type="submit" class="btn-primary">Update Profile</button>
              </div>
            </form>
          </div>
        </div>

        <aside class="settings-aside">
          <div class="section">
            <div class="section-head">
              <div class="section-head-main">
                <span class="section-title"><span class="s-ico" aria-hidden="true">🪪</span> Account</span>
              </div>
            </div>
            <div class="section-body">
              <div class="account-card">
                <div class="account-avatar"><?= strtoupper(substr($admin_name, 0, 1)) ?></div>
                <div class="account-name"><?= htmlspecialchars($admin_name) ?></div>
                <div class="account-email"><?= htmlspecialchars($ap['email']) ?></div>
                <span class="role-pill"><?= htmlspecialchars(staff_role_label()) ?></span>
              </div>
              <?php if ($can_payments): ?>
              <div class="kv"><span>Pending payments</span><a href="payments.php"><?= $pending_payments ?></a></div>
              <?php endif; ?>
              <div class="kv"><span>Account status</span><strong>Active</strong></div>
              <div class="mini-note">Changing your email updates the login used for this admin account.</div>
            </div>
          </div>
        </aside>
      </div>
    </section>

    <!-- SECURITY -->
    <section class="tab-panel" id="panel-security" role="tabpanel" aria-labelledby="tab-security">
      <div class="settings-layout">
        <div class="section">
          <div class="section-head">
            <div class="section-head-main">
              <span class="section-title"><span class="s-ico" aria-hidden="true">🔒</span> Change Password</span>
              <span class="section-sub">Minimum 6 characters</span>
            </div>
            <label class="switch">
              <input type="checkbox" id="showPasswords"/>
              <span class="switch-track" aria-hidden="true"><span class="switch-knob"></span></span>
              <span class="switch-label">Show passwords</span>
            </label>
          </div>
          <div class="section-body">
            <form method="POST">
              <input type="hidden" name="change_password" value="1"/>
              <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($settings_csrf); ?>"/>
              <div class="form-stack">
                <div class="field">
                  <label for="current_password">Current Password</label>
                  <input type="password" id="current_password" name="current_password" placeholder="Enter current password" autocomplete="current-password" required/>
                </div>
                <div class="form-grid">
                  <div class="field">
                    <label for="new_password">New Password</label>
                    <input type="password" id="new_password" name="new_password" placeholder="New password" autocomplete="new-password" required/>
                  </div>
                  <div class="field">
                    <label for="confirm_password">Confirm New Password</label>
                    <input type="password" id="confirm_password" name="confirm_password" placeholder="Repeat new password" autocomplete="new-password" required/>
                  </div>
                </div>
              </div>
              <div class="form-actions">
                <button type="submit" class="btn-primary">Update Password</button>
              </div>
            </form>
          </div>
        </div>

        <aside class="settings-aside">
          <div class="section">
            <div class="section-head">
              <div class="section-head-main">
                <span class="section-title"><span class="s-ico" aria-hidden="true">🛡️</span> Password Tips</span>
              </div>
            </div>
            <div class="section-body">
              <ul class="tips">
                <li>Use at least 6 characters.</li>
                <li>Mix letters, numbers, and symbols.</li>
                <li>Avoid reusing an old password.</li>
                <li>Update it if you suspect unauthorized access.</li>
              </ul>
              <div class="mini-note">Passwords are stored securely using bcrypt hashing.</div>
            </div>
          </div>
        </aside>
      </div>
    </section>

    <?php if ($is_admin): ?>
    <!-- SYSTEM -->
    <section class="tab-panel" id="panel-system" role="tabpanel" aria-labelledby="tab-system">
      <div class="settings-layout">
        <div class="section">
          <div class="section-head">
            <div class="section-head-main">
              <span class="section-title"><span class="s-ico" aria-hidden="true">🖥️</span> System Information</span>
              <span class="section-sub">Read only</span>
            </div>
          </div>
          <div class="section-body">
            <div class="form-grid three">
              <div class="field">
                <label for="php_version">PHP Version</label>
                <input type="text" id="php_version" value="<?= phpversion() ?>" readonly/>
              </div>
              <div class="field">
                <label for="database">Database</label>
                <input type="text" id="database" value="red iron (MySQL)" readonly/>
              </div>
              <div class="field">
                <label for="server_time">Server Time</label>
                <input type="text" id="server_time" value="<?= date('M j, Y g:i A') ?>" readonly/>
              </div>
              <div class="field">
                <label for="session_admin">Session Admin</label>
                <input type="text" id="session_admin" value="<?= htmlspecialchars($ap['email']) ?>" readonly/>
              </div>
              <div class="field">
                <label for="environment">Environment</label>
                <input type="text" id="environment" value="XAMPP / Local" readonly/>
              </div>
              <div class="field">
                <label for="session_id">Session ID</label>
                <input type="text" id="session_id" value="<?= substr(session_id(),0,16) ?>..." readonly/>
              </div>
            </div>
          </div>
        </div>

        <aside class="settings-aside">
          <div class="section">
            <div class="section-head">
              <div class="section-head-main">
                <span class="section-title"><span class="s-ico" aria-hidden="true">🚪</span> Kiosk &amp; Shortcuts</span>
              </div>
            </div>
            <div class="section-body">
              <a class="quick-link" href="admin_checkin.php"><span class="ql-ico" aria-hidden="true">🚪</span> Check-In Kiosk<span class="ql-arrow" aria-hidden="true">›</span></a>
              <a class="quick-link" href="admin_enroll_rfid.php"><span class="ql-ico" aria-hidden="true">🏷️</span> Enroll RFID<span class="ql-arrow" aria-hidden="true">›</span></a>
              <a class="quick-link" href="admin_access_codes.php"><span class="ql-ico" aria-hidden="true">🔑</span> Access Codes<span class="ql-arrow" aria-hidden="true">›</span></a>
              <a class="quick-link" href="analytics.php"><span class="ql-ico" aria-hidden="true">📊</span> Analytics<span class="ql-arrow" aria-hidden="true">›</span></a>
              <div class="mini-note">Kiosk and RFID hardware are managed from the Check-In Kiosk and Enroll RFID screens.</div>
            </div>
          </div>
        </aside>
      </div>
    </section>

    <!-- STAFF PERMISSIONS -->
    <section class="tab-panel" id="panel-permissions" role="tabpanel" aria-labelledby="tab-permissions">
      <div class="settings-layout">
        <div class="section">
          <div class="section-head">
            <div class="section-head-main">
              <span class="section-title"><span class="s-ico" aria-hidden="true">🛡️</span> Staff Access &amp; Permissions</span>
              <span class="section-sub">Control what staff accounts can see and open</span>
            </div>
          </div>
          <div class="section-body">
            <form method="POST">
              <input type="hidden" name="update_staff_permissions" value="1"/>
              <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($settings_csrf); ?>"/>
              <div class="perm-list">
                <?php foreach (staff_permission_labels() as $module => $meta): ?>
                  <?php
                    $settingKey = staff_permission_modules()[$module] ?? '';
                    $isOn = $settingKey !== '' && !empty($staffPerms[$settingKey]);
                  ?>
                  <div class="perm-item">
                    <div class="perm-copy">
                      <div class="perm-name"><?= htmlspecialchars($meta['label']) ?></div>
                      <div class="perm-desc"><?= htmlspecialchars($meta['desc']) ?></div>
                    </div>
                    <label class="switch">
                      <input type="checkbox" name="permissions[<?= htmlspecialchars($settingKey) ?>]" value="1"<?= $isOn ? ' checked' : '' ?>/>
                      <span class="switch-track" aria-hidden="true"><span class="switch-knob"></span></span>
                      <span class="switch-label"><?= $isOn ? 'Visible' : 'Hidden' ?></span>
                    </label>
                  </div>
                <?php endforeach; ?>
              </div>
              <div class="form-actions">
                <button type="submit" class="btn-primary">Save Staff Permissions</button>
              </div>
            </form>
          </div>
        </div>

        <aside class="settings-aside">
          <div class="section">
            <div class="section-head">
              <div class="section-head-main">
                <span class="section-title"><span class="s-ico" aria-hidden="true">🔐</span> Admin-Only</span>
              </div>
            </div>
            <div class="section-body">
              <ul class="tips">
                <li>Administrators always have full access.</li>
                <li>Turning a module off hides its sidebar links and dashboard widgets from staff.</li>
                <li>Direct URLs are blocked even when a link is hidden.</li>
                <li>GCash, bank, pricing, staff accounts, and this permissions tab remain admin-only.</li>
              </ul>
              <div class="mini-note">Changes apply the next time a staff account loads a page.</div>
            </div>
          </div>
        </aside>
      </div>

      <div class="section perm-accounts">
        <div class="section-head">
          <div class="section-head-main">
            <span class="section-title"><span class="s-ico" aria-hidden="true">👥</span> Staff Accounts</span>
            <span class="section-sub">Create and remove front-desk logins</span>
          </div>
        </div>
        <div class="section-body">
          <form method="POST">
            <input type="hidden" name="update_staff_account" value="1"/>
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($settings_csrf); ?>"/>
            <div class="form-stack">
              <div class="form-grid three">
                <div class="field">
                  <label for="staff_name">Full Name</label>
                  <input type="text" id="staff_name" name="staff_name" placeholder="Front Desk Staff" required/>
                </div>
                <div class="field">
                  <label for="staff_email">Email Address</label>
                  <input type="email" id="staff_email" name="staff_email" placeholder="staff@fitx.com" required/>
                </div>
                <div class="field">
                  <label for="staff_password">Temporary Password</label>
                  <input type="password" id="staff_password" name="staff_password" placeholder="At least 6 characters" minlength="6" autocomplete="new-password" required/>
                </div>
              </div>
            </div>
            <div class="form-actions">
              <button type="submit" class="btn-primary">Create Staff Account</button>
            </div>
          </form>

          <?php if (empty($staffAccounts)): ?>
            <div class="info-box">No staff accounts yet. Create one above to give a front-desk employee limited panel access.</div>
          <?php else: ?>
            <div class="perm-list perm-accounts">
              <?php foreach ($staffAccounts as $account): ?>
                <div class="perm-item">
                  <div class="perm-copy">
                    <div class="perm-name"><?= htmlspecialchars($account['full_name']) ?></div>
                    <div class="perm-desc"><?= htmlspecialchars($account['email']) ?> · added <?= date('M j, Y', strtotime($account['created_at'])) ?></div>
                  </div>
                  <form method="POST" onsubmit="return confirm('Remove this staff account?');">
                    <input type="hidden" name="delete_staff_account" value="1"/>
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($settings_csrf); ?>"/>
                    <input type="hidden" name="staff_id" value="<?= (int)$account['id'] ?>"/>
                    <button type="submit" class="perm-remove">Remove</button>
                  </form>
                </div>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>
        </div>
      </div>
    </section>
    <?php endif; ?>

  </div>
</div><!-- /.wrapper -->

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

// Settings tabs: remembers the active section across reloads.
(function () {
  var root = document.getElementById('settingsTabs');
  if (!root) return;
  var tabs = Array.prototype.slice.call(root.querySelectorAll('[role="tab"]'));
  var panels = Array.prototype.slice.call(document.querySelectorAll('.tab-panel'));
  var names = tabs.map(function (t) { return t.getAttribute('data-tab'); });
  var fallback = (root.querySelector('[role="tab"].active') || tabs[0]).getAttribute('data-tab');
  var KEY = 'fitx-settings-tab';
  function valid(name) { return names.indexOf(name) !== -1; }
  function saved() { try { return localStorage.getItem(KEY); } catch (e) { return null; } }
  function activate(name, focus) {
    if (!valid(name)) name = fallback;
    tabs.forEach(function (t) {
      var on = t.getAttribute('data-tab') === name;
      t.classList.toggle('active', on);
      t.setAttribute('aria-selected', on ? 'true' : 'false');
      t.setAttribute('tabindex', on ? '0' : '-1');
      if (on && focus) t.focus();
    });
    panels.forEach(function (p) {
      p.classList.toggle('active', p.id === 'panel-' + name);
    });
    try { localStorage.setItem(KEY, name); } catch (e) {}
  }
  root.classList.add('tabs-ready');
  activate(saved() || fallback);
  tabs.forEach(function (t, i) {
    t.addEventListener('click', function () { activate(t.getAttribute('data-tab')); });
    t.addEventListener('keydown', function (e) {
      var idx = i;
      if (e.key === 'ArrowRight') idx = (i + 1) % tabs.length;
      else if (e.key === 'ArrowLeft') idx = (i - 1 + tabs.length) % tabs.length;
      else if (e.key === 'Home') idx = 0;
      else if (e.key === 'End') idx = tabs.length - 1;
      else return;
      e.preventDefault();
      activate(tabs[idx].getAttribute('data-tab'), true);
    });
  });
})();

// Password visibility toggle (UI only).
(function () {
  var toggle = document.getElementById('showPasswords');
  if (!toggle) return;
  var fields = Array.prototype.slice.call(document.querySelectorAll('#panel-security input[type="password"]'));
  toggle.addEventListener('change', function () {
    fields.forEach(function (f) { f.type = toggle.checked ? 'text' : 'password'; });
  });
})();

// Staff permission switches: keep the Visible/Hidden label in sync.
(function () {
  var inputs = document.querySelectorAll('#panel-permissions .switch input[type="checkbox"]');
  Array.prototype.forEach.call(inputs, function (input) {
    input.addEventListener('change', function () {
      var label = input.parentNode.querySelector('.switch-label');
      if (label) label.textContent = input.checked ? 'Visible' : 'Hidden';
    });
  });
})();

// Submit feedback: prevent accidental double submits without changing form behavior.
(function () {
  var forms = document.querySelectorAll('form[method="POST"]');
  Array.prototype.forEach.call(forms, function (form) {
    form.addEventListener('submit', function () {
      var btn = form.querySelector('button[type="submit"]');
      if (!btn || btn.disabled) return;
      btn.dataset.label = btn.textContent;
      btn.disabled = true;
      btn.textContent = 'Saving…';
      window.setTimeout(function () {
        btn.disabled = false;
        btn.textContent = btn.dataset.label || 'Save';
      }, 5000);
    });
  });
})();
</script>
</body>
</html>