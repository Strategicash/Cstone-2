<?php
header('Content-Type: application/json');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
require_once 'config.php';
require_once 'nutrition_helpers.php';

$authUser = auth_require_user($conn);
unset($authUser);

$barcode = trim((string) ($_GET['barcode'] ?? ''));
$barcode = preg_replace('/[^0-9A-Za-z\-\.]/', '', $barcode);
$refresh = isset($_GET['refresh']) && (int) $_GET['refresh'] === 1;

if (strlen($barcode) < 4 || strlen($barcode) > 64) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'A valid barcode is required.']);
    exit;
}

nutrition_ensure_schema($conn);

if (!$refresh) {
    $cached = nutrition_fetch_cached_product($conn, $barcode);
    if ($cached) {
        echo json_encode(['success' => true, 'product' => nutrition_public_product($cached)]);
        $conn->close();
        exit;
    }
}

$lookup = nutrition_lookup_openfoodfacts($barcode);
if (!empty($lookup['success']) && !empty($lookup['product'])) {
    nutrition_cache_product($conn, $lookup['product']);
    echo json_encode(['success' => true, 'product' => $lookup['product']]);
} else {
    echo json_encode([
        'success' => false,
        'not_found' => !empty($lookup['not_found']),
        'message' => $lookup['message'] ?? 'Product not found. You can add it manually.',
    ]);
}

$conn->close();
