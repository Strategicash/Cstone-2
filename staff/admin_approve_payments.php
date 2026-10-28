<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../membership_helpers.php';
require_once __DIR__ . '/guard.php';
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    header('Location: ../index.php'); exit;
}

ensure_membership_schema($conn);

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

    $stmt = $conn->prepare("SELECT id, user_id, description, amount, plan_id, plan_duration_days FROM payments WHERE id = ? AND status = 'pending' LIMIT 1");
    $stmt->bind_param("i", $payment_id);
    $stmt->execute();
    $payment = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if ($payment) {
        $duration_days = membership_resolve_payment_days($conn, $payment, payment_plan_days($payment['description'], (float)$payment['amount']));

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

    header('Location: admin_approve_payments.php?approved=1');
    exit;
}

$pending = $conn->query("SELECT p.id, p.description, p.amount, p.reference_number, p.proof_file, p.paid_at, p.plan_id, p.plan_duration_days, u.full_name, u.email FROM payments p JOIN users u ON p.user_id = u.id WHERE p.status = 'pending' ORDER BY p.paid_at ASC");
?>
<!DOCTYPE html>
<html>
<head>
  <title>Approve Payments</title>
  <style>
    body { font-family: sans-serif; max-width: 800px; margin: 40px auto; }
    .card { border: 1px solid #ccc; border-radius: 8px; padding: 16px; margin-bottom: 16px; }
    .card img { max-width: 200px; display: block; margin: 10px 0; }
    select, button { padding: 8px; font-size: 14px; }
    button { background: #2e7d32; color: white; border: none; cursor: pointer; border-radius: 4px; }
    .badge { display: inline-block; background: #e8f5e9; color: #2e7d32; border-radius: 4px; padding: 6px 10px; font-size: 13px; font-weight: 600; }
    .ref { font-family: monospace; background: #f0f0f0; padding: 4px 8px; border-radius: 4px; }
  </style>
</head>
<body>
  <h2>Pending Payments</h2>
  <?php if (isset($_GET['approved'])): ?><p style="color:green">Payment approved.</p><?php endif; ?>

  <?php if ($pending->num_rows === 0): ?>
    <p>No pending payments.</p>
  <?php endif; ?>

  <?php while ($p = $pending->fetch_assoc()): ?>
    <?php
      $proof = (string)($p['proof_file'] ?? '');
      $proof_base = (strpos($proof, 'uploads/') === false) ? 'uploads/proofs/' . $proof : $proof;
      $proof_path = (strpos($proof_base, 'http') === 0) ? $proof_base : '../' . $proof_base;
      $pending_days = membership_resolve_payment_days($conn, $p, payment_plan_days($p['description'], (float)$p['amount']));
    ?>
    <div class="card">
      <strong><?= htmlspecialchars($p['full_name']) ?></strong> (<?= htmlspecialchars($p['email']) ?>)<br>
      <?= htmlspecialchars($p['description']) ?> — ₱<?= number_format($p['amount'], 2) ?><br>
      Reference #: <span class="ref"><?= htmlspecialchars($p['reference_number'] ?? 'none') ?></span><br>
      <?php if ($p['proof_file']): ?>
        <a href="<?= htmlspecialchars($proof_path) ?>" target="_blank">
          <img src="<?= htmlspecialchars($proof_path) ?>" alt="Proof">
        </a>
      <?php endif; ?>

      <form method="POST" style="margin-top:10px;">
        <input type="hidden" name="payment_id" value="<?= (int)$p['id'] ?>">
        <span class="badge" title="Duration is set automatically from the member's purchased plan"><?= htmlspecialchars(payment_plan_label($pending_days)) ?></span>
        <button type="submit">Approve</button>
      </form>
    </div>
  <?php endwhile; ?>
</body>
</html>