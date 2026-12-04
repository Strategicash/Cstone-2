<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/guard.php';
staff_require_access('reports');
$admin_name = $_SESSION['full_name'] ?? 'Admin';
$can_members = staff_can_access('members');
$can_payments = staff_can_access('payments');
$can_checkins = staff_can_access('checkins');
$can_settings = staff_can_access('settings');

// ---- Prepared-query helpers ------------------------------------------------
function analytics_bind($stmt, $types, $params) {
    if ($types === '' || !$params) {
        return true;
    }
    $params = array_values($params);
    if (strlen($types) !== count($params)) {
        return false;
    }
    $refs = [];
    foreach ($params as $i => $value) {
        $refs[$i] = &$params[$i];
    }
    return $stmt->bind_param($types, ...$refs);
}

function analytics_fetch_rows($stmt) {
    if (method_exists($stmt, 'get_result')) {
        $result = @$stmt->get_result();
        if ($result instanceof mysqli_result) {
            return $result->fetch_all(MYSQLI_ASSOC);
        }
    }
    $rows = [];
    $meta = @$stmt->result_metadata();
    if (!$meta) {
        return $rows;
    }
    $columns = [];
    while ($field = $meta->fetch_field()) {
        $columns[] = $field->name;
    }
    $meta->free();
    if (!$columns) {
        return $rows;
    }
    $values = [];
    foreach ($columns as $name) {
        $values[$name] = null;
    }
    $refs = [];
    foreach ($columns as $name) {
        $refs[] = &$values[$name];
    }
    try {
        $bind = new ReflectionMethod($stmt, 'bind_result');
        $bind->invokeArgs($stmt, $refs);
    } catch (Throwable $e) {
        return $rows;
    }
    while ($stmt->fetch()) {
        $rows[] = $values;
    }
    return $rows;
}

function analytics_rows($conn, $sql, $types = '', $params = []) {
    try {
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            error_log('analytics.php prepare failed: ' . $conn->error);
            return [];
        }
        if (!analytics_bind($stmt, $types, $params)) {
            error_log('analytics.php bind_param failed: ' . $stmt->error);
            $stmt->close();
            return [];
        }
        if (!$stmt->execute()) {
            error_log('analytics.php execute failed: ' . $stmt->error);
            $stmt->close();
            return [];
        }
        $rows = analytics_fetch_rows($stmt);
        $stmt->close();
        return $rows;
    } catch (Throwable $e) {
        error_log('analytics.php query failed: ' . $e->getMessage());
        return [];
    }
}

function analytics_value($conn, $sql, $types = '', $params = [], $default = 0) {
    $rows = analytics_rows($conn, $sql, $types, $params);
    if (!$rows) {
        return $default;
    }
    $value = reset($rows[0]);
    return $value === null ? $default : $value;
}

// ---- Date ranges -----------------------------------------------------------
$now = new DateTimeImmutable('now');
$today = $now->setTime(0, 0, 0);
$tomorrow = $today->modify('+1 day');
$yesterday = $today->modify('-1 day');
$week_start = $today->modify('-' . ((int)$today->format('N') - 1) . ' days');
$next_week = $week_start->modify('+7 days');
$month_start = $today->modify('first day of this month');
$next_month = $month_start->modify('+1 month');
$prev_month_start = $month_start->modify('-1 month');
$chart_start = $month_start->modify('-5 months');

$sql_start = $chart_start->format('Y-m-d H:i:s');
$sql_end = $next_month->format('Y-m-d H:i:s');

// ---- Core metrics ----------------------------------------------------------
$total_members = (int)analytics_value($conn, "SELECT COUNT(*) AS c FROM users WHERE role = 'member'");
$new_members_month = (int)analytics_value($conn, "SELECT COUNT(*) AS c FROM users WHERE role = 'member' AND created_at >= ? AND created_at < ?", 'ss', [$month_start->format('Y-m-d H:i:s'), $sql_end]);
$new_members_last = (int)analytics_value($conn, "SELECT COUNT(*) AS c FROM users WHERE role = 'member' AND created_at >= ? AND created_at < ?", 'ss', [$prev_month_start->format('Y-m-d H:i:s'), $month_start->format('Y-m-d H:i:s')]);
$revenue_month = (float)analytics_value($conn, "SELECT COALESCE(SUM(amount), 0) AS t FROM payments WHERE status = 'paid' AND paid_at >= ? AND paid_at < ?", 'ss', [$month_start->format('Y-m-d H:i:s'), $sql_end]);
$revenue_last = (float)analytics_value($conn, "SELECT COALESCE(SUM(amount), 0) AS t FROM payments WHERE status = 'paid' AND paid_at >= ? AND paid_at < ?", 'ss', [$prev_month_start->format('Y-m-d H:i:s'), $month_start->format('Y-m-d H:i:s')]);
$revenue_total = (float)analytics_value($conn, "SELECT COALESCE(SUM(amount), 0) AS t FROM payments WHERE status = 'paid'");
$pending_payments = (int)analytics_value($conn, "SELECT COUNT(*) AS c FROM payments WHERE status = 'pending'");
$workouts_month = (int)analytics_value($conn, "SELECT COUNT(*) AS c FROM workout_logs WHERE logged_at >= ? AND logged_at < ?", 'ss', [$month_start->format('Y-m-d H:i:s'), $sql_end]);

// ---- Monthly chart series (new members + workouts) ------------------------
$reg_raw = analytics_rows($conn, "SELECT DATE_FORMAT(created_at, '%Y-%m') AS mk, COUNT(*) AS c FROM users WHERE role = 'member' AND created_at >= ? AND created_at < ? GROUP BY mk ORDER BY mk ASC", 'ss', [$sql_start, $sql_end]);
$reg_data = [];
for ($i = 5; $i >= 0; $i--) {
    $m = $month_start->modify("-$i months");
    $reg_data[$m->format('Y-m')] = ['n' => $m->format('M'), 'c' => 0];
}
foreach ($reg_raw as $row) {
    if (isset($reg_data[$row['mk']])) {
        $reg_data[$row['mk']]['c'] = (int)$row['c'];
    }
}

$wk_raw = analytics_rows($conn, "SELECT DATE_FORMAT(logged_at, '%Y-%m') AS mk, COUNT(*) AS c FROM workout_logs WHERE logged_at >= ? AND logged_at < ? GROUP BY mk ORDER BY mk ASC", 'ss', [$sql_start, $sql_end]);
$wk_data = [];
for ($i = 5; $i >= 0; $i--) {
    $m = $month_start->modify("-$i months");
    $wk_data[$m->format('Y-m')] = ['n' => $m->format('M'), 'c' => 0];
}
foreach ($wk_raw as $row) {
    if (isset($wk_data[$row['mk']])) {
        $wk_data[$row['mk']]['c'] = (int)$row['c'];
    }
}

$top_members = analytics_rows($conn, "SELECT u.full_name, COUNT(w.id) AS wc FROM users u JOIN workout_logs w ON w.user_id = u.id WHERE u.role = 'member' GROUP BY u.id, u.full_name ORDER BY wc DESC LIMIT 5");
$top_exercises = analytics_rows($conn, "SELECT exercise, COUNT(*) AS c FROM workout_logs GROUP BY exercise ORDER BY c DESC LIMIT 6");

$rev_diff = $revenue_month - $revenue_last;
$rev_diff_pct = $revenue_last > 0 ? (int)round(($rev_diff / $revenue_last) * 100) : 0;
$mem_diff = $new_members_month - $new_members_last;
$avg_workouts = $total_members > 0 ? round($workouts_month / $total_members, 1) : 0;

$new_this_month = analytics_rows($conn, "SELECT full_name, email, created_at FROM users WHERE role = 'member' AND created_at >= ? AND created_at < ? ORDER BY created_at DESC", 'ss', [$month_start->format('Y-m-d H:i:s'), $sql_end]);

// ---- Revenue periods: daily / weekly / monthly ----------------------------
$period_config = [
    'daily' => [
        'series_start' => $today->modify('-13 days'),
        'series_end' => $tomorrow,
        'buckets' => 14,
        'card_label' => 'Revenue Today',
        'period_label' => 'Today',
        'range_label' => $today->format('M j, Y'),
        'series_label' => 'Last 14 days · ' . $today->modify('-13 days')->format('M j') . ' – ' . $today->format('M j, Y'),
        'prev_label' => 'vs yesterday',
        'total_label' => 'Today Total',
        'unit' => 'day',
        'unit_plural' => 'days',
    ],
    'weekly' => [
        'series_start' => $week_start->modify('-7 weeks'),
        'series_end' => $next_week,
        'buckets' => 8,
        'card_label' => 'Revenue This Week',
        'period_label' => 'This Week',
        'range_label' => $week_start->format('M j') . ' – ' . $week_start->modify('+6 days')->format('M j, Y'),
        'series_label' => 'Last 8 weeks · ' . $week_start->modify('-7 weeks')->format('M j') . ' – ' . $week_start->modify('+6 days')->format('M j, Y'),
        'prev_label' => 'vs last week',
        'total_label' => 'This Week Total',
        'unit' => 'week',
        'unit_plural' => 'weeks',
    ],
    'monthly' => [
        'series_start' => $month_start->modify('-5 months'),
        'series_end' => $next_month,
        'buckets' => 6,
        'card_label' => 'Revenue This Month',
        'period_label' => 'This Month',
        'range_label' => $month_start->format('F Y'),
        'series_label' => 'Last 6 months · ' . $month_start->modify('-5 months')->format('F Y') . ' – ' . $month_start->format('F Y'),
        'prev_label' => 'vs last month',
        'total_label' => 'This Month Total',
        'unit' => 'month',
        'unit_plural' => 'months',
    ],
];

$period_sql = [
    'daily' => "SELECT DATE(paid_at) AS bucket, SUM(amount) AS total, COUNT(*) AS tx
                FROM payments
                WHERE status = 'paid' AND paid_at >= ? AND paid_at < ?
                GROUP BY DATE(paid_at) ORDER BY bucket ASC",
    'weekly' => "SELECT DATE_FORMAT(DATE_SUB(paid_at, INTERVAL WEEKDAY(paid_at) DAY), '%Y-%m-%d') AS bucket,
                        SUM(amount) AS total, COUNT(*) AS tx
                 FROM payments
                 WHERE status = 'paid' AND paid_at >= ? AND paid_at < ?
                 GROUP BY bucket ORDER BY bucket ASC",
    'monthly' => "SELECT DATE_FORMAT(paid_at, '%Y-%m') AS bucket, SUM(amount) AS total, COUNT(*) AS tx
                  FROM payments
                  WHERE status = 'paid' AND paid_at >= ? AND paid_at < ?
                  GROUP BY bucket ORDER BY bucket ASC",
];

$rev_series = [];
$rev_breakdown = [];
foreach ($period_config as $period_key => $period) {
    $raw = analytics_rows(
        $conn,
        $period_sql[$period_key],
        'ss',
        [$period['series_start']->format('Y-m-d H:i:s'), $period['series_end']->format('Y-m-d H:i:s')]
    );
    $bucket_map = [];
    foreach ($raw as $row) {
        $bucket_map[(string)$row['bucket']] = ['total' => (float)$row['total'], 'tx' => (int)$row['tx']];
    }

    $labels = [];
    $values = [];
    $full_labels = [];
    $rows_out = [];
    for ($i = $period['buckets'] - 1; $i >= 0; $i--) {
        if ($period_key === 'daily') {
            $bucket = $today->modify("-$i days");
            $bucket_key = $bucket->format('Y-m-d');
            $label = $bucket->format('M j');
            $full = $bucket->format('M j, Y');
            $row_label = $full;
        } elseif ($period_key === 'weekly') {
            $bucket = $week_start->modify("-$i weeks");
            $bucket_key = $bucket->format('Y-m-d');
            $label = $bucket->format('M j');
            $full = $bucket->format('M j') . ' – ' . $bucket->modify('+6 days')->format('M j, Y');
            $row_label = $full;
        } else {
            $bucket = $month_start->modify("-$i months");
            $bucket_key = $bucket->format('Y-m');
            $label = $bucket->format('M');
            $full = $bucket->format('F Y');
            $row_label = $full;
        }
        $total = isset($bucket_map[$bucket_key]) ? (float)$bucket_map[$bucket_key]['total'] : 0.0;
        $tx = isset($bucket_map[$bucket_key]) ? (int)$bucket_map[$bucket_key]['tx'] : 0;
        $labels[] = $label;
        $values[] = $total;
        $full_labels[] = $full;
        if ($period_key === 'daily') {
            $bucket_end = $bucket_key;
        } elseif ($period_key === 'weekly') {
            $bucket_end = $bucket->modify('+6 days')->format('Y-m-d');
        } else {
            $bucket_end = $bucket->modify('last day of this month')->format('Y-m-d');
        }
        $rows_out[] = [
            'date' => $period_key === 'monthly' ? $bucket->format('Y-m-01') : $bucket_key,
            'date_end' => $bucket_end,
            'label' => $row_label,
            'tx' => $tx,
            'total' => $total,
        ];
    }

    if ($period_key === 'daily') {
        $current_key = $today->format('Y-m-d');
        $previous_key = $yesterday->format('Y-m-d');
    } elseif ($period_key === 'weekly') {
        $current_key = $week_start->format('Y-m-d');
        $previous_key = $week_start->modify('-7 days')->format('Y-m-d');
    } else {
        $current_key = $month_start->format('Y-m');
        $previous_key = $month_start->modify('-1 month')->format('Y-m');
    }
    $current = isset($bucket_map[$current_key]) ? (float)$bucket_map[$current_key]['total'] : 0.0;
    $previous = isset($bucket_map[$previous_key]) ? (float)$bucket_map[$previous_key]['total'] : 0.0;
    $current_tx = isset($bucket_map[$current_key]) ? (int)$bucket_map[$current_key]['tx'] : 0;
    $diff_pct = $previous > 0 ? (int)round((($current - $previous) / $previous) * 100) : 0;

    $rev_series[$period_key] = [
        'labels' => $labels,
        'values' => $values,
        'full_labels' => $full_labels,
        'meta' => $period['series_label'],
        'range' => $period['range_label'],
        'period_label' => $period['period_label'],
        'card_label' => $period['card_label'],
        'prev_label' => $period['prev_label'],
        'total_label' => $period['total_label'],
        'unit' => $period['unit'],
        'unit_plural' => $period['unit_plural'],
        'current' => $current,
        'previous' => $previous,
        'current_tx' => $current_tx,
        'diff_pct' => $diff_pct,
    ];
    $rev_breakdown[$period_key] = $rows_out;
}

$rev_series_json = json_encode($rev_series, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$rev_monthly = $rev_series['monthly'];

$daily_date_param = isset($_GET['daily_date']) && is_string($_GET['daily_date']) ? trim($_GET['daily_date']) : '';
$daily_date = $today;
if ($daily_date_param !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $daily_date_param)) {
    $parsed_daily = DateTimeImmutable::createFromFormat('!Y-m-d', $daily_date_param);
    if ($parsed_daily instanceof DateTimeImmutable && $parsed_daily->format('Y-m-d') === $daily_date_param) {
        $daily_date = $parsed_daily;
    }
}
$daily_start = $daily_date->setTime(0, 0, 0);
$daily_end = $daily_start->modify('+1 day');
$daily_payments = analytics_rows(
    $conn,
    "SELECT p.id, p.description, p.amount, p.reference_number, p.paid_at,
            u.full_name, u.email
     FROM payments p
     JOIN users u ON u.id = p.user_id
     WHERE p.status = 'paid' AND p.paid_at >= ? AND p.paid_at < ?
     ORDER BY p.paid_at ASC",
    'ss',
    [$daily_start->format('Y-m-d H:i:s'), $daily_end->format('Y-m-d H:i:s')]
);
$daily_total = 0.0;
foreach ($daily_payments as $daily_payment) {
    $daily_total += (float)$daily_payment['amount'];
}
$daily_count = count($daily_payments);
$daily_dates = analytics_rows(
    $conn,
    "SELECT DATE(paid_at) AS d, COUNT(*) AS tx, SUM(amount) AS total
     FROM payments
     WHERE status = 'paid' AND paid_at IS NOT NULL
     GROUP BY DATE(paid_at)
     ORDER BY d DESC
     LIMIT 14"
);
$daily_selected_key = $daily_date->format('Y-m-d');
$daily_date_keys = [];
foreach ($daily_dates as $daily_date_row) {
    $daily_date_keys[] = (string)$daily_date_row['d'];
}
if ($daily_count > 0 && !in_array($daily_selected_key, $daily_date_keys, true)) {
    array_unshift($daily_dates, [
        'd' => $daily_selected_key,
        'tx' => $daily_count,
        'total' => $daily_total,
    ]);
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
  <title>FitX Admin — Analytics</title>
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
      --amber: #D97706;
      --amber-soft: rgba(217, 119, 6, 0.12);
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
    [hidden] { display: none !important; }

    /* ===== SIDEBAR ===== */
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
    .nav-toggle:focus-visible, .theme-switch:focus-visible, .side-link:focus-visible, .side-logout:focus-visible, .btn-ghost:focus-visible, .btn-reset:focus-visible, .seg-btn:focus-visible, .date-field input:focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; }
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
    .header-chip { min-width: 158px; padding: 8px 13px; text-align: right; background: var(--accent-soft); border: 1px solid var(--accent-border); border-radius: 9px; }
    .banner-rev-val { font-size: 21px; font-weight: 800; letter-spacing: -0.45px; line-height: 1.1; color: var(--accent); }
    .banner-rev-lbl { font-size: 9px; font-weight: 600; letter-spacing: 0.06em; text-transform: uppercase; color: var(--sub); margin-top: 2px; }

    /* ===== CONTENT ===== */
    .wrapper { width: 100%; max-width: 1360px; margin: 0 auto; padding: 18px 24px 26px; flex: 1; }

    /* ===== CONTROLS ===== */
    .controls { display: flex; align-items: center; flex-wrap: wrap; gap: 10px; background: var(--card); border: 1px solid var(--border); border-radius: 10px; padding: 10px 14px; margin-bottom: 14px; box-shadow: var(--shadow-sm); }
    .control-group { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; min-width: 0; }
    .control-label { font-size: 9px; font-weight: 700; letter-spacing: 0.09em; text-transform: uppercase; color: var(--sub); }
    .seg { display: inline-flex; align-items: center; gap: 2px; padding: 2px; background: var(--panel); border: 1px solid var(--border); border-radius: 8px; }
    .seg-btn { height: 28px; padding: 0 11px; border: 0; border-radius: 6px; background: transparent; color: var(--muted); font-family: var(--font); font-size: 11px; font-weight: 600; cursor: pointer; white-space: nowrap; transition: background 0.15s, color 0.15s, box-shadow 0.15s; -webkit-tap-highlight-color: transparent; }
    .seg-btn:hover { background: var(--card); color: var(--text); }
    .seg-btn.on { background: var(--accent); color: #fff; font-weight: 700; box-shadow: 0 3px 8px rgba(255, 87, 34, 0.22); }
    .controls-spacer { flex: 1; }
    .controls-actions { display: flex; align-items: center; gap: 8px; flex-shrink: 0; }
    .btn-ghost { display: inline-flex; align-items: center; justify-content: center; gap: 5px; height: 32px; padding: 0 11px; border: 1px solid var(--border); border-radius: 7px; background: var(--card); color: var(--muted); font-family: var(--font); font-size: 10.5px; font-weight: 700; cursor: pointer; white-space: nowrap; transition: color 0.15s, border-color 0.15s, background 0.15s, box-shadow 0.15s; }
    .btn-ghost svg { width: 13px; height: 13px; flex-shrink: 0; }
    .btn-ghost:hover { color: var(--accent); border-color: var(--accent-border); background: var(--accent-soft); box-shadow: 0 4px 12px rgba(255, 87, 34, 0.12); }
    .btn-reset { display: inline-flex; align-items: center; justify-content: center; height: 34px; padding: 0 12px; background: transparent; border: 1px solid var(--border); border-radius: 7px; color: var(--sub); font-family: var(--font); font-size: 11.5px; font-weight: 600; cursor: pointer; white-space: nowrap; transition: color 0.15s, border-color 0.15s, background 0.15s; }
    .btn-reset:hover { color: var(--text); border-color: var(--border2); background: var(--panel); }
    .btn-reset-sm { height: 30px; font-size: 10.5px; }

    /* ===== STATS ===== */
    .stats-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px; margin-bottom: 16px; }
    .scard { background: var(--card); border: 1px solid var(--border); border-radius: 10px; padding: 14px 16px; display: flex; align-items: center; gap: 12px; min-width: 0; box-shadow: var(--shadow-sm); transition: border-color 0.15s, background 0.2s, transform 0.15s; }
    .scard:hover { border-color: var(--border2); transform: translateY(-1px); }
    .scard-icon { width: 40px; height: 40px; border-radius: 9px; display: flex; align-items: center; justify-content: center; font-size: 18px; flex-shrink: 0; }
    .scard-icon.ic-blue { background: var(--blue-soft); }
    .scard-icon.ic-green { background: var(--green-soft); }
    .scard-icon.ic-amber { background: var(--amber-soft); }
    .scard-icon.ic-red { background: var(--red-soft); }
    .scard-copy { min-width: 0; }
    .scard-val { font-size: 23px; font-weight: 800; letter-spacing: -0.6px; line-height: 1.05; color: var(--accent); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .scard-val.money { font-size: 21px; }
    .scard-lbl { font-size: 11.5px; color: var(--muted); margin-top: 2px; font-weight: 600; }
    .scard-note { font-size: 10px; color: var(--sub); margin-top: 1px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .scard-note.up { color: var(--green); font-weight: 600; }
    .scard-note.dn { color: var(--red); font-weight: 600; }

    /* ===== CHARTS ===== */
    .charts-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12px; margin-bottom: 12px; }
    .section { background: var(--card); border: 1px solid var(--border); border-radius: 10px; overflow: hidden; min-width: 0; box-shadow: var(--shadow-sm); transition: border-color 0.15s, background 0.2s; }
    .section:hover { border-color: var(--border2); }
    .section-head { padding: 11px 16px; border-bottom: 1px solid var(--border); display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px; background: var(--panel); }
    .head-left { display: flex; align-items: center; gap: 8px; min-width: 0; flex-wrap: wrap; }
    .section-title { font-size: 12.5px; font-weight: 700; letter-spacing: 0.1px; }
    .section-meta { display: inline-flex; align-items: center; padding: 2px 8px; border: 1px solid var(--border); border-radius: 999px; background: var(--card); font-size: 9.5px; font-weight: 600; color: var(--sub); white-space: nowrap; }
    .section-body { padding: 12px 16px; min-width: 0; }
    .section-body.table-body { padding: 0 16px; }
    .section-empty { padding: 24px 16px; text-align: center; font-size: 12px; color: var(--sub); }

    .chart-card { display: flex; flex-direction: column; }
    .chart-wrap { position: relative; height: 260px; min-height: 260px; }
    .chart-wrap canvas { display: block; }
    .chart-fallback { display: flex; align-items: center; justify-content: center; height: 100%; padding: 16px; text-align: center; font-size: 11.5px; line-height: 1.6; color: var(--sub); }
    .chart-legend { display: flex; align-items: center; gap: 6px; margin-top: 10px; font-size: 10px; font-weight: 600; color: var(--sub); }
    .legend-dot { width: 14px; height: 3px; border-radius: 999px; background: var(--accent); flex-shrink: 0; }
    .chart-legend .legend-hint { margin-left: auto; font-size: 9.5px; font-weight: 500; color: var(--sub); opacity: 0.85; }

    /* ===== LAYOUT / SECTIONS ===== */
    .two-col { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); align-items: start; gap: 12px; margin-bottom: 12px; }
    .stack { display: flex; flex-direction: column; gap: 12px; min-width: 0; }

    /* ===== KPI ===== */
    .kpi-row { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 8px; }
    .kpi-card { background: var(--panel); border: 1px solid var(--border); border-radius: 9px; padding: 13px 10px; text-align: center; min-width: 0; }
    .kpi-icon { font-size: 16px; line-height: 1; margin-bottom: 6px; }
    .kpi-val { font-size: 21px; font-weight: 800; letter-spacing: -0.4px; line-height: 1.1; color: var(--accent); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .kpi-val.good { color: var(--green); }
    .kpi-val.bad { color: var(--red); }
    .kpi-lbl { font-size: 9px; font-weight: 700; letter-spacing: 0.05em; text-transform: uppercase; color: var(--sub); margin-top: 4px; }

    /* ===== TABLES ===== */
    .table-wrap { overflow-x: auto; -webkit-overflow-scrolling: touch; }
    .data-table { width: 100%; border-collapse: collapse; }
    .data-table thead th { text-align: left; padding: 10px 0 8px; font-size: 9.5px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.08em; color: var(--sub); border-bottom: 1px solid var(--border); white-space: nowrap; }
    .data-table thead th.num, .data-table td.num { text-align: right; }
    .data-table tbody td { padding: 9px 0; font-size: 12px; border-bottom: 1px solid var(--border); color: var(--muted); vertical-align: middle; }
    .data-table tbody tr:last-child td { border-bottom: none; }
    .data-table tbody tr:hover td { background: var(--panel); }
    .data-table tbody tr.total-row:hover td { background: var(--panel); }
    .data-table tbody tr.total-row td { border-top: 1px solid var(--border); border-bottom: none; font-weight: 700; color: var(--text); background: var(--panel); }
    .td-name { font-weight: 600; font-size: 12.5px; color: var(--text); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .td-email { font-size: 10.5px; color: var(--sub); margin-top: 1px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .td-month { font-weight: 600; color: var(--text); white-space: nowrap; }
    .amount { font-weight: 700; color: var(--accent); white-space: nowrap; }
    .rank-badge { display: inline-flex; align-items: center; justify-content: center; width: 20px; height: 20px; border-radius: 6px; background: var(--accent-soft); color: var(--accent); font-size: 10px; font-weight: 800; border: 1px solid var(--accent-border); }
    .count-pill { display: inline-flex; align-items: center; justify-content: center; min-width: 28px; padding: 3px 7px; border-radius: 999px; background: var(--accent-soft); color: var(--accent); border: 1px solid var(--accent-border); font-size: 10.5px; font-weight: 700; }
    .date-pill { display: inline-flex; align-items: center; padding: 3px 8px; border-radius: 999px; background: var(--panel); border: 1px solid var(--border); color: var(--sub); font-size: 10px; font-weight: 600; white-space: nowrap; }
    .empty-row td, .range-empty td { text-align: center; color: var(--sub); font-size: 11.5px; padding: 18px 0; }

    /* ===== PROGRESS ===== */
    .prog-row { margin-bottom: 11px; }
    .prog-row:last-child { margin-bottom: 0; }
    .prog-top { display: flex; align-items: baseline; justify-content: space-between; gap: 10px; margin-bottom: 5px; min-width: 0; }
    .prog-name { font-size: 11.5px; font-weight: 600; color: var(--text); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .prog-count { font-size: 10px; font-weight: 600; color: var(--sub); white-space: nowrap; }
    .prog-bar { height: 6px; background: var(--border); border-radius: 3px; overflow: hidden; }
    .prog-fill { height: 100%; border-radius: 3px; background: linear-gradient(90deg, var(--accent), #FF8A65); transition: width 0.3s ease; }

    /* ===== FILTER BAR ===== */
    .filter-bar { display: flex; align-items: center; flex-wrap: wrap; gap: 8px; padding: 10px 16px; border-bottom: 1px solid var(--border); background: var(--card); }
    .filter-label { font-size: 9px; font-weight: 700; letter-spacing: 0.09em; text-transform: uppercase; color: var(--sub); }
    .date-field { display: flex; align-items: center; gap: 6px; height: 30px; padding: 0 9px; background: var(--card); border: 1px solid var(--border); border-radius: 7px; color: var(--sub); font-size: 9px; font-weight: 700; letter-spacing: 0.04em; text-transform: uppercase; min-width: 0; transition: border-color 0.15s, box-shadow 0.15s; }
    .date-field:focus-within { border-color: var(--accent-border); box-shadow: 0 0 0 3px var(--accent-soft); }
    .date-field input[type="date"] { width: 112px; min-width: 0; border: 0; background: transparent; color: var(--text); font-family: var(--font); font-size: 10.5px; font-weight: 600; outline: none; cursor: pointer; }
    .date-field input[type="date"]::-webkit-calendar-picker-indicator { opacity: 0.55; cursor: pointer; }
    html[data-theme="dark"] .date-field input[type="date"]::-webkit-calendar-picker-indicator { filter: invert(1); opacity: 0.6; }
    .filter-count { margin-left: auto; font-size: 10px; font-weight: 600; color: var(--sub); white-space: nowrap; }

    .daily-toolbar { display: flex; align-items: center; flex-wrap: wrap; gap: 8px; padding: 10px 16px; border-bottom: 1px solid var(--border); background: var(--card); }
    .daily-toolbar form { display: flex; align-items: center; flex-wrap: wrap; gap: 8px; margin: 0; }
    .daily-toolbar .filter-count { margin-left: auto; }
    .daily-quick { display: flex; align-items: center; gap: 6px; flex-wrap: wrap; }
    .daily-pill { display: inline-flex; align-items: center; gap: 4px; padding: 4px 9px; border-radius: 999px; border: 1px solid var(--border); background: var(--card); color: var(--muted); font-family: var(--font); font-size: 10px; font-weight: 700; line-height: 1.2; cursor: pointer; text-decoration: none; white-space: nowrap; transition: color 0.15s, border-color 0.15s, background 0.15s; }
    .daily-pill:hover { color: var(--accent); border-color: var(--accent-border); background: var(--accent-soft); }
    .daily-pill.on { color: #fff; background: var(--accent); border-color: var(--accent); }
    .daily-pill .n { font-weight: 600; opacity: 0.8; }
    .daily-summary { display: flex; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap; padding: 10px 16px; border-bottom: 1px solid var(--border); background: var(--panel); }
    .daily-summary-main { display: flex; align-items: baseline; gap: 8px; flex-wrap: wrap; min-width: 0; }
    .daily-summary-label { font-size: 9px; font-weight: 700; letter-spacing: 0.08em; text-transform: uppercase; color: var(--sub); }
    .daily-summary-total { font-size: 20px; font-weight: 800; letter-spacing: -0.5px; line-height: 1.1; color: var(--accent); }
    .daily-summary-count { font-size: 10.5px; font-weight: 600; color: var(--sub); }
    .daily-table .td-ref { font-size: 10.5px; color: var(--muted); white-space: nowrap; }
    .daily-table .td-time { font-size: 10.5px; color: var(--sub); white-space: nowrap; }
    .daily-table .td-plan { font-size: 11px; color: var(--muted); max-width: 220px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .daily-export[disabled] { opacity: 0.5; cursor: not-allowed; }

    /* ===== RESPONSIVE ===== */
    @media (max-width: 1100px) {
      .charts-grid { grid-template-columns: 1fr; }
    }
    @media (max-width: 1024px) {
      .stats-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
      .topbar { z-index: 210; }
      .sidebar { top: calc(var(--top-h) + env(safe-area-inset-top)); width: min(272px, 86vw); z-index: 200; padding-bottom: env(safe-area-inset-bottom); box-shadow: 16px 0 40px rgba(15, 23, 42, 0.18); }
      body.nav-open .sidebar { transform: translateX(0); }
      body.nav-open { overflow: hidden; }
      .backdrop { top: calc(var(--top-h) + env(safe-area-inset-top)); z-index: 190; }
      .backdrop.show { opacity: 1; pointer-events: auto; }
      .main { margin-left: 0 !important; }
      .wrapper { padding: 15px max(14px, env(safe-area-inset-right)) max(24px, env(safe-area-inset-bottom)) max(14px, env(safe-area-inset-left)); }
      .page-header-inner { padding: 15px max(16px, env(safe-area-inset-right)) 15px max(16px, env(safe-area-inset-left)); }
      .side-link { min-height: 42px; padding: 10px 11px; }
      .side-logout { padding: 10px; }
      .nav-toggle { width: 38px; height: 38px; }
    }
    @media (max-width: 900px) {
      .two-col { grid-template-columns: 1fr; }
    }
    @media (max-width: 767px) {
      .stats-grid { grid-template-columns: 1fr; gap: 10px; margin-bottom: 12px; }
      .scard { padding: 12px 14px; }
      .banner-title { font-size: 21px; }
      .kpi-row { grid-template-columns: 1fr; }
      .kpi-card { display: flex; align-items: center; justify-content: space-between; gap: 10px; text-align: left; padding: 11px 13px; }
      .kpi-icon { margin-bottom: 0; }
      .kpi-val { margin-left: auto; }
      .kpi-lbl { margin-top: 0; }
    }
    @media (max-width: 700px) {
      .page-header-inner { flex-wrap: wrap; }
      .banner-right { width: 100%; }
      .header-chip { min-width: 0; display: flex; align-items: center; justify-content: space-between; gap: 10px; padding: 7px 11px; text-align: left; }
      .banner-rev-lbl { margin-top: 0; }
    }
    @media (max-width: 600px) {
      .controls { padding: 10px 12px; }
      .controls-spacer { display: none; }
      .controls-actions { width: 100%; }
      .controls-actions .btn-ghost { flex: 1; }
      .section-head { padding: 10px 13px; }
      .section-body { padding: 11px 13px; }
      .section-body.table-body { padding: 0 13px; }
      .filter-bar { padding: 9px 13px; }
      .filter-count { margin-left: 0; width: 100%; }
      .chart-wrap { height: 240px; min-height: 240px; }
      .chart-legend { font-size: 9.5px; }
      .chart-legend .legend-hint { display: none; }
      .date-field { flex: 1 1 auto; }
      .date-field input[type="date"] { width: 100%; }
      .daily-toolbar { padding: 9px 13px; }
      .daily-toolbar form { width: 100%; }
      .daily-toolbar .date-field { flex: 1; }
      .daily-toolbar .filter-count { margin-left: 0; width: 100%; }
      .daily-quick { width: 100%; }
      .daily-pill { flex: 1; justify-content: center; }
      .daily-summary { padding: 9px 13px; }
      .daily-summary-total { font-size: 18px; }
    }
    @media (max-width: 400px) {
      .topbar { padding-left: 12px; padding-right: 12px; gap: 8px; }
      .topbar-brand-text { font-size: 12.5px; }
      .theme-switch { padding: 0 6px; gap: 4px; }
      .theme-track { width: 30px; height: 16px; }
      .theme-knob { width: 12px; height: 12px; }
      html[data-theme="dark"] .theme-knob { transform: translateX(14px); }
      .seg-btn { padding: 0 8px; font-size: 10.5px; }
    }

    /* ===== PRINT ===== */
    @media print {
      .sidebar, .backdrop, .topbar, .controls, .filter-bar, .daily-toolbar, .daily-quick, .btn-ghost, .btn-reset, .chart-legend { display: none !important; }
      body { background: #fff !important; color: #000 !important; }
      .main { margin-left: 0 !important; }
      .page-header { border-bottom: 1px solid #ddd; }
      .page-header-inner, .wrapper { max-width: none !important; padding: 0 0 12px !important; }
      .section, .scard { box-shadow: none !important; break-inside: avoid; }
      .charts-grid, .two-col { grid-template-columns: 1fr !important; }
    }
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

    <div class="side-group-label">System</div>
    <a href="analytics.php" class="side-link active" aria-current="page"><span class="side-ico" aria-hidden="true">📊</span> Analytics</a>
    <?php if ($can_settings): ?>
    <a href="settings.php" class="side-link"><span class="side-ico" aria-hidden="true">⚙️</span> Settings</a>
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
      <div class="banner-eyebrow">Admin — Insights</div>
      <h1 class="banner-title">Analytics</h1>
      <div class="banner-sub">System overview — <?= date('F Y') ?></div>
    </div>
    <div class="banner-right">
      <div class="header-chip">
        <div class="banner-rev-val" id="periodRevenueVal">₱<?= number_format($rev_monthly['current'], 0) ?></div>
        <div class="banner-rev-lbl" id="periodRevenueLbl"><?= htmlspecialchars($rev_monthly['card_label'], ENT_QUOTES, 'UTF-8') ?></div>
      </div>
    </div>
  </div>
</div>

<div class="wrapper">

  <!-- CONTROLS -->
  <div class="controls" aria-label="Analytics controls">
    <div class="control-group">
      <span class="control-label">Revenue period</span>
      <div class="seg" role="group" aria-label="Revenue period">
        <button type="button" class="seg-btn" data-revenue-period="daily" aria-pressed="false">Daily</button>
        <button type="button" class="seg-btn" data-revenue-period="weekly" aria-pressed="false">Weekly</button>
        <button type="button" class="seg-btn on" data-revenue-period="monthly" aria-pressed="true">Monthly</button>
      </div>
    </div>
    <div class="control-group">
      <span class="control-label">Chart range</span>
      <div class="seg" role="group" aria-label="Chart range for New Members and Workouts Logged" title="Applies to New Members and Workouts Logged charts">
        <button type="button" class="seg-btn on" data-range="6" aria-pressed="true">6 Months</button>
        <button type="button" class="seg-btn" data-range="3" aria-pressed="false">3 Months</button>
        <button type="button" class="seg-btn" data-range="1" aria-pressed="false">This Month</button>
      </div>
    </div>
    <div class="controls-spacer"></div>
    <div class="controls-actions">
      <button type="button" class="btn-ghost" id="exportCsv" aria-label="Export analytics summary to CSV">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><path d="M7 10l5 5 5-5"></path><path d="M12 15V3"></path></svg>
        Export CSV
      </button>
    </div>
  </div>

  <!-- STATS -->
  <div class="stats-grid">
    <div class="scard" data-live="analytics-members">
      <div class="scard-icon ic-blue">👥</div>
      <div class="scard-copy">
        <div class="scard-val"><?= $total_members ?></div>
        <div class="scard-lbl">Total Members</div>
        <div class="scard-note <?= $mem_diff>=0?'up':'dn' ?>"><?= $mem_diff>=0?'↑':'↓' ?> <?= abs($mem_diff) ?> vs last month</div>
      </div>
    </div>
    <div class="scard">
      <div class="scard-icon ic-green">💰</div>
      <div class="scard-copy">
        <div class="scard-val money" id="revenueCardVal">₱<?= number_format($rev_monthly['current'], 0) ?></div>
        <div class="scard-lbl" id="revenueCardLbl"><?= htmlspecialchars($rev_monthly['card_label'], ENT_QUOTES, 'UTF-8') ?></div>
        <div class="scard-note <?= $rev_monthly['diff_pct']>=0?'up':'dn' ?>" id="revenueCardNote"><?= $rev_monthly['diff_pct']>=0?'↑':'↓' ?> <?= abs($rev_monthly['diff_pct']) ?>% <?= htmlspecialchars($rev_monthly['prev_label'], ENT_QUOTES, 'UTF-8') ?> · <?= htmlspecialchars($rev_monthly['range'], ENT_QUOTES, 'UTF-8') ?></div>
      </div>
    </div>
    <div class="scard" data-live="analytics-workouts">
      <div class="scard-icon ic-amber">🏋️</div>
      <div class="scard-copy">
        <div class="scard-val"><?= $workouts_month ?></div>
        <div class="scard-lbl">Workouts This Month</div>
        <div class="scard-note">All members combined</div>
      </div>
    </div>
    <div class="scard" data-live="analytics-revenue-total">
      <div class="scard-icon ic-red">💳</div>
      <div class="scard-copy">
        <div class="scard-val money">₱<?= number_format($revenue_total,0) ?></div>
        <div class="scard-lbl">Total Revenue</div>
        <div class="scard-note">All time verified</div>
      </div>
    </div>
  </div>

  <!-- CHARTS -->
  <div class="charts-grid">
    <div class="section chart-card">
      <div class="section-head">
        <div class="head-left">
          <span class="section-title">New Members</span>
          <span class="section-meta chart-range-label">Last 6 months</span>
        </div>
      </div>
      <div class="section-body">
        <div class="chart-wrap">
          <canvas id="chartReg" class="chart-canvas" role="img" aria-label="Line chart of new members over the selected months"
            data-labels="<?= htmlspecialchars(json_encode(array_column($reg_data, 'n')), ENT_QUOTES) ?>"
            data-values="<?= htmlspecialchars(json_encode(array_column($reg_data, 'c')), ENT_QUOTES) ?>">New members line chart.</canvas>
        </div>
        <div class="chart-legend"><span class="legend-dot"></span> Monthly registrations <span class="legend-hint">Hover or tap for details</span></div>
      </div>
    </div>

    <div class="section chart-card" data-series="<?= htmlspecialchars($rev_series_json, ENT_QUOTES, 'UTF-8') ?>">
      <div class="section-head">
        <div class="head-left">
          <span class="section-title">Revenue</span>
          <span class="section-meta" id="revChartMeta"><?= htmlspecialchars($rev_monthly['meta'], ENT_QUOTES, 'UTF-8') ?></span>
        </div>
      </div>
      <div class="section-body">
        <div class="chart-wrap">
          <canvas id="chartRev" class="chart-canvas" role="img" aria-label="Line chart of verified revenue for the selected period"
            data-labels="<?= htmlspecialchars(json_encode($rev_monthly['labels']), ENT_QUOTES, 'UTF-8') ?>"
            data-values="<?= htmlspecialchars(json_encode($rev_monthly['values']), ENT_QUOTES, 'UTF-8') ?>">Verified revenue line chart.</canvas>
        </div>
        <div class="chart-legend"><span class="legend-dot"></span> Verified revenue <span class="legend-hint">Daily, weekly or monthly</span></div>
      </div>
    </div>

    <div class="section chart-card">
      <div class="section-head">
        <div class="head-left">
          <span class="section-title">Workouts Logged</span>
          <span class="section-meta chart-range-label">Last 6 months</span>
        </div>
      </div>
      <div class="section-body">
        <div class="chart-wrap">
          <canvas id="chartWk" class="chart-canvas" role="img" aria-label="Line chart of workouts logged over the selected months"
            data-labels="<?= htmlspecialchars(json_encode(array_column($wk_data, 'n')), ENT_QUOTES) ?>"
            data-values="<?= htmlspecialchars(json_encode(array_column($wk_data, 'c')), ENT_QUOTES) ?>">Workouts logged line chart.</canvas>
        </div>
        <div class="chart-legend"><span class="legend-dot"></span> Workouts logged <span class="legend-hint">Hover or tap for details</span></div>
      </div>
    </div>
  </div>

  <!-- QUICK STATS + ACTIVITY -->
  <div class="two-col">
    <div class="section">
      <div class="section-head">
        <div class="head-left">
          <span class="section-title">Quick Stats</span>
          <span class="section-meta">This month</span>
        </div>
      </div>
      <div class="section-body">
        <div class="kpi-row" data-live="analytics-kpis">
          <div class="kpi-card">
            <div class="kpi-icon">⏳</div>
            <div class="kpi-val"><?= $pending_payments ?></div>
            <div class="kpi-lbl">Pending Payments</div>
          </div>
          <div class="kpi-card">
            <div class="kpi-icon">📊</div>
            <div class="kpi-val"><?= $avg_workouts ?></div>
            <div class="kpi-lbl">Avg Workouts / Member</div>
          </div>
          <div class="kpi-card">
            <div class="kpi-icon"><?= $rev_diff_pct>=0?'📈':'📉' ?></div>
            <div class="kpi-val <?= $rev_diff_pct>=0?'good':'bad' ?>"><?= $rev_diff_pct>=0?'+':'' ?><?= $rev_diff_pct ?>%</div>
            <div class="kpi-lbl">Revenue Growth</div>
          </div>
        </div>
      </div>
    </div>

    <div class="stack">
      <div class="section">
        <div class="section-head">
          <div class="head-left">
            <span class="section-title">Most Active Members</span>
            <span class="section-meta">By total workouts</span>
          </div>
        </div>
        <?php if(empty($top_members)): ?><div class="section-empty">No workout data yet.</div>
        <?php else: ?>
        <div class="section-body table-body">
          <div class="table-wrap">
            <table class="data-table">
              <thead><tr><th>#</th><th>Member</th><th class="num">Workouts</th></tr></thead>
              <tbody data-live="analytics-top-members">
                <?php foreach($top_members as $i=>$m): ?>
                <tr>
                  <td><span class="rank-badge"><?= $i+1 ?></span></td>
                  <td><div class="td-name"><?= htmlspecialchars($m['full_name']) ?></div></td>
                  <td class="num"><span class="count-pill"><?= $m['wc'] ?></span></td>
                </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
        <?php endif; ?>
      </div>

      <div class="section">
        <div class="section-head">
          <div class="head-left">
            <span class="section-title">Top Exercises</span>
            <span class="section-meta">Most logged gym-wide</span>
          </div>
        </div>
        <?php if(empty($top_exercises)): ?><div class="section-empty">No exercise data yet.</div>
        <?php else: $ex_max=$top_exercises[0]['c']; ?>
        <div class="section-body">
          <?php foreach($top_exercises as $ex): ?>
          <div class="prog-row">
            <div class="prog-top">
              <span class="prog-name"><?= htmlspecialchars($ex['exercise']) ?></span>
              <span class="prog-count"><?= $ex['c'] ?> times</span>
            </div>
            <div class="prog-bar"><div class="prog-fill" style="width:<?= $ex_max>0?round(($ex['c']/$ex_max)*100):4 ?>%"></div></div>
          </div>
          <?php endforeach; ?>
        </div>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <!-- NEW MEMBERS + REVENUE SUMMARY -->
  <div class="two-col">
    <div class="section">
      <div class="section-head">
        <div class="head-left">
          <span class="section-title">New Members This Month</span>
          <span class="section-meta"><?= date('F Y') ?></span>
        </div>
      </div>
      <?php if(empty($new_this_month)): ?><div class="section-empty">No new members this month.</div>
      <?php else: ?>
      <div class="section-body table-body">
        <div class="table-wrap">
          <table class="data-table">
            <thead><tr><th>Member</th><th class="num">Joined</th></tr></thead>
            <tbody data-live="analytics-new-members">
              <?php foreach($new_this_month as $m): ?>
              <tr>
                <td>
                  <div class="td-name"><?= htmlspecialchars($m['full_name']) ?></div>
                  <div class="td-email"><?= htmlspecialchars($m['email']) ?></div>
                </td>
                <td class="num"><span class="date-pill"><?= date('M j',strtotime($m['created_at'])) ?></span></td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
      <?php endif; ?>
    </div>

    <div class="section">
      <div class="section-head">
        <div class="head-left">
          <span class="section-title">Revenue Summary</span>
          <span class="section-meta" id="revPeriodMeta"><?= htmlspecialchars($rev_monthly['meta'], ENT_QUOTES, 'UTF-8') ?></span>
        </div>
      </div>
      <div class="filter-bar">
        <span class="filter-label">Custom range</span>
        <label class="date-field"><span>From</span><input type="date" id="revFrom" aria-label="Revenue summary from date"/></label>
        <label class="date-field"><span>To</span><input type="date" id="revTo" aria-label="Revenue summary to date"/></label>
        <button type="button" class="btn-reset btn-reset-sm" id="revReset">Reset</button>
        <span class="filter-count" id="revVisibleCount"><?= count($rev_breakdown['monthly']) ?> months</span>
      </div>
      <div class="section-body table-body">
        <div class="table-wrap">
          <table class="data-table">
            <thead><tr><th>Period</th><th class="num">Transactions</th><th class="num">Revenue</th></tr></thead>
            <tbody>
              <?php foreach ($rev_breakdown as $period_key => $period_rows): ?>
                <?php foreach ($period_rows as $rs): ?>
                <tr class="rev-row" data-period="<?= htmlspecialchars($period_key, ENT_QUOTES) ?>" data-date="<?= htmlspecialchars($rs['date'], ENT_QUOTES) ?>" data-date-end="<?= htmlspecialchars($rs['date_end'], ENT_QUOTES) ?>"<?= $period_key === 'monthly' ? '' : ' hidden' ?>>
                  <td class="td-month"><?= htmlspecialchars($rs['label']) ?></td>
                  <td class="num"><?= (int)$rs['tx'] ?></td>
                  <td class="num amount">₱<?= number_format($rs['total'], 0) ?></td>
                </tr>
                <?php endforeach; ?>
              <?php endforeach; ?>
              <tr class="total-row" data-total="1">
                <td id="revTotalLabel"><?= htmlspecialchars($rev_monthly['total_label'], ENT_QUOTES, 'UTF-8') ?></td>
                <td></td>
                <td class="num amount" id="revTotalVal">₱<?= number_format($rev_monthly['current'], 0) ?></td>
              </tr>
              <tr class="range-empty" hidden><td colspan="3">No periods match the selected range.</td></tr>
            </tbody>
          </table>
        </div>
      </div>
    </div>
  </div>

  <div class="section" id="dailyRevenue">
    <div class="section-head">
      <div class="head-left">
        <span class="section-title">Daily Revenue &amp; Payers</span>
        <span class="section-meta"><?= htmlspecialchars($daily_date->format('M j, Y'), ENT_QUOTES, 'UTF-8') ?></span>
      </div>
      <button type="button" class="btn-ghost daily-export" id="exportDailyCsv"<?= $daily_count === 0 ? ' disabled' : '' ?>>
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3v12"/><path d="m7 10 5 5 5-5"/><path d="M5 21h14"/></svg>
        Export Daily Report (CSV)
      </button>
    </div>
    <div class="daily-toolbar">
      <form method="get" action="analytics.php#dailyRevenue" id="dailyReportForm">
        <span class="filter-label">Report date</span>
        <label class="date-field"><span>Date</span><input type="date" id="dailyDate" name="daily_date" value="<?= htmlspecialchars($daily_date->format('Y-m-d'), ENT_QUOTES, 'UTF-8') ?>" aria-label="Daily report date"/></label>
        <button type="submit" class="btn-ghost">View</button>
      </form>
      <a class="daily-pill<?= $daily_date->format('Y-m-d') === $today->format('Y-m-d') ? ' on' : '' ?>" href="analytics.php?daily_date=<?= $today->format('Y-m-d') ?>#dailyRevenue">Today</a>
      <div class="daily-quick" aria-label="Dates with verified payments">
        <?php foreach ($daily_dates as $daily_row): ?>
          <?php $daily_key = (string)$daily_row['d']; ?>
          <a class="daily-pill<?= $daily_key === $daily_selected_key ? ' on' : '' ?>" href="analytics.php?daily_date=<?= htmlspecialchars($daily_key, ENT_QUOTES, 'UTF-8') ?>#dailyRevenue" title="<?= (int)$daily_row['tx'] ?> verified payment<?= (int)$daily_row['tx'] === 1 ? '' : 's' ?>">
            <?= htmlspecialchars(date('M j', strtotime($daily_key)), ENT_QUOTES, 'UTF-8') ?> <span class="n"><?= (int)$daily_row['tx'] ?></span>
          </a>
        <?php endforeach; ?>
      </div>
      <span class="filter-count"><?= $daily_count ?> payment<?= $daily_count === 1 ? '' : 's' ?> on <?= htmlspecialchars($daily_date->format('M j, Y'), ENT_QUOTES, 'UTF-8') ?></span>
    </div>
    <div class="daily-summary">
      <div class="daily-summary-main">
        <span class="daily-summary-label">Verified revenue</span>
        <strong class="daily-summary-total">₱<?= number_format($daily_total, 2) ?></strong>
        <span class="daily-summary-count"><?= $daily_count ?> verified payment<?= $daily_count === 1 ? '' : 's' ?></span>
      </div>
      <span class="filter-count"><?= htmlspecialchars($daily_date->format('l, F j, Y'), ENT_QUOTES, 'UTF-8') ?></span>
    </div>
    <?php if (empty($daily_payments)): ?>
      <div class="section-empty">No verified payments for <?= htmlspecialchars($daily_date->format('F j, Y'), ENT_QUOTES, 'UTF-8') ?>.</div>
    <?php else: ?>
      <div class="section-body table-body">
        <div class="table-wrap">
          <table class="data-table daily-table" id="dailyReportTable">
            <thead><tr><th>Member</th><th>Plan / Description</th><th class="num">Amount</th><th>Reference #</th><th>Verified Time</th></tr></thead>
            <tbody>
              <?php foreach ($daily_payments as $daily_payment): ?>
              <tr class="daily-row"
                  data-name="<?= htmlspecialchars((string)$daily_payment['full_name'], ENT_QUOTES, 'UTF-8') ?>"
                  data-email="<?= htmlspecialchars((string)$daily_payment['email'], ENT_QUOTES, 'UTF-8') ?>"
                  data-plan="<?= htmlspecialchars((string)($daily_payment['description'] ?: 'Payment'), ENT_QUOTES, 'UTF-8') ?>"
                  data-amount-raw="<?= number_format((float)$daily_payment['amount'], 2, '.', '') ?>"
                  data-ref="<?= htmlspecialchars((string)($daily_payment['reference_number'] ?: '—'), ENT_QUOTES, 'UTF-8') ?>"
                  data-time="<?= htmlspecialchars(date('M j, Y g:i A', strtotime((string)$daily_payment['paid_at'])), ENT_QUOTES, 'UTF-8') ?>">
                <td>
                  <div class="td-name"><?= htmlspecialchars((string)$daily_payment['full_name']) ?></div>
                  <div class="td-email"><?= htmlspecialchars((string)$daily_payment['email']) ?></div>
                </td>
                <td class="td-plan"><?= htmlspecialchars((string)($daily_payment['description'] ?: 'Payment')) ?></td>
                <td class="num amount">₱<?= number_format((float)$daily_payment['amount'], 2) ?></td>
                <td class="td-ref"><?= htmlspecialchars((string)($daily_payment['reference_number'] ?: '—')) ?></td>
                <td class="td-time"><?= date('g:i A', strtotime((string)$daily_payment['paid_at'])) ?></td>
              </tr>
              <?php endforeach; ?>
              <tr class="total-row">
                <td>Total verified revenue</td>
                <td></td>
                <td class="num amount">₱<?= number_format($daily_total, 2) ?></td>
                <td colspan="2"><?= $daily_count ?> payment<?= $daily_count === 1 ? '' : 's' ?></td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    <?php endif; ?>
  </div>

</div><!-- /.wrapper -->
</div><!-- /.main -->

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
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

(function () {
  var segments = Array.prototype.slice.call(document.querySelectorAll('[data-range]'));
  var rangeLabels = Array.prototype.slice.call(document.querySelectorAll('.chart-range-label'));
  var wraps = Array.prototype.slice.call(document.querySelectorAll('.chart-wrap'));
  var specs = [
    { key: 'reg', id: 'chartReg', name: 'New members', one: 'new member', many: 'new members', money: false },
    { key: 'rev', id: 'chartRev', name: 'Revenue', one: 'payment', many: 'payments', money: true },
    { key: 'wk', id: 'chartWk', name: 'Workouts logged', one: 'workout', many: 'workouts', money: false }
  ];
  var charts = {};
  var source = {};
  var revenueSeries = {};
  var activeRange = 6;
  var activePeriod = 'monthly';
  var revStart = 0;
  var revDataEl = document.querySelector('[data-series]');
  if (revDataEl) {
    try { revenueSeries = JSON.parse(revDataEl.getAttribute('data-series') || '{}'); } catch (e) { revenueSeries = {}; }
  }

  if (!window.Chart) {
    wraps.forEach(function (wrap) {
      wrap.innerHTML = '<div class="chart-fallback">Interactive charts could not load. Check your connection and refresh the page.</div>';
    });
    return;
  }

  Chart.defaults.font.family = "'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif";
  Chart.defaults.font.size = 10;

  function themeColors() {
    var dark = document.documentElement.getAttribute('data-theme') === 'dark';
    return {
      tick: dark ? '#E2E8F0' : '#64748B',
      grid: dark ? 'rgba(255, 255, 255, 0.12)' : 'rgba(100, 116, 139, 0.18)',
      axis: dark ? 'rgba(255, 255, 255, 0.22)' : 'rgba(100, 116, 139, 0.35)',
      legend: dark ? '#E2E8F0' : '#475569',
      tooltipBg: dark ? '#1E1F22' : '#0F172A',
      tooltipTitle: '#FFFFFF',
      tooltipBody: '#E2E8F0',
      tooltipBorder: dark ? 'rgba(255, 255, 255, 0.18)' : 'rgba(255, 255, 255, 0.12)',
      pointBorder: dark ? '#2B2D31' : '#FFFFFF',
      fillTop: dark ? 0.42 : 0.30,
      fillMid: dark ? 0.16 : 0.10,
      fillBottom: dark ? 0.02 : 0.01
    };
  }

  function makeGradient(ctx, height, tc) {
    var g = ctx.createLinearGradient(0, 0, 0, height || 260);
    g.addColorStop(0, 'rgba(255, 87, 34, ' + tc.fillTop + ')');
    g.addColorStop(0.55, 'rgba(255, 87, 34, ' + tc.fillMid + ')');
    g.addColorStop(1, 'rgba(255, 87, 34, ' + tc.fillBottom + ')');
    return g;
  }

  function axisMoney(value) {
    if (value >= 1000) {
      var k = value / 1000;
      return '₱' + (Math.round(k * 10) / 10).toString().replace(/\.0$/, '') + 'k';
    }
    return '₱' + Number(value).toLocaleString('en-PH');
  }

  specs.forEach(function (spec) {
    var canvas = document.getElementById(spec.id);
    if (!canvas) return;
    var chartLabels = [];
    var chartValues = [];
    try {
      chartLabels = JSON.parse(canvas.getAttribute('data-labels') || '[]');
      chartValues = JSON.parse(canvas.getAttribute('data-values') || '[]');
    } catch (e) {}
    source[spec.key] = { labels: chartLabels, values: chartValues };

    var tc = themeColors();
    var ctx = canvas.getContext('2d');
    charts[spec.key] = new Chart(ctx, {
      type: 'line',
      data: {
        labels: chartLabels.slice(),
        datasets: [{
          label: spec.name,
          data: chartValues.slice(),
          borderColor: '#FF5722',
          backgroundColor: makeGradient(ctx, canvas.parentElement ? canvas.parentElement.clientHeight : 260, tc),
          fill: true,
          tension: 0.4,
          borderWidth: 3,
          borderCapStyle: 'round',
          borderJoinStyle: 'round',
          pointRadius: 3,
          pointHoverRadius: 6,
          pointHitRadius: 16,
          pointBackgroundColor: '#FF5722',
          pointBorderColor: tc.pointBorder,
          pointBorderWidth: 2,
          pointHoverBackgroundColor: '#FF5722',
          pointHoverBorderColor: tc.pointBorder,
          pointHoverBorderWidth: 2,
          spanGaps: true
        }]
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        animation: { duration: 650, easing: 'easeOutQuart' },
        interaction: { mode: 'index', intersect: false },
        layout: { padding: { top: 8, right: 6, bottom: 0, left: 0 } },
        plugins: {
          legend: { display: false, labels: { color: tc.legend, font: { size: 10, weight: 600 } } },
          datalabels: { display: false },
          tooltip: {
            enabled: true,
            backgroundColor: tc.tooltipBg,
            titleColor: tc.tooltipTitle,
            bodyColor: tc.tooltipBody,
            borderColor: tc.tooltipBorder,
            borderWidth: 1,
            cornerRadius: 9,
            padding: 12,
            displayColors: false,
            caretSize: 6,
            caretPadding: 8,
            titleFont: { size: 11, weight: 700 },
            bodyFont: { size: 11.5, weight: 600 },
            titleMarginBottom: 5,
            callbacks: {
              title: function (items) {
                if (!items.length) return '';
                var series = revenueSeries[activePeriod];
                if (spec.key === 'rev' && series && series.full_labels) {
                  var idx = revStart + items[0].dataIndex;
                  if (series.full_labels[idx]) return series.full_labels[idx];
                }
                return items[0].label;
              },
              label: function (context) {
                var value = Number(context.parsed.y);
                if (spec.money) return '₱' + value.toLocaleString('en-PH');
                return value.toLocaleString('en-PH') + ' ' + (value === 1 ? spec.one : spec.many);
              }
            }
          }
        },
        scales: {
          x: {
            grid: { display: true, color: tc.grid, drawTicks: false },
            border: { display: true, color: tc.axis },
            ticks: { display: true, color: tc.tick, font: { size: 10, weight: 600 }, maxRotation: 0, autoSkip: true, padding: 6 }
          },
          y: {
            beginAtZero: true,
            grid: { display: true, color: tc.grid, drawTicks: false },
            border: { display: true, color: tc.axis },
            ticks: {
              display: true,
              color: tc.tick,
              font: { size: 10, weight: 600 },
              padding: 8,
              maxTicksLimit: 5,
              precision: 0,
              callback: function (value) {
                return spec.money ? axisMoney(value) : Number(value).toLocaleString('en-PH');
              }
            }
          }
        }
      }
    });
  });

  function updateRevenueChartMeta() {
    var metaEl = document.getElementById('revChartMeta');
    if (!metaEl) return;
    if (activePeriod === 'monthly' && revenueSeries.monthly) {
      var s = revenueSeries.monthly;
      var start = Math.max(0, s.full_labels.length - activeRange);
      var first = s.full_labels[start] || '';
      var last = s.full_labels[s.full_labels.length - 1] || '';
      metaEl.textContent = activeRange === 1 ? 'This month · ' + last : 'Last ' + activeRange + ' months · ' + first + ' – ' + last;
    } else if (revenueSeries[activePeriod]) {
      metaEl.textContent = revenueSeries[activePeriod].meta;
    }
  }

  function applyRange(n) {
    activeRange = n;
    Object.keys(charts).forEach(function (key) {
      if (key === 'rev' && activePeriod !== 'monthly') return;
      var chart = charts[key];
      var data = source[key];
      var start = Math.max(0, data.labels.length - n);
      if (key === 'rev') revStart = start;
      chart.data.labels = data.labels.slice(start);
      chart.data.datasets[0].data = data.values.slice(start);
      chart.update();
    });
    rangeLabels.forEach(function (el) {
      el.textContent = n === 1 ? 'This month' : 'Last ' + n + ' months';
    });
    updateRevenueChartMeta();
  }

  function setRevenuePeriod(period) {
    if (!charts.rev || !revenueSeries[period]) return;
    activePeriod = period;
    var series = revenueSeries[period];
    var start = period === 'monthly' ? Math.max(0, series.labels.length - activeRange) : 0;
    revStart = start;
    charts.rev.data.labels = series.labels.slice(start);
    charts.rev.data.datasets[0].data = series.values.slice(start);
    charts.rev.update();
    updateRevenueChartMeta();
  }

  window.fitxSetRevenuePeriod = setRevenuePeriod;

  segments.forEach(function (btn) {
    btn.addEventListener('click', function () {
      segments.forEach(function (b) {
        b.classList.toggle('on', b === btn);
        b.setAttribute('aria-pressed', b === btn ? 'true' : 'false');
      });
      var n = parseInt(btn.getAttribute('data-range'), 10);
      applyRange(isNaN(n) ? 6 : n);
    });
  });

  applyRange(6);
  setRevenuePeriod('monthly');

  // Re-theme every chart whenever the document's data-theme attribute changes.
  var themeObserver = new MutationObserver(function () {
    var tc = themeColors();
    Object.keys(charts).forEach(function (key) {
      var chart = charts[key];
      var dataset = chart.data.datasets[0];
      chart.options.scales.x.ticks.color = tc.tick;
      chart.options.scales.y.ticks.color = tc.tick;
      chart.options.scales.x.grid.color = tc.grid;
      chart.options.scales.y.grid.color = tc.grid;
      chart.options.scales.x.border.color = tc.axis;
      chart.options.scales.y.border.color = tc.axis;
      chart.options.plugins.legend.labels.color = tc.legend;
      chart.options.plugins.tooltip.backgroundColor = tc.tooltipBg;
      chart.options.plugins.tooltip.titleColor = tc.tooltipTitle;
      chart.options.plugins.tooltip.bodyColor = tc.tooltipBody;
      chart.options.plugins.tooltip.borderColor = tc.tooltipBorder;
      dataset.pointBorderColor = tc.pointBorder;
      dataset.pointHoverBorderColor = tc.pointBorder;
      dataset.backgroundColor = makeGradient(
        chart.ctx,
        chart.canvas && chart.canvas.parentElement ? chart.canvas.parentElement.clientHeight : 260,
        tc
      );
      chart.update();
    });
  });
  themeObserver.observe(document.documentElement, { attributes: true, attributeFilter: ['data-theme'] });
})();

// Revenue period switching: card metric, header chip, chart context and summary table.
(function () {
  var dataEl = document.querySelector('[data-series]');
  var series = {};
  if (dataEl) {
    try { series = JSON.parse(dataEl.getAttribute('data-series') || '{}'); } catch (e) { series = {}; }
  }
  var periodButtons = Array.prototype.slice.call(document.querySelectorAll('[data-revenue-period]'));
  var cardVal = document.getElementById('revenueCardVal');
  var cardLbl = document.getElementById('revenueCardLbl');
  var cardNote = document.getElementById('revenueCardNote');
  var headerVal = document.getElementById('periodRevenueVal');
  var headerLbl = document.getElementById('periodRevenueLbl');
  var periodMeta = document.getElementById('revPeriodMeta');
  var chartMeta = document.getElementById('revChartMeta');
  var visibleCount = document.getElementById('revVisibleCount');
  var totalLabel = document.getElementById('revTotalLabel');
  var totalVal = document.getElementById('revTotalVal');
  var from = document.getElementById('revFrom');
  var to = document.getElementById('revTo');
  var reset = document.getElementById('revReset');
  var rows = Array.prototype.slice.call(document.querySelectorAll('.rev-row'));
  var empty = document.querySelector('.range-empty');
  var currentPeriod = 'monthly';

  function money(value) {
    return '₱' + Number(value || 0).toLocaleString('en-PH', { maximumFractionDigits: 0 });
  }

  function plural(count, unit, units) {
    return count + ' ' + (count === 1 ? unit : units);
  }

  function applyTable() {
    if (!series[currentPeriod]) return;
    var f = from && from.value ? from.value : '';
    var t = to && to.value ? to.value : '';
    var shown = 0;
    rows.forEach(function (row) {
      var matchesPeriod = row.getAttribute('data-period') === currentPeriod;
      var dateStart = row.getAttribute('data-date') || '';
      var dateEnd = row.getAttribute('data-date-end') || dateStart;
      var inRange = (!f || dateEnd >= f) && (!t || dateStart <= t);
      var show = matchesPeriod && inRange;
      row.hidden = !show;
      if (show) shown++;
    });
    if (empty) empty.hidden = shown !== 0;
    if (visibleCount) {
      var s = series[currentPeriod];
      visibleCount.textContent = plural(shown, s.unit, s.unit_plural);
    }
  }

  function applyPeriod(period) {
    if (!series[period]) return;
    currentPeriod = period;
    var s = series[period];
    periodButtons.forEach(function (btn) {
      var on = btn.getAttribute('data-revenue-period') === period;
      btn.classList.toggle('on', on);
      btn.setAttribute('aria-pressed', on ? 'true' : 'false');
    });
    if (cardVal) cardVal.textContent = money(s.current);
    if (cardLbl) cardLbl.textContent = s.card_label;
    if (cardNote) {
      var noteText = (s.diff_pct >= 0 ? '↑ ' : '↓ ') + Math.abs(s.diff_pct) + '% ' + s.prev_label + ' · ' + s.range;
      cardNote.classList.toggle('up', s.diff_pct >= 0);
      cardNote.classList.toggle('dn', s.diff_pct < 0);
      cardNote.textContent = noteText;
      cardNote.title = noteText;
    }
    if (headerVal) headerVal.textContent = money(s.current);
    if (headerLbl) headerLbl.textContent = s.card_label;
    if (periodMeta) periodMeta.textContent = s.meta;
    if (chartMeta) chartMeta.textContent = s.meta;
    if (totalLabel) totalLabel.textContent = s.total_label;
    if (totalVal) totalVal.textContent = money(s.current);
    applyTable();
    if (window.fitxSetRevenuePeriod) window.fitxSetRevenuePeriod(period);
  }

  periodButtons.forEach(function (btn) {
    btn.addEventListener('click', function () {
      applyPeriod(btn.getAttribute('data-revenue-period') || 'monthly');
    });
  });
  if (from) from.addEventListener('change', applyTable);
  if (to) to.addEventListener('change', applyTable);
  if (reset) reset.addEventListener('click', function () {
    if (from) from.value = '';
    if (to) to.value = '';
    applyTable();
  });

  applyPeriod('monthly');
})();

// Export the visible analytics summary to CSV.
(function () {
  var btn = document.getElementById('exportCsv');
  if (!btn) return;
  function cell(value) {
    return '"' + String(value == null ? '' : value).replace(/"/g, '""') + '"';
  }
  btn.addEventListener('click', function () {
    var date = new Date().toISOString().slice(0, 10);
    var lines = [];
    lines.push(['FitX Analytics Export', date].map(cell).join(','));
    var periodMeta = document.getElementById('revPeriodMeta');
    if (periodMeta) {
      lines.push(['Revenue Period', periodMeta.textContent.trim()].map(cell).join(','));
    }
    lines.push('');
    lines.push(['Metric', 'Value'].map(cell).join(','));
    Array.prototype.forEach.call(document.querySelectorAll('.scard'), function (card) {
      var label = card.querySelector('.scard-lbl');
      var val = card.querySelector('.scard-val');
      lines.push([label ? label.textContent.trim() : '', val ? val.textContent.trim() : ''].map(cell).join(','));
    });
    lines.push('');
    lines.push(['Revenue Summary', 'Transactions', 'Revenue'].map(cell).join(','));
    Array.prototype.forEach.call(document.querySelectorAll('.rev-row'), function (row) {
      if (row.hidden) return;
      var cells = Array.prototype.map.call(row.querySelectorAll('td'), function (td) { return td.textContent.trim(); });
      lines.push(cells.map(cell).join(','));
    });
    var total = document.querySelector('.total-row');
    if (total) {
      var totalCells = Array.prototype.map.call(total.querySelectorAll('td'), function (td) { return td.textContent.trim(); });
      lines.push(totalCells.map(cell).join(','));
    }
    var blob = new Blob(['\uFEFF' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8;' });
    var url = URL.createObjectURL(blob);
    var a = document.createElement('a');
    a.href = url;
    a.download = 'fitx-analytics-' + date + '.csv';
    document.body.appendChild(a);
    a.click();
    a.remove();
    window.setTimeout(function () { URL.revokeObjectURL(url); }, 1000);
  });
})();

(function () {
  var btn = document.getElementById('exportDailyCsv');
  var form = document.getElementById('dailyReportForm');
  var dateInput = document.getElementById('dailyDate');
  var table = document.getElementById('dailyReportTable');

  if (dateInput && form) {
    dateInput.addEventListener('change', function () {
      if (!dateInput.value) return;
      window.location.href = 'analytics.php?daily_date=' + encodeURIComponent(dateInput.value) + '#dailyRevenue';
    });
  }

  if (!btn || !table) return;

  function cell(value) {
    return '"' + String(value == null ? '' : value).replace(/"/g, '""') + '"';
  }

  btn.addEventListener('click', function () {
    var rows = Array.prototype.slice.call(table.querySelectorAll('tbody tr.daily-row'));
    if (!rows.length) return;
    var selected = dateInput && dateInput.value ? dateInput.value : new Date().toISOString().slice(0, 10);
    var lines = [];
    lines.push(['FitX Daily Revenue Report', selected].map(cell).join(','));
    lines.push(['Generated', new Date().toLocaleString()].map(cell).join(','));
    lines.push('');
    lines.push(['Member', 'Email', 'Plan / Description', 'Amount', 'Reference #', 'Verified Time'].map(cell).join(','));
    var totalCents = 0;
    rows.forEach(function (row) {
      var amount = parseFloat(row.getAttribute('data-amount-raw') || '0');
      if (!isNaN(amount)) totalCents += Math.round(amount * 100);
      lines.push([
        row.getAttribute('data-name') || '',
        row.getAttribute('data-email') || '',
        row.getAttribute('data-plan') || '',
        (isNaN(amount) ? 0 : amount).toFixed(2),
        row.getAttribute('data-ref') || '',
        row.getAttribute('data-time') || ''
      ].map(cell).join(','));
    });
    lines.push('');
    lines.push(['Total verified revenue', '', '', (totalCents / 100).toFixed(2), '', rows.length + ' payment' + (rows.length === 1 ? '' : 's')].map(cell).join(','));
    var blob = new Blob(['\uFEFF' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8;' });
    var url = URL.createObjectURL(blob);
    var a = document.createElement('a');
    a.href = url;
    a.download = 'fitx-daily-revenue-' + selected + '.csv';
    document.body.appendChild(a);
    a.click();
    a.remove();
    window.setTimeout(function () { URL.revokeObjectURL(url); }, 1000);
  });
})();

</script>
</body>
</html>
