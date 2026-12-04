<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/guard.php';
if (!isset($_SESSION['user_id'])) { header('Location: ../index.php'); exit; }
if ($_SESSION['role'] !== 'admin') { header('Location: ../index.php'); exit; }

require_once __DIR__ . '/../visit_helpers.php';
auto_close_stale_visits($conn);

require_once __DIR__ . '/../membership_helpers.php';
membership_ensure_column($conn, 'users', 'rfid_card_id', 'VARCHAR(50) NULL DEFAULT NULL');
require_once __DIR__ . '/../upload_helpers.php';

$admin_name = $_SESSION['full_name'];

// CSRF token for the remove-member form
if (empty($_SESSION['csrf'])) { $_SESSION['csrf'] = bin2hex(random_bytes(32)); }

// Remove a member
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_member'])) {
    if (!hash_equals($_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) {
        http_response_code(403); exit('Invalid request.');
    }
    $uid = (int)($_POST['user_id'] ?? 0);
    if ($uid > 0) {
        $s = $conn->prepare("DELETE FROM users WHERE id = ? AND role = 'member'");
        $s->bind_param('i', $uid); $s->execute(); $s->close();
    }
    header('Location: all_members.php?deleted=1'); exit;
}

// Create a walk-in member account
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_member'])) {
    if (!hash_equals($_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) {
        http_response_code(403);
        exit('Invalid request.');
    }

    $full_name = trim((string)($_POST['full_name'] ?? ''));
    $email = trim((string)($_POST['email'] ?? ''));
    $password = (string)($_POST['password'] ?? '');
    $rfid = trim((string)($_POST['rfid_card_id'] ?? ''));
    $photoPath = null;
    $error = '';

    if ($full_name === '' || $email === '' || $password === '') {
        $error = 'Please fill in the name, email, and password.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid email address.';
    } elseif (strlen($email) > 150) {
        $error = 'Email must be 150 characters or fewer.';
    } elseif (strlen($password) < 8) {
        $error = 'Password must be at least 8 characters.';
    } elseif ((function_exists('mb_strlen') ? mb_strlen($full_name) : strlen($full_name)) > 100) {
        $error = 'Full name must be 100 characters or fewer.';
    } elseif (strlen($rfid) > 50) {
        $error = 'RFID UID must be 50 characters or fewer.';
    } else {
        try {
            $s = $conn->prepare("SELECT id FROM users WHERE email = ? LIMIT 1");
            $s->bind_param('s', $email);
            $s->execute();
            $exists = $s->get_result()->fetch_assoc();
            $s->close();
            if ($exists) {
                $error = 'That email is already registered.';
            }

            if ($error === '' && $rfid !== '') {
                $s = $conn->prepare("SELECT id, full_name FROM users WHERE rfid_card_id = ? LIMIT 1");
                $s->bind_param('s', $rfid);
                $s->execute();
                $card_owner = $s->get_result()->fetch_assoc();
                $s->close();
                if ($card_owner) {
                    $error = 'That RFID card is already linked to ' . $card_owner['full_name'] . '.';
                }
            }

            // Optional profile photo. upload_store_image() validates the real
            // MIME type and image header, enforces the size cap, and stores a
            // randomly generated filename under uploads/profile_photos/.
            if ($error === '') {
                $photoFile = $_FILES['profile_photo'] ?? null;
                if (is_array($photoFile) && (int)($photoFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                    $photoExt = strtolower((string)pathinfo((string)($photoFile['name'] ?? ''), PATHINFO_EXTENSION));
                    if (!in_array($photoExt, ['jpg', 'jpeg', 'png', 'webp'], true)) {
                        $error = 'Profile photo must be a JPG, PNG, or WebP image.';
                    } elseif ((int)$photoFile['error'] !== UPLOAD_ERR_OK) {
                        $error = 'The profile photo could not be uploaded. Please try again.';
                    } else {
                        $storedPhoto = upload_store_image($photoFile, 'profile_photos', 'walkin');
                        if ($storedPhoto === null) {
                            $error = 'Invalid profile photo. Use a JPG, PNG, or WebP image up to 5 MB.';
                        } else {
                            $photoPath = $storedPhoto;
                        }
                    }
                }
            }

            if ($error === '') {
                $rfidUid = $rfid !== '' ? $rfid : null;
                $hash = password_hash($password, PASSWORD_BCRYPT);
                $s = $conn->prepare("INSERT INTO users (full_name, email, password, role, tier, rfid_card_id, photo_url) VALUES (?, ?, ?, 'member', 'basic', ?, ?)");
                if (!$s) {
                    throw new RuntimeException($conn->error);
                }
                $s->bind_param('sssss', $full_name, $email, $hash, $rfidUid, $photoPath);
                if (!$s->execute()) {
                    throw new RuntimeException($conn->error);
                }
                $s->close();

                $_SESSION['members_flash'] = [
                    'type' => 'success',
                    'text' => 'Walk-in member "' . $full_name . '" created successfully.',
                ];
                header('Location: all_members.php');
                exit;
            }
        } catch (Throwable $e) {
            if (isset($s) && $s instanceof mysqli_stmt) {
                try { $s->close(); } catch (Throwable $ignored) {}
            }
            if ($photoPath !== null) {
                upload_delete_stored_file($photoPath);
            }
            error_log('Walk-in member creation failed: ' . $e->getMessage());
            $error = 'Unable to create the member: ' . $e->getMessage() . ' Please try again.';
        }
    }

    $_SESSION['members_flash'] = ['type' => 'error', 'text' => $error, 'form' => 'create'];
    header('Location: all_members.php');
    exit;
}

// Update an existing member profile
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_member'])) {
    if (!hash_equals($_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) {
        http_response_code(403);
        exit('Invalid request.');
    }

    $member_id = (int)($_POST['user_id'] ?? 0);
    $full_name = trim((string)($_POST['full_name'] ?? ''));
    $email = trim((string)($_POST['email'] ?? ''));
    $newPhotoPath = null;
    $error = '';

    if ($member_id <= 0) {
        $error = 'That member could not be found.';
    } elseif ($full_name === '' || $email === '') {
        $error = 'Please fill in the name and email.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid email address.';
    } elseif (strlen($email) > 150) {
        $error = 'Email must be 150 characters or fewer.';
    } elseif ((function_exists('mb_strlen') ? mb_strlen($full_name) : strlen($full_name)) > 100) {
        $error = 'Full name must be 100 characters or fewer.';
    }

    if ($error === '') {
        try {
            $s = $conn->prepare("SELECT id, photo_url FROM users WHERE id = ? AND role = 'member' LIMIT 1");
            $s->bind_param('i', $member_id);
            $s->execute();
            $member = $s->get_result()->fetch_assoc();
            $s->close();
            if (!$member) {
                $error = 'That member could not be found.';
            }
        } catch (Throwable $e) {
            error_log('Member lookup failed: ' . $e->getMessage());
            $error = 'Unable to update the member right now. Please try again.';
        }
    }

    if ($error === '') {
        try {
            $s = $conn->prepare("SELECT id FROM users WHERE email = ? AND id <> ? LIMIT 1");
            $s->bind_param('si', $email, $member_id);
            $s->execute();
            $email_taken = $s->get_result()->fetch_assoc();
            $s->close();
            if ($email_taken) {
                $error = 'That email is already registered to another account.';
            }
        } catch (Throwable $e) {
            error_log('Member email check failed: ' . $e->getMessage());
            $error = 'Unable to update the member right now. Please try again.';
        }
    }

    // Optional replacement photo. Leave blank to keep the current one.
    if ($error === '') {
        $photoFile = $_FILES['profile_photo'] ?? null;
        if (is_array($photoFile) && (int)($photoFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $photoExt = strtolower((string)pathinfo((string)($photoFile['name'] ?? ''), PATHINFO_EXTENSION));
            if (!in_array($photoExt, ['jpg', 'jpeg', 'png', 'webp'], true)) {
                $error = 'Profile photo must be a JPG, PNG, or WebP image.';
            } elseif ((int)$photoFile['error'] !== UPLOAD_ERR_OK) {
                $error = 'The profile photo could not be uploaded. Please try again.';
            } else {
                $storedPhoto = upload_store_image($photoFile, 'profile_photos', 'member');
                if ($storedPhoto === null) {
                    $error = 'Invalid profile photo. Use a JPG, PNG, or WebP image up to 5 MB.';
                } else {
                    $newPhotoPath = $storedPhoto;
                }
            }
        }
    }

    if ($error === '') {
        $oldPhotoPath = (string)($member['photo_url'] ?? '');
        $finalPhoto = $newPhotoPath !== null ? $newPhotoPath : $oldPhotoPath;
        if ($finalPhoto === '') {
            $finalPhoto = null;
        }
        try {
            $s = $conn->prepare("UPDATE users SET full_name = ?, email = ?, photo_url = ? WHERE id = ? AND role = 'member'");
            if (!$s) {
                throw new RuntimeException($conn->error);
            }
            $s->bind_param('sssi', $full_name, $email, $finalPhoto, $member_id);
            if (!$s->execute()) {
                throw new RuntimeException($conn->error);
            }
            $s->close();

            // Only delete the previous file when it was replaced and it lives
            // inside the uploads/ tree; external photo URLs are left alone.
            if ($newPhotoPath !== null && $oldPhotoPath !== '' && $oldPhotoPath !== $newPhotoPath) {
                upload_delete_stored_file($oldPhotoPath);
            }

            $_SESSION['members_flash'] = [
                'type' => 'success',
                'text' => 'Profile updated for "' . $full_name . '".',
            ];
            header('Location: all_members.php');
            exit;
        } catch (Throwable $e) {
            if (isset($s) && $s instanceof mysqli_stmt) {
                try { $s->close(); } catch (Throwable $ignored) {}
            }
            if ($newPhotoPath !== null) {
                upload_delete_stored_file($newPhotoPath);
                $newPhotoPath = null;
            }
            error_log('Member profile update failed: ' . $e->getMessage());
            $error = 'Unable to update the member right now. Please try again.';
        }
    }

    if ($error !== '') {
        if ($newPhotoPath !== null) {
            upload_delete_stored_file($newPhotoPath);
        }
        $_SESSION['members_flash'] = ['type' => 'error', 'text' => $error];
        header('Location: all_members.php');
        exit;
    }
}

// ---- Filters ---------------------------------------------------------------
$allowed_status = ['all', 'active', 'expiring', 'expired', 'inside'];
$filter = $_GET['status'] ?? 'all';
if (!in_array($filter, $allowed_status, true)) { $filter = 'all'; }
$search = trim($_GET['search'] ?? '');

// Fixed SQL fragments only (never built from user input)
$status_sql = [
    'all'      => '1=1',
    'active'   => 'expires_at >= NOW()',
    'expiring' => 'expires_at >= NOW() AND expires_at < DATE_ADD(NOW(), INTERVAL 7 DAY)',
    'expired'  => '(expires_at IS NULL OR expires_at < NOW())',
    'inside'   => 'inside_now > 0',
][$filter];

$inner_where = "u.role = 'member'";
$params = []; $types = '';
if ($search !== '') {
    $inner_where .= " AND (u.full_name LIKE ? OR u.email LIKE ?)";
    $params[] = "%$search%"; $params[] = "%$search%"; $types .= 'ss';
}

$sql = "
    SELECT * FROM (
        SELECT u.id, u.full_name, u.email, u.created_at, u.photo_url, u.rfid_card_id,
               (SELECT MAX(p.expires_at) FROM payments p
                 WHERE p.user_id = u.id AND p.status = 'paid') AS expires_at,
               (SELECT MAX(al.checked_in_at) FROM access_logs al
                 WHERE al.user_id = u.id AND al.access_granted = 1) AS last_visit,
               (SELECT COUNT(*) FROM access_logs al
                 WHERE al.user_id = u.id AND al.access_granted = 1
                   AND MONTH(al.checked_in_at) = MONTH(NOW())
                   AND YEAR(al.checked_in_at) = YEAR(NOW())) AS visits_month,
               (SELECT COUNT(*) FROM access_logs al
                 WHERE al.user_id = u.id AND al.access_granted = 1
                   AND al.checked_out_at IS NULL) AS inside_now
        FROM users u
        WHERE $inner_where
    ) m
    WHERE $status_sql
    ORDER BY (inside_now > 0) DESC,
             (IFNULL(expires_at, '1970-01-01') >= NOW()) DESC,
             full_name ASC
";
$st = $conn->prepare($sql);
if (!$st) {
    $members = [];
} else {
    if ($params) {
        $st->bind_param($types, ...$params);
    }
    $st->execute();
    $members = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();
}

// ---- Stats (always across all members) ------------------------------------
$r = $conn->query("SELECT COUNT(*) c FROM users WHERE role = 'member'");
$total_members = (int)$r->fetch_assoc()['c']; $r->close();

$r = $conn->query("
    SELECT COUNT(*) c FROM users u
    WHERE u.role = 'member'
      AND EXISTS (SELECT 1 FROM payments p WHERE p.user_id = u.id AND p.status = 'paid' AND p.expires_at >= NOW())
");
$total_active = (int)$r->fetch_assoc()['c']; $r->close();

$r = $conn->query("
    SELECT COUNT(*) c FROM users u
    WHERE u.role = 'member'
      AND (SELECT MAX(p.expires_at) FROM payments p WHERE p.user_id = u.id AND p.status = 'paid')
          BETWEEN NOW() AND DATE_ADD(NOW(), INTERVAL 7 DAY)
");
$total_expiring = (int)$r->fetch_assoc()['c']; $r->close();

$total_expired = max(0, $total_members - $total_active);

$r = $conn->query("SELECT COUNT(DISTINCT user_id) c FROM access_logs WHERE access_granted = 1 AND checked_out_at IS NULL");
$total_inside = (int)$r->fetch_assoc()['c']; $r->close();

$conn->close();

// ---- Helpers ---------------------------------------------------------------
function time_ago($datetime) {
    $diff = time() - strtotime($datetime);
    if ($diff < 60)     return 'just now';
    if ($diff < 3600)   return floor($diff / 60) . ' min ago';
    if ($diff < 86400)  return floor($diff / 3600) . ' hr ago';
    if ($diff < 604800) return floor($diff / 86400) . ' day' . (floor($diff / 86400) > 1 ? 's' : '') . ' ago';
    return date('M j', strtotime($datetime));
}

function member_initials($name) {
    $name = trim((string)$name);
    if ($name === '') return '?';
    $parts = preg_split('/\s+/', $name) ?: [];
    $first = $parts[0] ?? '';
    $last = count($parts) > 1 ? $parts[count($parts) - 1] : '';
    $firstChar = function_exists('mb_substr') ? mb_substr($first, 0, 1) : substr($first, 0, 1);
    $lastChar = function_exists('mb_substr') ? mb_substr($last, 0, 1) : substr($last, 0, 1);
    $initials = $firstChar . $lastChar;
    return function_exists('mb_strtoupper') ? mb_strtoupper($initials) : strtoupper($initials);
}

function member_photo_url($photo) {
    $photo = trim((string)$photo);
    if ($photo === '') return '';
    if (preg_match('#^(?:https?:)?//#i', $photo)) return $photo;
    if (str_starts_with($photo, '/')) return $photo;
    if (!preg_match('#^[a-z0-9_\-./]+$#i', $photo) || strpos($photo, '..') !== false) return '';
    return '../' . ltrim($photo, './');
}

function tab_link($key, $label, $count, $current, $search) {
    $qs = ['status' => $key];
    if ($search !== '') $qs['search'] = $search;
    $cls = 'tab' . ($current === $key ? ' on' : '');
    return '<a class="' . $cls . '" href="all_members.php?' . htmlspecialchars(http_build_query($qs)) . '">'
         . htmlspecialchars($label) . ' <span class="tab-n">' . (int)$count . '</span></a>';
}
?>
<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
  <meta charset="UTF-8"/>
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover"/>
  <meta name="theme-color" content="#F8F9FA"/>
  <meta name="apple-mobile-web-app-capable" content="yes"/>
  <meta name="apple-mobile-web-app-status-bar-style" content="default"/>
  <title>FitX Admin — Members</title>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet"/>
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
      --amber: #D97706;
      --amber-soft: rgba(217, 119, 6, 0.12);
      --violet: #7C3AED;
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
      --amber: #F0B232;
      --amber-soft: rgba(240, 178, 50, 0.14);
      --violet: #A78BFA;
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
      -webkit-font-smoothing: antialiased;
      transition: background-color 0.2s ease, color 0.2s ease;
    }
    @supports (min-height: 100dvh) { body { min-height: 100dvh; } }
    body.modal-open, body.nav-open { overflow: hidden; }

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

    /* ===== MAIN SHELL ===== */
    .main { margin-left: 0; min-height: 100vh; display: flex; flex-direction: column; transition: margin-left 0.28s cubic-bezier(0.4, 0, 0.2, 1); }
    @media (min-width: 1025px) { body:not(.nav-collapsed) .main { margin-left: var(--sidebar-w); } }
    @supports (min-height: 100dvh) { .main { min-height: 100dvh; } }

    /* ===== TOP BAR ===== */
    .topbar { position: sticky; top: 0; z-index: 150; display: flex; align-items: center; gap: 10px; height: calc(var(--top-h) + env(safe-area-inset-top)); padding: env(safe-area-inset-top) max(16px, env(safe-area-inset-right)) 0 max(16px, env(safe-area-inset-left)); background: var(--surface); border-bottom: 1px solid var(--border); flex-shrink: 0; }
    .nav-toggle { width: 36px; height: 36px; flex-shrink: 0; display: flex; align-items: center; justify-content: center; border-radius: 8px; border: 1px solid var(--border); background: var(--panel); color: var(--text); font-size: 18px; line-height: 1; cursor: pointer; transition: border-color 0.15s, color 0.15s, background 0.15s; -webkit-tap-highlight-color: transparent; }
    .nav-toggle:hover { border-color: var(--accent-border); color: var(--accent); background: var(--accent-soft); }
    .nav-toggle:focus-visible, .theme-switch:focus-visible, .side-link:focus-visible, .side-logout:focus-visible, .btn-filter:focus-visible, .btn-reset:focus-visible, .tab:focus-visible, .btn-action:focus-visible, .modal-close:focus-visible, .btn-danger:focus-visible, .btn-cancel:focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; }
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
    .page-header-inner { max-width: 1360px; margin: 0 auto; padding: 17px 24px; display: flex; align-items: center; justify-content: space-between; gap: 16px; }
    .page-header-copy { min-width: 0; }
    .banner-eyebrow { display: inline-flex; align-items: center; gap: 6px; font-size: 9.5px; font-weight: 700; letter-spacing: 1.6px; text-transform: uppercase; color: var(--accent); margin-bottom: 3px; }
    .banner-eyebrow::before { content: ""; width: 12px; height: 2px; border-radius: 2px; background: var(--accent); }
    .banner-title { font-size: 23px; font-weight: 800; letter-spacing: -0.5px; line-height: 1.15; color: var(--text); }
    .banner-sub { font-size: 12px; color: var(--sub); margin-top: 3px; }
    .banner-sub strong { color: var(--muted); font-weight: 600; }
    .banner-right { flex-shrink: 0; }
    .header-chip { min-width: 148px; padding: 8px 13px; text-align: right; background: var(--accent-soft); border: 1px solid var(--accent-border); border-radius: 9px; }
    .header-stat-val { font-size: 21px; font-weight: 800; letter-spacing: -0.45px; line-height: 1.1; color: var(--accent); }
    .header-stat-lbl { font-size: 9px; font-weight: 600; letter-spacing: 0.06em; text-transform: uppercase; color: var(--sub); margin-top: 2px; }

    /* ===== CONTENT ===== */
    .wrapper { width: 100%; max-width: 1360px; margin: 0 auto; padding: 18px 24px 26px; flex: 1; }
    .alert-red { background: var(--red-soft); border: 1px solid var(--red); color: var(--red); font-size: 12px; padding: 9px 13px; border-radius: 8px; margin-bottom: 14px; font-weight: 600; }

    /* Stats */
    .stats-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px; margin-bottom: 16px; }
    .scard { background: var(--card); border: 1px solid var(--border); border-radius: 10px; padding: 14px 16px; display: flex; align-items: center; gap: 12px; min-width: 0; box-shadow: var(--shadow-sm); transition: border-color 0.15s, background 0.2s; }
    .scard:hover { border-color: var(--border2); }
    .scard-icon { width: 40px; height: 40px; border-radius: 9px; display: flex; align-items: center; justify-content: center; font-size: 18px; flex-shrink: 0; }
    .scard-icon.ic-blue { background: var(--blue-soft); }
    .scard-icon.ic-green { background: var(--green-soft); }
    .scard-icon.ic-amber { background: var(--amber-soft); }
    .scard-icon.ic-red { background: var(--red-soft); }
    .scard-copy { min-width: 0; }
    .scard-val { font-size: 23px; font-weight: 800; letter-spacing: -0.6px; line-height: 1.05; color: var(--accent); }
    .scard-lbl { font-size: 11.5px; color: var(--muted); margin-top: 2px; font-weight: 600; }
    .scard-note { font-size: 10px; color: var(--sub); margin-top: 1px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }

    /* Section */
    .section { background: var(--card); border: 1px solid var(--border); border-radius: 10px; overflow: hidden; min-width: 0; box-shadow: var(--shadow-sm); }
    .section-head { padding: 11px 16px; border-bottom: 1px solid var(--border); display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px; background: var(--panel); }
    .head-left { display: flex; align-items: center; gap: 8px; min-width: 0; }
    .section-title { font-size: 12.5px; font-weight: 700; letter-spacing: 0.1px; }
    .section-meta { display: inline-flex; align-items: center; padding: 2px 7px; border: 1px solid var(--border); border-radius: 999px; background: var(--card); font-size: 9.5px; font-weight: 600; color: var(--sub); white-space: nowrap; }

    /* Search & filter toolbar */
    .search-form { display: flex; align-items: center; gap: 7px; flex-wrap: nowrap; min-width: 0; }
    .search-field { position: relative; display: flex; align-items: center; min-width: 0; flex: 0 1 260px; }
    .search-field svg { position: absolute; left: 10px; width: 14px; height: 14px; color: var(--sub); pointer-events: none; }
    .search-input { width: 100%; height: 32px; padding: 0 11px 0 31px; background: var(--card); border: 1px solid var(--border); border-radius: 7px; color: var(--text); font-family: var(--font); font-size: 11.5px; outline: none; transition: border-color 0.15s, box-shadow 0.15s; }
    .search-input::placeholder { color: var(--sub); }
    .search-input:focus { border-color: var(--accent-border); box-shadow: 0 0 0 3px var(--accent-soft); }
    .btn-filter { height: 32px; padding: 0 14px; background: var(--accent); border: 1px solid var(--accent); border-radius: 7px; color: #fff; font-family: var(--font); font-size: 11.5px; font-weight: 700; cursor: pointer; transition: background 0.15s, border-color 0.15s, box-shadow 0.15s; }
    .btn-filter:hover { background: var(--accent-hover); border-color: var(--accent-hover); box-shadow: 0 4px 12px rgba(255, 87, 34, 0.22); }
    .btn-reset { height: 32px; display: inline-flex; align-items: center; justify-content: center; padding: 0 12px; background: transparent; border: 1px solid var(--border); border-radius: 7px; color: var(--sub); font-family: var(--font); font-size: 11.5px; font-weight: 600; text-decoration: none; cursor: pointer; transition: color 0.15s, border-color 0.15s, background 0.15s; }
    .btn-reset:hover { color: var(--text); border-color: var(--border2); background: var(--card); }

    /* Filter tabs */
    .tabs { display: flex; align-items: center; gap: 6px; flex-wrap: nowrap; overflow-x: auto; padding: 10px 16px; border-bottom: 1px solid var(--border); scrollbar-width: none; -webkit-overflow-scrolling: touch; }
    .tabs::-webkit-scrollbar { display: none; }
    .tab { flex: 0 0 auto; display: inline-flex; align-items: center; gap: 6px; padding: 6px 10px; border-radius: 7px; font-size: 11px; font-weight: 600; color: var(--muted); text-decoration: none; border: 1px solid var(--border); background: var(--card); transition: background 0.15s, border-color 0.15s, color 0.15s, box-shadow 0.15s; }
    .tab:hover { color: var(--text); border-color: var(--border2); background: var(--panel); }
    .tab.on { background: var(--accent); border-color: var(--accent); color: #fff; font-weight: 700; box-shadow: 0 4px 12px rgba(255, 87, 34, 0.18); }
    .tab-n { min-width: 20px; padding: 0 6px; border: 1px solid var(--border); border-radius: 999px; background: var(--panel); color: var(--sub); font-size: 9.5px; font-weight: 700; line-height: 16px; text-align: center; }
    .tab.on .tab-n { background: rgba(255, 255, 255, 0.18); border-color: transparent; color: #fff; }

    /* Table */
    .section-body { min-width: 0; padding: 0 16px; }
    .table-wrap { overflow-x: auto; padding: 4px 0; -webkit-overflow-scrolling: touch; }
    .members-table { width: 100%; min-width: 720px; border-collapse: collapse; }
    .members-table thead th { padding: 9px 8px; text-align: left; font-size: 9px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.08em; color: var(--sub); border-bottom: 1px solid var(--border); white-space: nowrap; }
    .members-table thead th:first-child { padding-left: 2px; }
    .members-table thead th.th-actions { text-align: right; padding-right: 2px; }
    .members-table tbody td { padding: 9px 8px; font-size: 11.5px; color: var(--muted); border-bottom: 1px solid var(--border); vertical-align: middle; }
    .members-table tbody td:first-child { padding-left: 2px; }
    .members-table tbody td.col-actions { padding-right: 2px; text-align: right; }
    .member-row:last-child td { border-bottom: none; }
    .member-row:hover td { background: var(--panel); }
    .member-row.is-inside td:first-child { box-shadow: inset 3px 0 0 var(--accent); }
    .member-cell { display: flex; align-items: center; gap: 9px; min-width: 0; }
    .member-copy { min-width: 0; overflow: hidden; }
    .member-row { cursor: pointer; }
    .member-row:focus-visible { outline: 2px solid var(--accent); outline-offset: -2px; }
    .member-row td.col-actions { cursor: default; }
    .avatar { width: 32px; height: 32px; border-radius: 50%; background: var(--accent-soft); color: var(--accent); border: 1px solid var(--accent-border); display: flex; align-items: center; justify-content: center; font-weight: 700; font-size: 12px; flex-shrink: 0; overflow: hidden; }
    .avatar.in { box-shadow: 0 0 0 2px var(--accent-border); }
    .avatar-img { width: 100%; height: 100%; object-fit: cover; display: block; }
    .avatar-initials { line-height: 1; }
    .avatar-img[hidden], .avatar-initials[hidden] { display: none; }
    .td-name { font-weight: 600; font-size: 12px; color: var(--text); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .td-email { font-size: 10.5px; color: var(--sub); margin-top: 1px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .td-main { font-size: 11.5px; color: var(--text); font-weight: 600; white-space: nowrap; }
    .td-sub { font-size: 10px; color: var(--sub); margin-top: 1px; white-space: nowrap; }
    .td-sub.warn { color: var(--amber); }
    .td-sub.bad { color: var(--red); }
    .td-muted { color: var(--sub); font-size: 11px; }
    .joined-date { color: var(--muted); white-space: nowrap; }
    .visit-count { color: var(--accent); font-weight: 700; }

    /* Pills */
    .pill { display: inline-flex; align-items: center; gap: 5px; padding: 3px 7px; border-radius: 5px; font-size: 9.5px; font-weight: 700; line-height: 1.4; white-space: nowrap; }
    .pill.active { background: var(--green-soft); color: var(--green); }
    .pill.expiring { background: var(--amber-soft); color: var(--amber); }
    .pill.expired { background: var(--red-soft); color: var(--red); }
    .pill.none { background: var(--panel); color: var(--sub); border: 1px solid var(--border); }
    .pill.inside { background: var(--accent-soft); color: var(--accent); border: 1px solid var(--accent-border); }
    .dot { display: inline-block; width: 6px; height: 6px; border-radius: 50%; background: var(--accent); margin-right: 1px; animation: dotpulse 1.8s infinite; }
    @keyframes dotpulse { 0%, 100% { opacity: 1; } 50% { opacity: 0.35; } }

    /* Actions */
    .btn-action { display: inline-flex; align-items: center; justify-content: center; gap: 5px; min-height: 28px; padding: 4px 9px; border: 1px solid var(--border); border-radius: 6px; background: var(--panel); color: var(--muted); font-family: var(--font); font-size: 10.5px; font-weight: 600; cursor: pointer; transition: color 0.15s, border-color 0.15s, background 0.15s; }
    .btn-action svg { width: 12px; height: 12px; color: var(--accent); transition: color 0.15s; }
    .btn-action:hover { color: var(--red); border-color: var(--red); background: var(--red-soft); }
    .btn-action:hover svg { color: var(--red); }
    .members-empty { text-align: center; color: var(--sub); padding: 24px 0; font-size: 12px; }
    .empty-row td { border-bottom: none; }

    /* Table footer */
    .table-foot { display: flex; align-items: center; justify-content: space-between; gap: 10px; padding: 9px 16px; border-top: 1px solid var(--border); background: var(--panel); color: var(--sub); font-size: 10px; font-weight: 500; }
    .table-foot strong { color: var(--text); font-weight: 700; }

    /* Modal */
    .overlay { display: none; position: fixed; inset: 0; z-index: 400; padding: 20px; background: rgba(15, 23, 42, 0.48); align-items: center; justify-content: center; backdrop-filter: blur(4px); }
    .overlay.open { display: flex; animation: fadeIn 0.18s ease; }
    .modal { position: relative; width: 390px; max-width: 100%; max-height: calc(100dvh - 32px); overflow-y: auto; padding: 22px; background: var(--card); border: 1px solid var(--border); border-radius: 12px; box-shadow: var(--shadow-md); animation: modalIn 0.2s ease; }
    .modal-tag { font-size: 9px; font-weight: 700; letter-spacing: 1.5px; text-transform: uppercase; color: var(--red); margin-bottom: 6px; }
    .modal-title { font-size: 16px; font-weight: 700; color: var(--text); margin-bottom: 4px; }
    .modal .sub { font-size: 11.5px; line-height: 1.55; color: var(--sub); margin-bottom: 16px; }
    .modal .sub strong { color: var(--text); font-weight: 600; }
    .modal-close { position: absolute; top: 12px; right: 12px; width: 28px; height: 28px; display: flex; align-items: center; justify-content: center; border: 1px solid var(--border); border-radius: 7px; background: var(--panel); color: var(--sub); font-family: var(--font); font-size: 16px; line-height: 1; cursor: pointer; transition: color 0.15s, border-color 0.15s; }
    .modal-close:hover { color: var(--text); border-color: var(--border2); }
    .modal-btns { display: flex; gap: 8px; margin-top: 16px; }
    .btn-danger { flex: 1; padding: 9px; background: var(--red); border: 1px solid var(--red); border-radius: 7px; color: #fff; font-family: var(--font); font-size: 12px; font-weight: 700; cursor: pointer; transition: filter 0.15s; }
    .btn-danger:hover { filter: brightness(0.93); }
    .btn-cancel { padding: 9px 15px; background: transparent; border: 1px solid var(--border2); border-radius: 7px; color: var(--muted); font-family: var(--font); font-size: 12px; font-weight: 600; cursor: pointer; transition: color 0.15s, background 0.15s; }
    .btn-cancel:hover { color: var(--text); background: var(--panel); }
    @keyframes fadeIn { from { opacity: 0; } to { opacity: 1; } }
    @keyframes modalIn { from { opacity: 0; transform: translateY(6px) scale(0.99); } to { opacity: 1; transform: none; } }

    /* Member profile modal */
    .profile-modal { width: 460px; padding: 0; overflow: hidden; }
    .profile-head { display: flex; align-items: center; gap: 14px; padding: 20px 20px 16px; border-bottom: 1px solid var(--border); background: var(--panel); }
    .profile-avatar { position: relative; width: 84px; height: 84px; border-radius: 50%; overflow: hidden; flex-shrink: 0; display: flex; align-items: center; justify-content: center; background: var(--accent-soft); color: var(--accent); border: 2px solid var(--accent-border); font-size: 26px; font-weight: 800; box-shadow: 0 4px 14px rgba(15, 23, 42, 0.10); }
    .profile-avatar .avatar-img { width: 100%; height: 100%; object-fit: cover; }
    .profile-head-copy { min-width: 0; padding-right: 24px; }
    .profile-name { font-size: 17px; font-weight: 800; letter-spacing: -0.2px; color: var(--text); overflow-wrap: anywhere; }
    .profile-email { font-size: 11.5px; color: var(--sub); margin-top: 2px; overflow-wrap: anywhere; }
    .profile-badges { display: flex; align-items: center; gap: 6px; flex-wrap: wrap; margin-top: 8px; }
    .profile-body { padding: 16px 20px 20px; }
    .profile-actions { display: flex; gap: 8px; margin-top: 16px; }
    .profile-actions .btn-primary { flex: 1; }
    .profile-edit .modal-tag { color: var(--accent); }
    .profile-edit .modal-btns .btn-primary { flex: 1; }
    .profile-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px 14px; }
    .profile-item { min-width: 0; }
    .profile-label { font-size: 8.5px; font-weight: 700; letter-spacing: 0.07em; text-transform: uppercase; color: var(--sub); margin-bottom: 3px; }
    .profile-value { font-size: 12px; font-weight: 600; color: var(--text); overflow-wrap: anywhere; }
    .profile-value.muted { color: var(--sub); font-weight: 500; }
    .profile-sub { font-size: 10px; color: var(--sub); margin-top: 2px; overflow-wrap: anywhere; }
    .profile-value.mono { font-family: 'SFMono-Regular', Consolas, 'Liberation Mono', monospace; font-size: 11px; letter-spacing: 0.02em; }
    .profile-value.mono.is-linked { color: var(--accent); }
    @media (max-width: 420px) { .profile-grid { grid-template-columns: 1fr; } }

    /* Walk-in photo picker */
    .photo-field .optional { font-weight: 500; text-transform: none; letter-spacing: 0; color: var(--sub); }
    .photo-picker { display: flex; align-items: center; gap: 12px; }
    .photo-preview { position: relative; width: 64px; height: 64px; border-radius: 50%; border: 1px dashed var(--border2); background: var(--panel); display: flex; align-items: center; justify-content: center; overflow: hidden; flex-shrink: 0; color: var(--sub); transition: border-color 0.15s, background 0.15s; }
    .photo-preview:hover { border-color: var(--accent); background: var(--accent-soft); }
    .photo-preview svg { width: 22px; height: 22px; }
    .photo-preview img { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; display: block; }
    .photo-preview img[hidden] { display: none; }
    .photo-input-wrap { min-width: 0; flex: 1; }
    .photo-input { display: block; width: 100%; font-family: var(--font); font-size: 11px; color: var(--sub); }
    .photo-input::file-selector-button { margin-right: 8px; padding: 6px 10px; border: 1px solid var(--border); border-radius: 6px; background: var(--panel); color: var(--muted); font-family: var(--font); font-size: 11px; font-weight: 600; cursor: pointer; transition: color 0.15s, border-color 0.15s; }
    .photo-input::file-selector-button:hover { color: var(--text); border-color: var(--border2); }
    .photo-hint { font-size: 10px; color: var(--sub); margin-top: 4px; }

    /* ===== RESPONSIVE ===== */
    .td-name, .td-email { overflow-wrap: anywhere; }
    @media (max-width: 1100px) { .stats-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
    @media (max-width: 1024px) {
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
    @media (max-width: 860px) {
      .members-table { min-width: 0; }
      .members-table thead { display: none; }
      .members-table, .members-table tbody { display: block; width: 100%; }
      .table-wrap { overflow: visible; padding: 10px 0; }
      .members-table tr.member-row { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 9px 14px; padding: 12px; margin-bottom: 9px; background: var(--card); border: 1px solid var(--border); border-radius: 9px; }
      .members-table tr.member-row:last-child { margin-bottom: 0; }
      .members-table tr.member-row td { padding: 0; border: 0; background: transparent !important; min-width: 0; font-size: 11.5px; }
      .members-table tr.member-row td::before { content: attr(data-label); display: block; margin-bottom: 2px; font-size: 8.5px; font-weight: 700; letter-spacing: 0.06em; text-transform: uppercase; color: var(--sub); }
      .members-table td.col-member { grid-column: 1 / -1; margin-bottom: 2px; }
      .members-table td.col-member::before { display: none; }
      .members-table td.col-joined { grid-column: 1 / -1; display: flex; align-items: center; justify-content: space-between; gap: 10px; padding-top: 2px !important; }
      .members-table td.col-joined::before { margin-bottom: 0; }
      .members-table td.col-actions { grid-column: 1 / -1; padding-top: 7px !important; border-top: 1px solid var(--border) !important; }
      .members-table td.col-actions::before { display: none; }
      .members-table .btn-action { width: 100%; height: 34px; }
      .members-table tr.member-row.is-inside { border-color: var(--accent-border); box-shadow: inset 3px 0 0 var(--accent); }
      .members-table tr.member-row.is-inside td:first-child { box-shadow: none; }
      .members-table tr.empty-row { display: block; border: 1px dashed var(--border); border-radius: 9px; background: var(--card); }
      .members-table td.members-empty { display: block; width: 100%; padding: 22px 12px !important; text-align: center; }
      .members-table td.members-empty::before { display: none; }
    }
    @media (max-width: 768px) {
      .banner-title { font-size: 21px; }
      .page-header-inner { gap: 12px; }
    }
    @media (max-width: 700px) {
      .page-header-inner { flex-wrap: wrap; }
      .banner-right { width: 100%; }
      .header-chip { min-width: 0; display: flex; align-items: center; justify-content: space-between; gap: 10px; padding: 7px 11px; text-align: left; }
      .header-stat-lbl { margin-top: 0; }
    }
    @media (max-width: 640px) {
      .search-form { width: 100%; }
      .search-field { flex: 1 1 100%; max-width: none; }
      .btn-filter { flex: 1; }
      .btn-reset { flex: 0 0 auto; }
    }
    @media (max-width: 600px) {
      .stats-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; margin-bottom: 12px; }
      .scard { padding: 12px; gap: 9px; }
      .scard-icon { width: 34px; height: 34px; font-size: 15px; border-radius: 8px; }
      .scard-val { font-size: 20px; }
      .scard-lbl { font-size: 10.5px; }
      .scard-note { font-size: 9.5px; }
      .section-head { padding: 10px 13px; }
      .tabs { padding: 9px 13px; }
      .section-body { padding: 0 13px; }
      .table-foot { padding: 9px 13px; }
      .banner-sub { font-size: 11.5px; }
    }
    @media (max-width: 520px) {
      .overlay { align-items: flex-end; padding: 0; }
      .modal { width: 100%; max-width: none; max-height: 88dvh; border-radius: 16px 16px 0 0; border-bottom: none; padding: 20px 18px max(20px, env(safe-area-inset-bottom)); }
    }
    @media (max-width: 480px) {
      .tabs { flex-wrap: wrap; overflow: visible; }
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
      .stats-grid { grid-template-columns: 1fr; }
    }
      .alert-success { background: #e7f4f5; border: 1px solid #2e7d6e; color: #1b5e4d; padding: 10px 12px; border-radius: 6px; font-size: 12px; margin-bottom: 16px; }
    .form-field { margin-bottom: 12px; }
    .form-field label { display: block; font-size: 9.5px; font-weight: 700; letter-spacing: 0.05em; text-transform: uppercase; color: var(--sub); margin-bottom: 5px; }
    .form-input { width: 100%; padding: 8px 10px; border: 1px solid var(--border); border-radius: 6px; background: var(--panel); color: var(--text); font-family: var(--font); font-size: 12px; box-sizing: border-box; }
    .btn-primary { display: inline-flex; align-items: center; justify-content: center; gap: 6px; min-height: 40px; padding: 9px 18px; background: var(--accent); border: 1px solid var(--accent); border-radius: 8px; color: #fff; font-family: var(--font); font-size: 12px; font-weight: 700; cursor: pointer; transition: filter 0.15s; }
    .btn-primary:hover { filter: brightness(0.92); }
</style>
</head>
<body>

<!-- SIDEBAR DRAWER -->
<aside class="sidebar" id="sidebar">
  <a href="admin.php" class="side-brand">
    <div class="side-logo">FX</div>
    <div class="side-brand-text">FitX <span>Admin</span></div>
  </a>
  <nav class="side-nav">
    <div class="side-group-label">Main</div>
    <a href="admin.php" class="side-link"><span class="side-ico" aria-hidden="true">⊞</span> Dashboard</a>

    <div class="side-group-label">Membership &amp; Sales</div>
    <a href="all_members.php" class="side-link active"><span class="side-ico" aria-hidden="true">👥</span> Members</a>
    <a href="payments.php" class="side-link"><span class="side-ico" aria-hidden="true">💳</span> Payments</a>

    <div class="side-group-label">Access &amp; Hardware</div>
    <a href="admin_access_codes.php" class="side-link"><span class="side-ico" aria-hidden="true">🔑</span> Access Codes</a>
    <a href="admin_enroll_rfid.php" class="side-link"><span class="side-ico" aria-hidden="true">🏷️</span> Enroll RFID</a>
    <a href="admin_checkin.php" class="side-link"><span class="side-ico" aria-hidden="true">🚪</span> Check-In Kiosk</a>

    <div class="side-group-label">System</div>
    <a href="analytics.php" class="side-link"><span class="side-ico" aria-hidden="true">📊</span> Analytics</a>
    <a href="settings.php" class="side-link"><span class="side-ico" aria-hidden="true">⚙️</span> Settings</a>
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

<!-- PAGE HEADER (solid, no banner image) -->
<div class="page-header">
  <div class="page-header-inner">
    <div class="page-header-copy">
      <div class="banner-eyebrow">Admin — Membership</div>
      <h1 class="banner-title">Members</h1>
      <div class="banner-sub"><?= count($members) ?> result<?= count($members) !== 1 ? 's' : '' ?> shown</div>
    </div>
    <div class="banner-right">
      <div class="header-chip">
        <div class="header-stat-val"><?= $total_active ?></div>
        <div class="header-stat-lbl">Active memberships</div>
      </div>
    </div>
  </div>
</div>

<div class="wrapper">
  <?php if (isset($_GET['deleted'])): ?><div class="alert-red">✓ Member removed.</div><?php endif; ?>
  <?php if (isset($_SESSION['members_flash'])): ?>
    <?php $flash = $_SESSION['members_flash']; unset($_SESSION['members_flash']); ?>
    <div class="alert-<?= $flash['type'] === 'success' ? 'success' : 'red' ?>"><?= htmlspecialchars($flash['text']) ?></div>
  <?php endif; ?>

  <!-- Walk-in member creation -->
  <div class="section">
    <div class="section-head">
      <div class="head-left">
        <span class="section-title">Walk-in Member</span>
      </div>
    </div>
    <div class="section-body">
      <form method="POST" action="all_members.php" class="create-form" enctype="multipart/form-data" aria-label="Create walk-in member">
        <input type="hidden" name="create_member" value="1"/>
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>"/>
        <div class="form-field">
          <label for="wm-full-name">Full Name</label>
          <input class="form-input" id="wm-full-name" name="full_name" maxlength="100" required>
        </div>
        <div class="form-field">
          <label for="wm-email">Email</label>
          <input class="form-input" id="wm-email" name="email" type="email" maxlength="150" required>
        </div>
        <div class="form-field">
          <label for="wm-password">Password</label>
          <input class="form-input" id="wm-password" name="password" type="password" minlength="8" required>
        </div>
        <div class="form-field">
          <label for="wm-rfid">RFID UID</label>
          <input class="form-input" id="wm-rfid" name="rfid_card_id" maxlength="50" autocomplete="off" placeholder="Scan or type card UID">
        </div>
        <div class="form-field photo-field">
          <label for="wm-photo">Profile Photo <span class="optional">(optional)</span></label>
          <div class="photo-picker">
            <div class="photo-preview" id="wmPhotoPreview" aria-hidden="true">
              <svg id="wmPhotoPlaceholder" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 7h3l2-3h6l2 3h3a1 1 0 0 1 1 1v11a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V8a1 1 0 0 1 1-1z"></path><circle cx="12" cy="13" r="4"></circle></svg>
              <img id="wmPhotoImg" alt="" hidden>
            </div>
            <div class="photo-input-wrap">
              <input class="photo-input" type="file" id="wm-photo" name="profile_photo" accept="image/jpeg,image/png,image/webp">
              <div class="photo-hint">JPG, PNG or WebP · up to 5 MB</div>
            </div>
          </div>
        </div>
        <button type="submit" class="btn-primary">Create Member</button>
        <a href="all_members.php" class="btn-cancel">Cancel</a>
      </form>
    </div>
  </div>
<!-- Stats -->
  <div class="stats-grid" data-live="members-stats">
    <div class="scard">
      <div class="scard-icon ic-blue">👥</div>
      <div class="scard-copy">
        <div class="scard-val"><?= $total_members ?></div>
        <div class="scard-lbl">Total Members</div>
        <div class="scard-note">All registered</div>
      </div>
    </div>
    <div class="scard">
      <div class="scard-icon ic-green">✅</div>
      <div class="scard-copy">
        <div class="scard-val"><?= $total_active ?></div>
        <div class="scard-lbl">Active Members</div>
        <div class="scard-note"><?= $total_expired ?> expired or unpaid</div>
      </div>
    </div>
    <div class="scard">
      <div class="scard-icon ic-amber">⏰</div>
      <div class="scard-copy">
        <div class="scard-val"><?= $total_expiring ?></div>
        <div class="scard-lbl">Expiring Soon</div>
        <div class="scard-note">Within 7 days</div>
      </div>
    </div>
    <div class="scard">
      <div class="scard-icon ic-green">🟢</div>
      <div class="scard-copy">
        <div class="scard-val"><?= $total_inside ?></div>
        <div class="scard-lbl">Inside Now</div>
        <div class="scard-note">Currently in the gym</div>
      </div>
    </div>
  </div>

  <div class="section">
    <div class="section-head">
      <div class="head-left">
        <span class="section-title">Member List</span>
        <span class="section-meta" data-live="members-meta"><?= count($members) ?> shown</span>
      </div>
      <form method="GET" action="all_members.php" class="search-form" role="search">
        <input type="hidden" name="status" value="<?= htmlspecialchars($filter) ?>"/>
        <div class="search-field">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"></circle><path d="m20 20-3.5-3.5"></path></svg>
          <input type="text" name="search" class="search-input" placeholder="Search name or email..." value="<?= htmlspecialchars($search) ?>" aria-label="Search members"/>
        </div>
        <button type="submit" class="btn-filter">Search</button>
        <a href="all_members.php" class="btn-reset">Reset</a>
      </form>
    </div>

    <div class="tabs" data-live="members-tabs">
      <?= tab_link('all',      'All',           $total_members,  $filter, $search) ?>
      <?= tab_link('active',   'Active',        $total_active,   $filter, $search) ?>
      <?= tab_link('expiring', 'Expiring Soon', $total_expiring, $filter, $search) ?>
      <?= tab_link('expired',  'Expired',       $total_expired,  $filter, $search) ?>
      <?= tab_link('inside',   'Inside Now',    $total_inside,   $filter, $search) ?>
    </div>

    <div class="section-body">
      <div class="table-wrap">
        <table class="members-table">
          <thead>
            <tr><th>Member</th><th>Membership</th><th>Expires</th><th>Last Visit</th><th>Visits (Month)</th><th>Joined</th><th class="th-actions">Actions</th></tr>
          </thead>
          <tbody data-live="members-rows">
            <?php if (empty($members)): ?>
              <tr class="empty-row"><td colspan="7" class="members-empty">No members found.</td></tr>
            <?php else: foreach ($members as $m):
              $now = time();
              $exp = $m['expires_at'] ? strtotime($m['expires_at']) : null;
              $inside = (int)$m['inside_now'] > 0;
              if ($exp === null) {
                  $state = 'none';     $label = 'No payment';
                  $exp_main = '—';     $exp_sub = ''; $exp_cls = '';
              } elseif ($exp >= $now) {
                  $days = (int)ceil(($exp - $now) / 86400);
                  $state = $days <= 7 ? 'expiring' : 'active';
                  $label = $days <= 7 ? 'Expiring soon' : 'Active';
                  $exp_main = date('M j, Y', $exp);
                  $exp_sub  = $days . ' day' . ($days === 1 ? '' : 's') . ' left';
                  $exp_cls  = $days <= 7 ? 'warn' : '';
              } else {
                  $ago = (int)floor(($now - $exp) / 86400);
                  $state = 'expired';  $label = 'Expired';
                  $exp_main = date('M j, Y', $exp);
                  $exp_sub  = $ago < 1 ? 'Expired today' : 'Expired ' . $ago . ' day' . ($ago === 1 ? '' : 's') . ' ago';
                  $exp_cls  = 'bad';
              }
              $photoUrl   = member_photo_url($m['photo_url'] ?? '');
              $initials   = member_initials($m['full_name']);
              $rfidUid    = trim((string)($m['rfid_card_id'] ?? ''));
              $lastVisit  = $m['last_visit'] ? date('M j, Y, g:i A', strtotime($m['last_visit'])) : 'No visits yet';
              $joinedText = date('M j, Y', strtotime($m['created_at']));
            ?>
            <tr class="member-row<?= $inside ? ' is-inside' : '' ?>"
                tabindex="0"
                aria-label="Open profile for <?= htmlspecialchars($m['full_name'], ENT_QUOTES) ?>"
                data-id="<?= (int)$m['id'] ?>"
                data-name="<?= htmlspecialchars($m['full_name'], ENT_QUOTES) ?>"
                data-email="<?= htmlspecialchars($m['email'], ENT_QUOTES) ?>"
                data-photo="<?= htmlspecialchars($photoUrl, ENT_QUOTES) ?>"
                data-initials="<?= htmlspecialchars($initials, ENT_QUOTES) ?>"
                data-status="<?= htmlspecialchars($label, ENT_QUOTES) ?>"
                data-state="<?= htmlspecialchars($state, ENT_QUOTES) ?>"
                data-expires="<?= htmlspecialchars($exp_main, ENT_QUOTES) ?>"
                data-expires-sub="<?= htmlspecialchars($exp_sub, ENT_QUOTES) ?>"
                data-last-visit="<?= htmlspecialchars($inside ? 'Inside now' : $lastVisit, ENT_QUOTES) ?>"
                data-visits="<?= (int)$m['visits_month'] ?>"
                data-joined="<?= htmlspecialchars($joinedText, ENT_QUOTES) ?>"
                data-rfid="<?= htmlspecialchars($rfidUid, ENT_QUOTES) ?>"
                data-inside="<?= $inside ? '1' : '0' ?>">
              <td class="col-member">
                <div class="member-cell">
                  <div class="avatar<?= $inside ? ' in' : '' ?>">
                    <?php if ($photoUrl !== ''): ?>
                      <img class="avatar-img" src="<?= htmlspecialchars($photoUrl) ?>" alt="" loading="lazy" onerror="this.style.display='none';this.nextElementSibling.hidden=false;">
                      <span class="avatar-initials" hidden><?= htmlspecialchars($initials) ?></span>
                    <?php else: ?>
                      <span class="avatar-initials"><?= htmlspecialchars($initials) ?></span>
                    <?php endif; ?>
                  </div>
                  <div class="member-copy">
                    <div class="td-name"><?= htmlspecialchars($m['full_name']) ?></div>
                    <div class="td-email"><?= htmlspecialchars($m['email']) ?></div>
                  </div>
                </div>
              </td>
              <td class="col-membership" data-label="Membership">
                <span class="pill <?= $state ?>"><?= $label ?></span>
              </td>
              <td class="col-expires" data-label="Expires">
                <div class="td-main"><?= $exp_main ?></div>
                <?php if ($exp_sub): ?><div class="td-sub <?= $exp_cls ?>"><?= $exp_sub ?></div><?php endif; ?>
              </td>
              <td class="col-visit" data-label="Last Visit">
                <?php if ($inside): ?>
                  <span class="pill inside"><span class="dot"></span>Inside now</span>
                <?php elseif ($m['last_visit']): ?>
                  <div class="td-main"><?= time_ago($m['last_visit']) ?></div>
                  <div class="td-sub"><?= date('M j, g:i A', strtotime($m['last_visit'])) ?></div>
                <?php else: ?>
                  <span class="td-muted">Never</span>
                <?php endif; ?>
              </td>
              <td class="col-count" data-label="Visits (Month)"><span class="visit-count"><?= (int)$m['visits_month'] ?></span></td>
              <td class="col-joined" data-label="Joined"><span class="joined-date"><?= date('M j, Y', strtotime($m['created_at'])) ?></span></td>
              <td class="col-actions">
                <button type="button" class="btn-action"
                        data-id="<?= (int)$m['id'] ?>"
                        data-name="<?= htmlspecialchars($m['full_name'], ENT_QUOTES) ?>"
                        aria-label="Remove <?= htmlspecialchars($m['full_name'], ENT_QUOTES) ?>"
                        onclick="openDelete(this)">
                  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 6h18"></path><path d="M8 6V4h8v2"></path><path d="M19 6l-1 14H6L5 6"></path><path d="M10 11v5M14 11v5"></path></svg>
                  Remove
                </button>
              </td>
            </tr>
            <?php endforeach; endif; ?>
          </tbody>
        </table>
      </div>
    </div>
    <div class="table-foot">
      <span><strong><?= count($members) ?></strong> member<?= count($members) !== 1 ? 's' : '' ?> listed</span>
      <span><?= $total_members ?> registered total</span>
    </div>
  </div>
</div>

</div><!-- /.main -->

<!-- REMOVE MODAL -->
<div class="overlay" id="delete-modal" role="dialog" aria-modal="true" aria-labelledby="delete-title">
  <div class="modal">
    <button type="button" class="modal-close" onclick="closeModals()" aria-label="Close dialog">&times;</button>
    <div class="modal-tag">Danger</div>
    <h3 class="modal-title" id="delete-title">Remove Member</h3>
    <p class="sub">This permanently deletes <strong id="delete-name"></strong> and their records.</p>
    <form method="POST" action="all_members.php">
      <input type="hidden" name="delete_member" value="1"/>
      <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>"/>
      <input type="hidden" name="user_id" id="delete-member-id"/>
      <div class="modal-btns">
        <button type="submit" class="btn-danger">Yes, Remove</button>
        <button type="button" class="btn-cancel" onclick="closeModals()">Cancel</button>
      </div>
    </form>
  </div>
</div>

<!-- MEMBER PROFILE MODAL -->
<div class="overlay" id="profile-modal" role="dialog" aria-modal="true" aria-labelledby="profile-name">
  <div class="modal profile-modal">
    <button type="button" class="modal-close" onclick="closeProfile()" aria-label="Close profile">&times;</button>
    <div id="profile-view">
      <div class="profile-head">
        <div class="profile-avatar">
          <img class="avatar-img" id="profile-photo" alt="" hidden>
          <span class="avatar-initials" id="profile-initials">?</span>
        </div>
        <div class="profile-head-copy">
          <div class="profile-name" id="profile-name">Member</div>
          <div class="profile-email" id="profile-email"></div>
          <div class="profile-badges">
            <span class="pill" id="profile-status">—</span>
            <span class="pill inside" id="profile-inside" hidden>Inside now</span>
          </div>
        </div>
      </div>
      <div class="profile-body">
        <div class="profile-grid">
          <div class="profile-item">
            <div class="profile-label">Membership Expires</div>
            <div class="profile-value" id="profile-expires">—</div>
            <div class="profile-sub" id="profile-expires-sub"></div>
          </div>
          <div class="profile-item">
            <div class="profile-label">Last Visit</div>
            <div class="profile-value" id="profile-last-visit">—</div>
          </div>
          <div class="profile-item">
            <div class="profile-label">Visits This Month</div>
            <div class="profile-value" id="profile-visits">0</div>
          </div>
          <div class="profile-item">
            <div class="profile-label">Joined</div>
            <div class="profile-value" id="profile-joined">—</div>
          </div>
          <div class="profile-item">
            <div class="profile-label">RFID Card</div>
            <div class="profile-value mono" id="profile-rfid">Not linked</div>
          </div>
        </div>
        <div class="profile-actions">
          <button type="button" class="btn-primary" id="profile-edit-open" onclick="showProfileEdit()">Edit Profile</button>
          <button type="button" class="btn-cancel" onclick="closeProfile()">Close</button>
        </div>
      </div>
    </div>
    <form class="profile-edit" id="profile-edit-form" method="POST" action="all_members.php" enctype="multipart/form-data" hidden>
      <input type="hidden" name="update_member" value="1"/>
      <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>"/>
      <input type="hidden" name="user_id" id="profile-edit-id"/>
      <div class="profile-head">
        <div class="profile-head-copy">
          <div class="modal-tag">Edit Member</div>
          <div class="profile-name">Edit Profile</div>
          <div class="profile-email">Update the member's details or photo.</div>
        </div>
      </div>
      <div class="profile-body">
        <div class="form-field">
          <label for="profile-edit-name">Full Name</label>
          <input class="form-input" id="profile-edit-name" name="full_name" maxlength="100" required>
        </div>
        <div class="form-field">
          <label for="profile-edit-email">Email</label>
          <input class="form-input" id="profile-edit-email" name="email" type="email" maxlength="150" required>
        </div>
        <div class="form-field photo-field">
          <label for="profile-edit-photo">Profile Photo <span class="optional">(leave blank to keep current)</span></label>
          <div class="photo-picker">
            <div class="photo-preview" id="pePhotoPreview" aria-hidden="true">
              <svg id="pePhotoPlaceholder" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 7h3l2-3h6l2 3h3a1 1 0 0 1 1 1v11a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V8a1 1 0 0 1 1-1z"></path><circle cx="12" cy="13" r="4"></circle></svg>
              <img id="pePhotoImg" alt="" hidden>
            </div>
            <div class="photo-input-wrap">
              <input class="photo-input" type="file" id="profile-edit-photo" name="profile_photo" accept="image/jpeg,image/png,image/webp">
              <div class="photo-hint">JPG, PNG or WebP · up to 5 MB</div>
            </div>
          </div>
        </div>
        <div class="modal-btns">
          <button type="submit" class="btn-primary">Save Changes</button>
          <button type="button" class="btn-cancel" onclick="cancelProfileEdit(true)">Cancel</button>
        </div>
      </div>
    </form>
  </div>
</div>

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

// Remove-member confirmation modal.
var deleteModal = document.getElementById('delete-modal');
var deleteTrigger = null;
function openDelete(btn) {
  if (!deleteModal) return;
  deleteTrigger = btn;
  document.getElementById('delete-name').textContent = btn.dataset.name;
  document.getElementById('delete-member-id').value = btn.dataset.id;
  deleteModal.classList.add('open');
  document.body.classList.add('modal-open');
  var cancel = deleteModal.querySelector('.btn-cancel');
  if (cancel) cancel.focus();
}
function closeModals() {
  if (!deleteModal) return;
  deleteModal.classList.remove('open');
  document.body.classList.remove('modal-open');
  if (deleteTrigger) { try { deleteTrigger.focus(); } catch (e) {} deleteTrigger = null; }
}
if (deleteModal) {
  deleteModal.addEventListener('click', function (e) { if (e.target === this) closeModals(); });
}
document.addEventListener('keydown', function (e) {
  if (e.key === 'Escape' && deleteModal && deleteModal.classList.contains('open')) closeModals();
});

// Walk-in profile photo preview.
(function () {
  var input = document.getElementById('wm-photo');
  var img = document.getElementById('wmPhotoImg');
  var ph = document.getElementById('wmPhotoPlaceholder');
  if (!input || !img || !ph) return;
  var objectUrl = null;
  function clear() {
    if (objectUrl) { URL.revokeObjectURL(objectUrl); objectUrl = null; }
    img.hidden = true;
    img.removeAttribute('src');
    ph.style.display = '';
  }
  input.addEventListener('change', function () {
    var file = input.files && input.files[0];
    if (!file || !/^image\/(jpeg|png|webp)$/i.test(file.type)) { clear(); return; }
    if (objectUrl) URL.revokeObjectURL(objectUrl);
    objectUrl = URL.createObjectURL(file);
    img.onload = function () { img.hidden = false; ph.style.display = 'none'; };
    img.onerror = function () { clear(); };
    img.src = objectUrl;
    img.alt = 'Selected profile photo preview';
  });
})();

// Member profile modal (row click / Enter / Space) with inline edit mode.
var profileModal = document.getElementById('profile-modal');
var profileTrigger = null;
var profileEditCurrentPhoto = '';
var peInput = document.getElementById('profile-edit-photo');
var peImg = document.getElementById('pePhotoImg');
var pePh = document.getElementById('pePhotoPlaceholder');
var peObjectUrl = null;

function clearEditObjectUrl() {
  if (peObjectUrl) { URL.revokeObjectURL(peObjectUrl); peObjectUrl = null; }
}
function setEditPhoto(src) {
  if (!peImg || !pePh) return;
  if (src) {
    peImg.onerror = function () { peImg.hidden = true; pePh.style.display = ''; };
    peImg.onload = function () { peImg.hidden = false; pePh.style.display = 'none'; };
    peImg.src = src;
    peImg.hidden = false;
    peImg.alt = 'Profile photo preview';
  } else {
    peImg.onload = null;
    peImg.onerror = null;
    peImg.hidden = true;
    peImg.removeAttribute('src');
    pePh.style.display = '';
  }
}
function resetEditPhoto() {
  clearEditObjectUrl();
  if (peInput) peInput.value = '';
  setEditPhoto(profileEditCurrentPhoto);
}
function showProfileEdit() {
  var view = document.getElementById('profile-view');
  var form = document.getElementById('profile-edit-form');
  if (!view || !form) return;
  view.hidden = true;
  form.hidden = false;
  var name = document.getElementById('profile-edit-name');
  if (name) { name.focus(); name.select(); }
}
function cancelProfileEdit(focusButton) {
  var view = document.getElementById('profile-view');
  var form = document.getElementById('profile-edit-form');
  if (form) form.hidden = true;
  if (view) view.hidden = false;
  resetEditPhoto();
  if (focusButton) {
    var openBtn = document.getElementById('profile-edit-open');
    if (openBtn) openBtn.focus();
  }
}
if (peInput) {
  peInput.addEventListener('change', function () {
    var file = peInput.files && peInput.files[0];
    if (!file || !/^image\/(jpeg|png|webp)$/i.test(file.type)) { resetEditPhoto(); return; }
    clearEditObjectUrl();
    peObjectUrl = URL.createObjectURL(file);
    setEditPhoto(peObjectUrl);
  });
}
function openMemberProfile(row) {
  if (!profileModal || !row) return;
  profileTrigger = row;
  var d = row.dataset;
  document.getElementById('profile-name').textContent = d.name || 'Member';
  document.getElementById('profile-email').textContent = d.email || '';
  document.getElementById('profile-initials').textContent = d.initials || '?';
  var photo = document.getElementById('profile-photo');
  var initials = document.getElementById('profile-initials');
  if (d.photo) {
    photo.hidden = false;
    initials.hidden = true;
    photo.onerror = function () { photo.hidden = true; initials.hidden = false; };
    photo.src = d.photo;
    photo.alt = 'Profile photo of ' + (d.name || 'member');
  } else {
    photo.hidden = true;
    photo.removeAttribute('src');
    initials.hidden = false;
  }
  var status = document.getElementById('profile-status');
  status.textContent = d.status || '—';
  status.className = 'pill ' + (d.state || 'none');
  document.getElementById('profile-inside').hidden = d.inside !== '1';
  document.getElementById('profile-expires').textContent = d.expires || '—';
  document.getElementById('profile-expires-sub').textContent = d.expiresSub || '';
  document.getElementById('profile-last-visit').textContent = d.lastVisit || '—';
  document.getElementById('profile-visits').textContent = d.visits || '0';
  document.getElementById('profile-joined').textContent = d.joined || '—';
  var rfid = document.getElementById('profile-rfid');
  if (d.rfid) {
    rfid.textContent = d.rfid;
    rfid.className = 'profile-value mono is-linked';
  } else {
    rfid.textContent = 'Not linked';
    rfid.className = 'profile-value mono muted';
  }
  document.getElementById('profile-edit-id').value = d.id || '';
  document.getElementById('profile-edit-name').value = d.name || '';
  document.getElementById('profile-edit-email').value = d.email || '';
  profileEditCurrentPhoto = d.photo || '';
  cancelProfileEdit(false);
  profileModal.classList.add('open');
  document.body.classList.add('modal-open');
  var close = profileModal.querySelector('.modal-close');
  if (close) close.focus();
}
function closeProfile() {
  if (!profileModal) return;
  cancelProfileEdit(false);
  profileModal.classList.remove('open');
  document.body.classList.remove('modal-open');
  if (profileTrigger) { try { profileTrigger.focus(); } catch (e) {} profileTrigger = null; }
}
if (profileModal) {
  profileModal.addEventListener('click', function (e) { if (e.target === this) closeProfile(); });
  var memberTable = document.querySelector('.members-table');
  if (memberTable) {
    memberTable.addEventListener('click', function (e) {
      if (e.target.closest('.col-actions, button, a, form, input, label')) return;
      var row = e.target.closest('tr.member-row');
      if (row) openMemberProfile(row);
    });
    memberTable.addEventListener('keydown', function (e) {
      if (e.key !== 'Enter' && e.key !== ' ' && e.key !== 'Spacebar') return;
      if (e.target.closest('.col-actions, button, a, form, input, label')) return;
      var row = e.target.closest('tr.member-row');
      if (row && e.target === row) { e.preventDefault(); openMemberProfile(row); }
    });
  }
}
document.addEventListener('keydown', function (e) {
  if (e.key === 'Escape' && profileModal && profileModal.classList.contains('open')) closeProfile();
});
</script>
</body>
</html>
