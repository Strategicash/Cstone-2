<?php

/**
 * Shared nutrition-plan helpers: lightweight schema migration, plan/food-log
 * normalization, smart calorie & macro recommendations, and barcode lookup.
 *
 * The project intentionally has no migration runner, so the additive schema
 * checks below keep older databases working without manual SQL.
 */

require_once __DIR__ . '/auth.php';

function nutrition_ensure_schema(mysqli $conn): void
{
    if (defined('FITX_LIVE_POLL') && FITX_LIVE_POLL) {
        return;
    }
    static $ensured = false;
    if ($ensured) {
        return;
    }
    $ensured = true;

    $planColumns = [
        'updated_at' => 'ALTER TABLE nutrition_plans ADD COLUMN updated_at DATETIME NULL DEFAULT NULL',
        'is_active' => "ALTER TABLE nutrition_plans ADD COLUMN is_active TINYINT(1) NOT NULL DEFAULT 1",
        'auto_adjust' => "ALTER TABLE nutrition_plans ADD COLUMN auto_adjust TINYINT(1) NOT NULL DEFAULT 1",
        'activity_level' => "ALTER TABLE nutrition_plans ADD COLUMN activity_level VARCHAR(32) NOT NULL DEFAULT 'moderate'",
        'last_adjusted_at' => 'ALTER TABLE nutrition_plans ADD COLUMN last_adjusted_at DATETIME NULL DEFAULT NULL',
        'adjustment_note' => 'ALTER TABLE nutrition_plans ADD COLUMN adjustment_note TEXT NULL DEFAULT NULL',
    ];

    foreach ($planColumns as $column => $alterSql) {
        $safeColumn = $conn->real_escape_string($column);
        $result = @$conn->query("SHOW COLUMNS FROM nutrition_plans LIKE '$safeColumn'");
        if ($result) {
            $exists = $result->num_rows > 0;
            $result->free();
            if (!$exists) {
                @$conn->query($alterSql);
            }
        }
    }

    @$conn->query(
        "CREATE TABLE IF NOT EXISTS food_logs (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            plan_id INT NULL DEFAULT NULL,
            food_name VARCHAR(255) NOT NULL,
            brand VARCHAR(255) NULL DEFAULT NULL,
            barcode VARCHAR(64) NULL DEFAULT NULL,
            meal_type VARCHAR(32) NOT NULL DEFAULT 'snack',
            serving_grams DECIMAL(8,2) NULL DEFAULT NULL,
            servings DECIMAL(8,2) NOT NULL DEFAULT 1,
            calories DECIMAL(9,2) NOT NULL DEFAULT 0,
            protein_g DECIMAL(9,2) NOT NULL DEFAULT 0,
            carbs_g DECIMAL(9,2) NOT NULL DEFAULT 0,
            fats_g DECIMAL(9,2) NOT NULL DEFAULT 0,
            image_url VARCHAR(500) NULL DEFAULT NULL,
            logged_at DATETIME NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_food_user_date (user_id, logged_at),
            KEY idx_food_plan (plan_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );

    @$conn->query(
        "CREATE TABLE IF NOT EXISTS food_products (
            barcode VARCHAR(64) NOT NULL PRIMARY KEY,
            name VARCHAR(255) NOT NULL,
            brand VARCHAR(255) NULL DEFAULT NULL,
            image_url VARCHAR(500) NULL DEFAULT NULL,
            serving_size VARCHAR(120) NULL DEFAULT NULL,
            serving_grams DECIMAL(8,2) NULL DEFAULT NULL,
            calories_100g DECIMAL(9,2) NULL DEFAULT NULL,
            protein_100g DECIMAL(9,2) NULL DEFAULT NULL,
            carbs_100g DECIMAL(9,2) NULL DEFAULT NULL,
            fats_100g DECIMAL(9,2) NULL DEFAULT NULL,
            source VARCHAR(32) NOT NULL DEFAULT 'openfoodfacts',
            fetched_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );
}

function nutrition_num($value): ?float
{
    if ($value === null || $value === '') {
        return null;
    }
    if (is_int($value) || is_float($value)) {
        return (float) $value;
    }
    $clean = trim((string) $value);
    if ($clean === '') {
        return null;
    }
    $clean = str_replace([' ', "\xc2\xa0"], '', $clean);
    if (strpos($clean, ',') !== false && strpos($clean, '.') === false) {
        $clean = str_replace(',', '.', $clean);
    } else {
        $clean = str_replace(',', '', $clean);
    }
    return is_numeric($clean) ? (float) $clean : null;
}

function nutrition_round_or_null(?float $value, int $precision = 1): ?float
{
    return $value === null ? null : round($value, $precision);
}

function nutrition_normalize_goal($raw): string
{
    $trimmed = trim((string) $raw);
    $goals = ['Weight Loss', 'Muscle Gain', 'Maintenance', 'Body Recomposition'];
    if (in_array($trimmed, $goals, true)) {
        return $trimmed;
    }
    $collapsed = preg_replace('/\s*\/\s*/', ' / ', preg_replace('/\s+/', ' ', $trimmed));
    foreach ($goals as $goal) {
        if (strcasecmp($goal, (string) $collapsed) === 0) {
            return $goal;
        }
    }
    $lower = strtolower((string) $collapsed);
    if (strpos($lower, 'lose') !== false || $lower === 'cut' || strpos($lower, 'weight loss') !== false) {
        return 'Weight Loss';
    }
    if (strpos($lower, 'muscle') !== false || strpos($lower, 'bulk') !== false || strpos($lower, 'gain') !== false) {
        return 'Muscle Gain';
    }
    if (strpos($lower, 'recomp') !== false) {
        return 'Body Recomposition';
    }
    return 'Maintenance';
}

function nutrition_goal_key($goal): string
{
    $normalized = nutrition_normalize_goal($goal);
    return match ($normalized) {
        'Weight Loss' => 'loss',
        'Muscle Gain' => 'gain',
        'Body Recomposition' => 'recomp',
        default => 'maintain',
    };
}

function nutrition_activity_factor($activityLevel): float
{
    return match (strtolower(trim((string) $activityLevel))) {
        'sedentary' => 1.2,
        'light' => 1.375,
        'active' => 1.725,
        'very_active', 'very active', 'athlete' => 1.9,
        default => 1.55,
    };
}

function nutrition_public_plan(?array $row): ?array
{
    if (!$row) {
        return null;
    }

    $calories = nutrition_num($row['calories'] ?? null);
    $goal = nutrition_normalize_goal($row['goal'] ?? '');
    $row['goal'] = $goal;
    $row['calories'] = $calories === null ? null : (int) round($calories);
    $row['daily_calories'] = $row['calories'];
    $row['goal_weight_kg'] = nutrition_round_or_null(nutrition_num($row['goal_weight_kg'] ?? null));
    $row['protein_g'] = nutrition_round_or_null(nutrition_num($row['protein_g'] ?? null));
    $row['carbs_g'] = nutrition_round_or_null(nutrition_num($row['carbs_g'] ?? null));
    $row['fats_g'] = nutrition_round_or_null(nutrition_num($row['fats_g'] ?? null));
    $row['meals_per_day'] = isset($row['meals_per_day']) && $row['meals_per_day'] !== null
        ? (int) $row['meals_per_day']
        : 3;
    $row['is_active'] = isset($row['is_active']) ? (int) $row['is_active'] : 1;
    $row['auto_adjust'] = isset($row['auto_adjust']) ? (int) $row['auto_adjust'] : 1;
    $row['activity_level'] = !empty($row['activity_level']) ? (string) $row['activity_level'] : 'moderate';
    $row['id'] = isset($row['id']) ? (int) $row['id'] : 0;

    return $row;
}

function nutrition_plan_select_columns(): string
{
    return 'id, coach_id, member_id, plan_name, goal, goal_weight_kg, calories, protein_g, carbs_g, fats_g, meals_per_day, notes, is_active, auto_adjust, activity_level, last_adjusted_at, adjustment_note, created_at, updated_at';
}

function nutrition_fetch_single_plan(mysqli $conn, int $planId, int $memberId): ?array
{
    if ($planId <= 0) {
        return null;
    }
    $columns = nutrition_plan_select_columns();
    $stmt = $conn->prepare("SELECT $columns FROM nutrition_plans WHERE id = ? AND member_id = ? LIMIT 1");
    if (!$stmt) {
        return null;
    }
    $stmt->bind_param('ii', $planId, $memberId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

function nutrition_fetch_active_plan(mysqli $conn, int $memberId): ?array
{
    $columns = nutrition_plan_select_columns();
    $stmt = $conn->prepare(
        "SELECT $columns FROM nutrition_plans
         WHERE member_id = ?
         ORDER BY is_active DESC, COALESCE(updated_at, created_at) DESC, id DESC
         LIMIT 1"
    );
    if (!$stmt) {
        return null;
    }
    $stmt->bind_param('i', $memberId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

function nutrition_fetch_plans(mysqli $conn, int $memberId): array
{
    $columns = nutrition_plan_select_columns();
    $stmt = $conn->prepare(
        "SELECT $columns FROM nutrition_plans
         WHERE member_id = ?
         ORDER BY is_active DESC, COALESCE(updated_at, created_at) DESC, id DESC"
    );
    if (!$stmt) {
        return [];
    }
    $stmt->bind_param('i', $memberId);
    $stmt->execute();
    $result = $stmt->get_result();
    $plans = [];
    while ($row = $result->fetch_assoc()) {
        $plans[] = nutrition_public_plan($row);
    }
    $stmt->close();
    return $plans;
}

/**
 * Weight history + latest height/BMI for the recommendation engine.
 *
 * @return array{entries: array<int, array{weight_kg: float, height_cm: ?float, bmi: ?float, recorded_at: string}>, latest_height_cm: ?float, latest_bmi: ?float}
 */
function nutrition_fetch_weight_data(mysqli $conn, int $userId): array
{
    $stmt = $conn->prepare(
        "SELECT weight_kg, height_cm, bmi, recorded_at
         FROM body_metrics
         WHERE user_id = ? AND weight_kg IS NOT NULL AND weight_kg > 0
         ORDER BY recorded_at ASC, id ASC"
    );
    if (!$stmt) {
        return ['entries' => [], 'latest_height_cm' => null, 'latest_bmi' => null];
    }
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $result = $stmt->get_result();

    $entries = [];
    $latestHeight = null;
    $latestBmi = null;
    while ($row = $result->fetch_assoc()) {
        $weight = nutrition_num($row['weight_kg']);
        if ($weight === null) {
            continue;
        }
        $height = nutrition_num($row['height_cm'] ?? null);
        $bmi = nutrition_num($row['bmi'] ?? null);
        if ($height !== null && $height > 0) {
            $latestHeight = $height;
        }
        if ($bmi !== null && $bmi > 0) {
            $latestBmi = $bmi;
        }
        $entries[] = [
            'weight_kg' => $weight,
            'height_cm' => $height,
            'bmi' => $bmi,
            'recorded_at' => (string) ($row['recorded_at'] ?? ''),
        ];
    }
    $stmt->close();

    return [
        'entries' => $entries,
        'latest_height_cm' => $latestHeight,
        'latest_bmi' => $latestBmi,
    ];
}

function nutrition_macro_targets(?float $calories, ?float $weightKg, string $goalKey): array
{
    if ($calories === null || $calories <= 0) {
        if ($weightKg === null || $weightKg <= 0) {
            return [
                'daily_calories' => null,
                'protein_g' => null,
                'carbs_g' => null,
                'fats_g' => null,
            ];
        }
        $calories = $weightKg * 24 * 1.55;
        $calories *= match ($goalKey) {
            'loss' => 0.85,
            'gain' => 1.10,
            'recomp' => 0.95,
            default => 1.0,
        };
        $calories = max(1200, min(5000, round($calories / 25) * 25));
    }

    $proteinPerKg = match ($goalKey) {
        'loss' => 2.0,
        'gain' => 1.8,
        'recomp' => 2.2,
        default => 1.6,
    };
    $fatPerKg = match ($goalKey) {
        'loss' => 0.8,
        'gain' => 1.0,
        'recomp' => 0.9,
        default => 0.9,
    };

    if ($weightKg !== null && $weightKg > 0) {
        $protein = round($weightKg * $proteinPerKg);
        $fats = round($weightKg * $fatPerKg);
    } else {
        $protein = round(($calories * 0.30) / 4);
        $fats = round(($calories * 0.25) / 9);
    }

    $protein = max(50, $protein);
    $fats = max(40, $fats);

    if (($protein * 4) + ($fats * 9) > $calories - 150) {
        $fats = max(40, (int) round(($calories - ($protein * 4) - 150) / 9));
    }
    if (($protein * 4) + ($fats * 9) > $calories - 100) {
        $protein = max(50, (int) round(($calories - ($fats * 9) - 100) / 4));
    }

    $carbs = max(50, (int) round(($calories - ($protein * 4) - ($fats * 9)) / 4));

    return [
        'daily_calories' => (int) round($calories),
        'protein_g' => (int) $protein,
        'carbs_g' => (int) $carbs,
        'fats_g' => (int) $fats,
    ];
}

function nutrition_current_targets(?array $plan): array
{
    if (!$plan) {
        return [
            'daily_calories' => null,
            'protein_g' => null,
            'carbs_g' => null,
            'fats_g' => null,
        ];
    }
    $calories = nutrition_num($plan['calories'] ?? null);
    $protein = nutrition_num($plan['protein_g'] ?? null);
    $carbs = nutrition_num($plan['carbs_g'] ?? null);
    $fats = nutrition_num($plan['fats_g'] ?? null);

    return [
        'daily_calories' => $calories === null ? null : (int) round($calories),
        'protein_g' => $protein === null ? null : (int) round($protein),
        'carbs_g' => $carbs === null ? null : (int) round($carbs),
        'fats_g' => $fats === null ? null : (int) round($fats),
    ];
}

/**
 * Builds a deterministic, explainable recommendation from weight trend.
 * The client only ever previews this; applying is an explicit action.
 */
function nutrition_build_recommendation(?array $plan, array $weightEntries): array
{
    $goalKey = nutrition_goal_key($plan['goal'] ?? 'Maintenance');
    $current = nutrition_current_targets($plan);
    $currentCalories = $current['daily_calories'];
    $goalWeight = $plan ? nutrition_num($plan['goal_weight_kg'] ?? null) : null;
    $autoAdjust = !$plan || (int) ($plan['auto_adjust'] ?? 1) === 1;
    $count = count($weightEntries);
    $latest = $count > 0 ? $weightEntries[$count - 1] : null;
    $latestWeight = $latest['weight_kg'] ?? null;
    $latestAt = $latest['recorded_at'] ?? null;

    $actualRate = null;
    $trendWindow = [];
    if (!empty($latestAt)) {
        $cutoff = strtotime($latestAt) - (28 * 86400);
        foreach ($weightEntries as $entry) {
            $recordedAt = (string) ($entry['recorded_at'] ?? '');
            if ($recordedAt !== '' && strtotime($recordedAt) >= $cutoff) {
                $trendWindow[] = $entry;
            }
        }
    }
    if (count($trendWindow) < 2) {
        $trendWindow = $weightEntries;
    }
    if (count($trendWindow) >= 2) {
        $first = $trendWindow[0];
        $last = $trendWindow[count($trendWindow) - 1];
        $firstTs = strtotime((string) ($first['recorded_at'] ?? ''));
        $lastTs = strtotime((string) ($last['recorded_at'] ?? ''));
        if ($firstTs !== false && $lastTs !== false && $lastTs > $firstTs) {
            $days = ($lastTs - $firstTs) / 86400;
            $actualRate = (($last['weight_kg'] - $first['weight_kg']) / $days) * 7;
        }
    }

    $targetRate = 0.0;
    $atGoal = false;
    if ($latestWeight !== null && $latestWeight > 0) {
        if ($goalKey === 'loss') {
            if ($goalWeight !== null && $latestWeight <= $goalWeight + 0.2) {
                $atGoal = true;
            } else {
                $targetRate = -max(0.25, min(0.75, $latestWeight * 0.005));
            }
        } elseif ($goalKey === 'gain') {
            if ($goalWeight !== null && $latestWeight >= $goalWeight - 0.2) {
                $atGoal = true;
            } else {
                $targetRate = max(0.10, min(0.35, $latestWeight * 0.0025));
            }
        }
    }

    $suggestedCalories = $currentCalories;
    $deltaCalories = 0;
    $status = 'ready';
    $message = '';

    if (!$plan) {
        $status = 'no_plan';
        $message = 'Create a nutrition plan to activate smart adjustments.';
    } elseif (!$autoAdjust) {
        $status = 'disabled';
        $message = 'Smart adjustments are turned off for this plan.';
    } elseif ($latestWeight === null || $actualRate === null) {
        $status = 'insufficient_data';
        $message = 'Log at least two weigh-ins to calculate your personal trend.';
    } else {
        $cap = $currentCalories !== null
            ? min(500, max(150, $currentCalories * 0.15))
            : 500;
        $rawDelta = (($targetRate - $actualRate) * 7700) / 7;
        $deltaCalories = (int) (round(max(-$cap, min($cap, $rawDelta)) / 25) * 25);
        if (abs($deltaCalories) < 25) {
            $deltaCalories = 0;
        }

        if ($currentCalories === null) {
            $estimated = $latestWeight * 24 * nutrition_activity_factor($plan['activity_level'] ?? 'moderate');
            $estimated *= match ($goalKey) {
                'loss' => 0.85,
                'gain' => 1.10,
                'recomp' => 0.95,
                default => 1.0,
            };
            $suggestedCalories = (int) (round($estimated / 25) * 25);
        } else {
            $suggestedCalories = $currentCalories + $deltaCalories;
        }
        $suggestedCalories = max(1200, min(5000, $suggestedCalories));

        $lastAdjustedAt = $plan['last_adjusted_at'] ?? null;
        if (!empty($lastAdjustedAt) && !empty($latestAt) && strtotime($latestAt) <= strtotime((string) $lastAdjustedAt)) {
            $status = 'cooldown';
            $message = 'You already tuned this plan after your latest weigh-in. Log a new weigh-in for the next adjustment.';
        }

        if ($atGoal) {
            $status = 'at_goal';
            $message = 'You are at your goal weight. Keep your current targets or switch your goal to maintenance.';
        } elseif ($status === 'ready') {
            if ($deltaCalories === 0) {
                $message = 'Your weight trend is on target. No calorie change is needed right now.';
            } elseif ($deltaCalories > 0) {
                $message = 'Your trend is slower than target, so we suggest adding calories to keep progress sustainable.';
            } else {
                $message = 'Your trend is faster than target, so we suggest trimming calories to protect lean mass.';
            }
        }
    }

    $suggested = nutrition_macro_targets(
        $suggestedCalories === null ? null : (float) $suggestedCalories,
        $latestWeight,
        $goalKey
    );

    $macroChanged = false;
    foreach (['protein_g', 'carbs_g', 'fats_g'] as $key) {
        $old = $current[$key];
        $new = $suggested[$key];
        if ($old === null || $new === null || abs($old - $new) >= 5) {
            $macroChanged = true;
            break;
        }
    }
    $eligible = $status === 'ready' && ($deltaCalories !== 0 || $macroChanged);

    $weeksToGoal = null;
    if ($goalWeight !== null && $latestWeight !== null && $targetRate !== 0.0) {
        $weeksToGoal = round(abs($goalWeight - $latestWeight) / abs($targetRate), 1);
    }

    $daysSinceWeighIn = null;
    if (!empty($latestAt)) {
        $daysSinceWeighIn = (int) floor((time() - strtotime($latestAt)) / 86400);
        if ($daysSinceWeighIn < 0) {
            $daysSinceWeighIn = 0;
        }
    }

    return [
        'status' => $status,
        'eligible' => $eligible,
        'message' => $message,
        'goal' => nutrition_normalize_goal($plan['goal'] ?? 'Maintenance'),
        'goal_key' => $goalKey,
        'current' => $current,
        'suggested' => $suggested,
        'delta_calories' => $deltaCalories,
        'trend_kg_per_week' => $actualRate === null ? null : round($actualRate, 2),
        'target_kg_per_week' => round($targetRate, 2),
        'latest_weight_kg' => $latestWeight === null ? null : round($latestWeight, 1),
        'goal_weight_kg' => $goalWeight === null ? null : round($goalWeight, 1),
        'weigh_in_count' => $count,
        'days_since_weigh_in' => $daysSinceWeighIn,
        'weeks_to_goal' => $weeksToGoal,
        'last_adjusted_at' => $plan['last_adjusted_at'] ?? null,
    ];
}

function nutrition_normalize_date($date): string
{
    $value = trim((string) $date);
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
        [$year, $month, $day] = array_map('intval', explode('-', $value));
        if (checkdate($month, $day, $year)) {
            return $value;
        }
    }
    return date('Y-m-d');
}

function nutrition_normalize_datetime($value, string $fallbackDate): string
{
    $raw = trim((string) $value);
    if ($raw !== '') {
        $timestamp = strtotime($raw);
        if ($timestamp !== false) {
            return date('Y-m-d H:i:s', $timestamp);
        }
    }
    return $fallbackDate . ' ' . date('H:i:s');
}

function nutrition_valid_meal_type($mealType): string
{
    $normalized = strtolower(trim((string) $mealType));
    return in_array($normalized, ['breakfast', 'lunch', 'dinner', 'snack'], true)
        ? $normalized
        : 'snack';
}

function nutrition_public_food_row(array $row): array
{
    return [
        'id' => (int) ($row['id'] ?? 0),
        'plan_id' => isset($row['plan_id']) ? (int) $row['plan_id'] : null,
        'food_name' => (string) ($row['food_name'] ?? ''),
        'brand' => (string) ($row['brand'] ?? ''),
        'barcode' => (string) ($row['barcode'] ?? ''),
        'meal_type' => (string) ($row['meal_type'] ?? 'snack'),
        'serving_grams' => nutrition_round_or_null(nutrition_num($row['serving_grams'] ?? null)),
        'servings' => nutrition_round_or_null(nutrition_num($row['servings'] ?? null), 2) ?? 1,
        'calories' => nutrition_round_or_null(nutrition_num($row['calories'] ?? null)) ?? 0,
        'protein_g' => nutrition_round_or_null(nutrition_num($row['protein_g'] ?? null)) ?? 0,
        'carbs_g' => nutrition_round_or_null(nutrition_num($row['carbs_g'] ?? null)) ?? 0,
        'fats_g' => nutrition_round_or_null(nutrition_num($row['fats_g'] ?? null)) ?? 0,
        'image_url' => (string) ($row['image_url'] ?? ''),
        'logged_at' => (string) ($row['logged_at'] ?? ''),
    ];
}

/**
 * @return array{date: string, totals: array<string, float|int>, entries: array<int, array>}
 */
function nutrition_fetch_food_log(mysqli $conn, int $userId, string $date): array
{
    $stmt = $conn->prepare(
        "SELECT id, plan_id, food_name, brand, barcode, meal_type, serving_grams, servings,
                calories, protein_g, carbs_g, fats_g, image_url, logged_at
         FROM food_logs
         WHERE user_id = ? AND DATE(logged_at) = ?
         ORDER BY logged_at DESC, id DESC"
    );
    $entries = [];
    if ($stmt) {
        $stmt->bind_param('is', $userId, $date);
        $stmt->execute();
        $result = $stmt->get_result();
        while ($row = $result->fetch_assoc()) {
            $entries[] = nutrition_public_food_row($row);
        }
        $stmt->close();
    }

    $totals = [
        'calories' => 0.0,
        'protein_g' => 0.0,
        'carbs_g' => 0.0,
        'fats_g' => 0.0,
    ];
    foreach ($entries as $entry) {
        $totals['calories'] += (float) $entry['calories'];
        $totals['protein_g'] += (float) $entry['protein_g'];
        $totals['carbs_g'] += (float) $entry['carbs_g'];
        $totals['fats_g'] += (float) $entry['fats_g'];
    }
    foreach ($totals as $key => $value) {
        $totals[$key] = round($value, 1);
    }

    return ['date' => $date, 'totals' => $totals, 'entries' => $entries];
}

function nutrition_cache_product(mysqli $conn, array $product): bool
{
    $barcode = (string) ($product['barcode'] ?? '');
    if ($barcode === '') {
        return false;
    }
    $name = (string) ($product['name'] ?? 'Unknown product');
    $brand = (string) ($product['brand'] ?? '');
    $imageUrl = (string) ($product['image_url'] ?? '');
    $servingSize = (string) ($product['serving_size'] ?? '');
    $servingGrams = nutrition_num($product['serving_grams'] ?? null);
    $per100 = $product['per_100g'] ?? [];
    $calories = nutrition_num($per100['calories'] ?? null);
    $protein = nutrition_num($per100['protein_g'] ?? null);
    $carbs = nutrition_num($per100['carbs_g'] ?? null);
    $fats = nutrition_num($per100['fats_g'] ?? null);
    $source = (string) ($product['source'] ?? 'openfoodfacts');
    $now = date('Y-m-d H:i:s');

    $stmt = $conn->prepare(
        "INSERT INTO food_products
            (barcode, name, brand, image_url, serving_size, serving_grams,
             calories_100g, protein_100g, carbs_100g, fats_100g, source, fetched_at, updated_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE
            name = VALUES(name), brand = VALUES(brand), image_url = VALUES(image_url),
            serving_size = VALUES(serving_size), serving_grams = VALUES(serving_grams),
            calories_100g = VALUES(calories_100g), protein_100g = VALUES(protein_100g),
            carbs_100g = VALUES(carbs_100g), fats_100g = VALUES(fats_100g),
            source = VALUES(source), updated_at = VALUES(updated_at)"
    );
    if (!$stmt) {
        return false;
    }
    $stmt->bind_param(
        'sssssdddddsss',
        $barcode,
        $name,
        $brand,
        $imageUrl,
        $servingSize,
        $servingGrams,
        $calories,
        $protein,
        $carbs,
        $fats,
        $source,
        $now,
        $now
    );
    $ok = $stmt->execute();
    $stmt->close();
    return (bool) $ok;
}

function nutrition_public_product(array $row): array
{
    return [
        'barcode' => (string) ($row['barcode'] ?? ''),
        'name' => (string) ($row['name'] ?? ''),
        'brand' => (string) ($row['brand'] ?? ''),
        'image_url' => (string) ($row['image_url'] ?? ''),
        'serving_size' => (string) ($row['serving_size'] ?? ''),
        'serving_grams' => nutrition_round_or_null(nutrition_num($row['serving_grams'] ?? null)),
        'per_100g' => [
            'calories' => nutrition_round_or_null(nutrition_num($row['calories_100g'] ?? null)) ?? 0,
            'protein_g' => nutrition_round_or_null(nutrition_num($row['protein_100g'] ?? null)) ?? 0,
            'carbs_g' => nutrition_round_or_null(nutrition_num($row['carbs_100g'] ?? null)) ?? 0,
            'fats_g' => nutrition_round_or_null(nutrition_num($row['fats_100g'] ?? null)) ?? 0,
        ],
        'source' => (string) ($row['source'] ?? 'cache'),
    ];
}

function nutrition_fetch_cached_product(mysqli $conn, string $barcode): ?array
{
    $stmt = $conn->prepare('SELECT * FROM food_products WHERE barcode = ? LIMIT 1');
    if (!$stmt) {
        return null;
    }
    $stmt->bind_param('s', $barcode);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

/**
 * Fetches a product from OpenFoodFacts and normalizes it to per-100g values.
 *
 * @return array{success: bool, message?: string, not_found?: bool, product?: array}
 */
function nutrition_lookup_openfoodfacts(string $barcode): array
{
    $url = 'https://world.openfoodfacts.org/api/v2/product/'
        . rawurlencode($barcode)
        . '.json?fields=code,product_name,brands,image_front_small_url,serving_size,serving_quantity,nutriments';

    if (!function_exists('curl_init')) {
        return ['success' => false, 'message' => 'Barcode lookup is unavailable on this server.'];
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_HTTPHEADER => [
            'Accept: application/json',
            'User-Agent: FitX-Training-Club/1.0 (mobile nutrition lookup)',
        ],
    ]);
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $error = curl_error($ch);
    curl_close($ch);

    if ($body === false || $status === 0 || $status >= 500) {
        error_log('OpenFoodFacts lookup failed: ' . $error);
        return ['success' => false, 'message' => 'Barcode service is temporarily unavailable.'];
    }

    $data = json_decode((string) $body, true);
    if (!is_array($data) || (int) ($data['status'] ?? 0) !== 1 || empty($data['product'])) {
        return ['success' => false, 'not_found' => true, 'message' => 'Product not found. You can add it manually.'];
    }

    $product = $data['product'];
    $nutriments = is_array($product['nutriments'] ?? null) ? $product['nutriments'] : [];

    $calories = nutrition_num($nutriments['energy-kcal_100g'] ?? null);
    if ($calories === null) {
        $kilojoules = nutrition_num($nutriments['energy_100g'] ?? null);
        if ($kilojoules !== null) {
            $calories = $kilojoules / 4.184;
        }
    }
    $protein = nutrition_num($nutriments['proteins_100g'] ?? null);
    $carbs = nutrition_num($nutriments['carbohydrates_100g'] ?? null);
    $fats = nutrition_num($nutriments['fat_100g'] ?? null);

    $name = trim((string) ($product['product_name'] ?? ''));
    if ($name === '') {
        $name = 'Unknown product';
    }

    return [
        'success' => true,
        'product' => [
            'barcode' => $barcode,
            'name' => $name,
            'brand' => trim((string) ($product['brands'] ?? '')),
            'image_url' => (string) ($product['image_front_small_url'] ?? ''),
            'serving_size' => (string) ($product['serving_size'] ?? ''),
            'serving_grams' => nutrition_round_or_null(nutrition_num($product['serving_quantity'] ?? null)),
            'per_100g' => [
                'calories' => nutrition_round_or_null($calories) ?? 0,
                'protein_g' => nutrition_round_or_null($protein) ?? 0,
                'carbs_g' => nutrition_round_or_null($carbs) ?? 0,
                'fats_g' => nutrition_round_or_null($fats) ?? 0,
            ],
            'source' => 'openfoodfacts',
        ],
    ];
}
