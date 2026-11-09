<?php
header('Content-Type: application/json');
require_once 'config.php';
require_once 'auth.php';

$authUser = auth_require_user($conn);
$user_id = auth_resolve_user_id($authUser, $_GET['user_id'] ?? null);
$limit = intval($_GET['limit'] ?? 30);
if ($limit <= 0 || $limit > 200) {
    $limit = 30;
}

// Only granted visits, newest first. checked_out_at is NULL while the member is still inside.
$conn->query("SET time_zone = '+08:00'");

$stmt = $conn->prepare("
    SELECT id,
           DATE_FORMAT(checked_in_at, '%Y-%m-%dT%H:%i:%s+08:00') AS checked_in_at,
           DATE_FORMAT(checked_out_at, '%Y-%m-%dT%H:%i:%s+08:00') AS checked_out_at,
           method,
           TIMESTAMPDIFF(MINUTE, checked_in_at, checked_out_at) AS minutes_stayed
    FROM access_logs
    WHERE user_id = ? AND access_granted = 1
    ORDER BY checked_in_at DESC
    LIMIT ?
");
$stmt->bind_param("ii", $user_id, $limit);
$stmt->execute();
$result = $stmt->get_result();

$checkins = [];
while ($row = $result->fetch_assoc()) {
    $checkins[] = $row;
}

echo json_encode(['success' => true, 'checkins' => $checkins]);

$stmt->close();
$conn->close();