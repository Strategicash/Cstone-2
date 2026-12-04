<?php

/**
 * Shared helpers for membership pricing.
 *
 * `membership_plans` is the single source of truth for the rates served to the
 * mobile app. The matching `gym_settings` keys (daily_price, weekly_price,
 * monthly_price, quarterly_price, annual_price, premium_price) are kept in sync
 * for legacy settings readers.
 */

function membership_plan_labels(): array
{
    return [
        1 => 'Daily Pass',
        7 => 'Weekly',
        30 => 'Monthly',
        90 => '3 Months',
        365 => 'Annual',
    ];
}

function membership_price_setting_keys(): array
{
    return [
        1 => 'daily_price',
        7 => 'weekly_price',
        30 => 'monthly_price',
        90 => 'quarterly_price',
        365 => 'annual_price',
    ];
}

function membership_ensure_column(mysqli $conn, string $table, string $column, string $definition): void
{
    if (defined('FITX_LIVE_POLL') && FITX_LIVE_POLL) {
        return;
    }
    $table = str_replace('`', '', $table);
    $column = str_replace('`', '', $column);
    $escaped = $conn->real_escape_string($column);
    $check = $conn->query("SHOW COLUMNS FROM `$table` LIKE '$escaped'");
    if ($check && $check->num_rows === 0) {
        $conn->query("ALTER TABLE `$table` ADD COLUMN `$column` $definition");
    }
    if ($check) {
        $check->close();
    }
}

function membership_set_setting(mysqli $conn, string $key, string $value): bool
{
    $stmt = $conn->prepare("INSERT INTO gym_settings (skey, sval) VALUES (?, ?) ON DUPLICATE KEY UPDATE sval = IF(sval <=> VALUES(sval), sval, VALUES(sval))");
    if (!$stmt) {
        return false;
    }
    $stmt->bind_param("ss", $key, $value);
    $ok = $stmt->execute();
    $stmt->close();
    return $ok;
}

function membership_get_setting(mysqli $conn, string $key, ?string $default = null): ?string
{
    $stmt = $conn->prepare("SELECT sval FROM gym_settings WHERE skey = ? LIMIT 1");
    if (!$stmt) {
        return $default;
    }
    $stmt->bind_param("s", $key);
    $stmt->execute();
    $stmt->bind_result($value);
    $found = $stmt->fetch();
    $stmt->close();

    return $found ? (string) $value : $default;
}

/**
 * Mirror membership_plans prices into the named gym_settings keys.
 *
 * @param array<int, float|string> $prices Keyed by duration in days.
 */
function membership_sync_price_settings(mysqli $conn, array $prices): bool
{
    foreach (membership_price_setting_keys() as $days => $key) {
        if (!array_key_exists($days, $prices)) {
            continue;
        }
        $value = number_format((float) $prices[$days], 2, '.', '');
        if (!membership_set_setting($conn, $key, $value)) {
            return false;
        }

        if ($key === 'monthly_price' && !membership_set_setting($conn, 'premium_price', $value)) {
            return false;
        }
    }
    return true;
}

/**
 * Create the named price settings rows from the current DB plan prices without
 * overwriting values that were already saved by the admin.
 *
 * @param array<int, float|string> $prices Keyed by duration in days.
 */
function membership_seed_price_settings(mysqli $conn, array $prices): bool
{
    if (!$conn->query("CREATE TABLE IF NOT EXISTS gym_settings (id INT AUTO_INCREMENT PRIMARY KEY, skey VARCHAR(100) NOT NULL UNIQUE, sval TEXT DEFAULT NULL, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP)")) {
        return false;
    }

    $stmt = $conn->prepare("INSERT INTO gym_settings (skey, sval) VALUES (?, ?) ON DUPLICATE KEY UPDATE skey = skey");
    if (!$stmt) {
        return false;
    }

    foreach (membership_price_setting_keys() as $days => $key) {
        if (!array_key_exists($days, $prices)) {
            continue;
        }
        $value = number_format((float) $prices[$days], 2, '.', '');
        $stmt->bind_param("ss", $key, $value);
        if (!$stmt->execute()) {
            $stmt->close();
            return false;
        }

        if ($key === 'monthly_price') {
            $premiumKey = 'premium_price';
            $stmt->bind_param("ss", $premiumKey, $value);
            if (!$stmt->execute()) {
                $stmt->close();
                return false;
            }
        }
    }
    $stmt->close();
    return true;
}

function membership_current_prices(mysqli $conn): array
{
    $prices = [];
    $result = $conn->query("SELECT duration_days, price FROM membership_plans ORDER BY duration_days ASC");
    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $days = (int) $row['duration_days'];
            if ($days > 0) {
                $prices[$days] = (float) $row['price'];
            }
        }
        $result->close();
    }
    return $prices;
}

/**
 * Create/patch the membership tables without touching existing member data.
 */
function ensure_membership_schema(mysqli $conn): void
{
    if (defined('FITX_LIVE_POLL') && FITX_LIVE_POLL) {
        return;
    }
    static $ensured = false;
    if ($ensured) {
        return;
    }
    $ensured = true;

    $conn->query("CREATE TABLE IF NOT EXISTS membership_plans (
        id INT AUTO_INCREMENT PRIMARY KEY,
        plan_name VARCHAR(100) NOT NULL,
        duration_days INT NOT NULL,
        price DECIMAL(10,2) NOT NULL DEFAULT 0,
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        sort_order INT NOT NULL DEFAULT 0,
        created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    membership_ensure_column($conn, 'membership_plans', 'sort_order', 'INT NOT NULL DEFAULT 0');
    membership_ensure_column($conn, 'membership_plans', 'created_at', 'TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP');
    membership_ensure_column($conn, 'membership_plans', 'updated_at', 'TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP');

    // Remember which plan a pending payment belongs to so price changes cannot
    // alter the duration that was purchased.
    membership_ensure_column($conn, 'payments', 'plan_id', 'INT NULL');
    membership_ensure_column($conn, 'payments', 'plan_duration_days', 'INT NULL');

    // Make sure the admin-facing price keys exist from the current DB plans,
    // but never overwrite values the admin has already saved.
    membership_seed_price_settings($conn, membership_current_prices($conn));
}

/**
 * Update the standard plan rows from Admin Settings values.
 *
 * @param array<int, float|string> $prices Keyed by duration in days.
 */
function membership_apply_plan_prices(mysqli $conn, array $prices): bool
{
    $labels = membership_plan_labels();

    foreach ($prices as $days => $price) {
        $days = (int) $days;
        if ($days <= 0) {
            continue;
        }

        $value = number_format((float) $price, 2, '.', '');
        $stmt = $conn->prepare("SELECT id FROM membership_plans WHERE duration_days = ? ORDER BY id ASC LIMIT 1");
        if (!$stmt) {
            return false;
        }
        $stmt->bind_param("i", $days);
        if (!$stmt->execute()) {
            $stmt->close();
            return false;
        }
        $stmt->bind_result($_existing_id);
        $existing = $stmt->fetch() ? ['id' => $_existing_id] : null;
        $stmt->close();

        if ($existing) {
            $planId = (int) $existing['id'];
            $update = $conn->prepare("UPDATE membership_plans SET price = ? WHERE id = ?");
            if (!$update) {
                return false;
            }
            $update->bind_param("di", $value, $planId);
            $ok = $update->execute();
            $update->close();
            if (!$ok) {
                return false;
            }
        } else {
            $name = $labels[$days] ?? ($days . '-Day Pass');
            $sort = array_search($days, array_keys($labels), true);
            $sort = $sort === false ? $days : $sort + 1;
            $insert = $conn->prepare("INSERT INTO membership_plans (plan_name, duration_days, price, is_active, sort_order) VALUES (?, ?, ?, 1, ?)");
            if (!$insert) {
                return false;
            }
            $insert->bind_param("sidi", $name, $days, $value, $sort);
            $ok = $insert->execute();
            $insert->close();
            if (!$ok) {
                return false;
            }
        }
    }
    return true;
}

/**
 * Resolve the duration for a payment. Newer plan-based payments store the
 * duration at checkout; legacy/manual payments keep the amount/description
 * fallback so existing payment behaviour is unchanged.
 */
function membership_resolve_payment_days(mysqli $conn, array $payment, int $fallbackDays): int
{
    $planId = (int) ($payment['plan_id'] ?? 0);
    if ($planId > 0) {
        $stored = (int) ($payment['plan_duration_days'] ?? 0);
        if ($stored > 0) {
            return $stored;
        }
        $resolved = membership_plan_duration_by_id($conn, $planId);
        if ($resolved !== null && $resolved > 0) {
            return $resolved;
        }
    }
    return $fallbackDays;
}

function membership_plan_duration_by_id(mysqli $conn, int $planId): ?int
{
    if ($planId <= 0) {
        return null;
    }

    $stmt = $conn->prepare("SELECT duration_days FROM membership_plans WHERE id = ? LIMIT 1");
    if (!$stmt) {
        return null;
    }
    $stmt->bind_param("i", $planId);
    $stmt->execute();
    $stmt->bind_result($_duration);
    $found = $stmt->fetch();
    $stmt->close();

    return $found ? (int) $_duration : null;
}
