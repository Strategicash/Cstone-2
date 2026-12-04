<?php

/**
 * Token-based authentication helpers for the FitX mobile/API layer.
 *
 * Tokens are random 256-bit values. Only their SHA-256 hash is stored in the
 * database, so a database leak cannot be used to impersonate members. The raw
 * token is returned to the client once (at login) and must be sent back as:
 *
 *     Authorization: Bearer <token>
 *
 * Web admin pages keep using the normal PHP session and are unaffected.
 */

const API_TOKEN_TTL_DAYS = 30;

function auth_ensure_token_schema(mysqli $conn): void
{
    if (defined('FITX_LIVE_POLL') && FITX_LIVE_POLL) {
        return;
    }
    static $ensured = false;
    if ($ensured) {
        return;
    }
    $ensured = true;

    $conn->query(
        "CREATE TABLE IF NOT EXISTS api_tokens (
            id BIGINT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            token_hash CHAR(64) NOT NULL,
            role VARCHAR(20) NOT NULL DEFAULT 'member',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            last_used_at DATETIME NULL DEFAULT NULL,
            expires_at DATETIME NOT NULL,
            UNIQUE KEY uniq_token_hash (token_hash),
            KEY idx_token_user (user_id),
            KEY idx_token_expires (expires_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );
}

/**
 * Issue a new bearer token for a user and return the raw token.
 */
function auth_issue_token(mysqli $conn, int $userId, string $role, int $ttlDays = API_TOKEN_TTL_DAYS): string
{
    auth_ensure_token_schema($conn);

    $token = bin2hex(random_bytes(32));
    $hash = hash('sha256', $token);
    $expiresAt = date('Y-m-d H:i:s', time() + ($ttlDays * 86400));

    $stmt = $conn->prepare("INSERT INTO api_tokens (user_id, token_hash, role, expires_at) VALUES (?, ?, ?, ?)");
    $stmt->bind_param("isss", $userId, $hash, $role, $expiresAt);
    $stmt->execute();
    $stmt->close();

    // Opportunistic cleanup of tokens that can no longer authenticate.
    $conn->query("DELETE FROM api_tokens WHERE expires_at < NOW()");

    return $token;
}

/**
 * Extract the raw bearer token from the request headers.
 */
function auth_bearer_token(): ?string
{
    $header = '';

    if (!empty($_SERVER['HTTP_AUTHORIZATION'])) {
        $header = trim((string) $_SERVER['HTTP_AUTHORIZATION']);
    } elseif (!empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
        $header = trim((string) $_SERVER['REDIRECT_HTTP_AUTHORIZATION']);
    } elseif (function_exists('getallheaders')) {
        foreach (getallheaders() as $name => $value) {
            if (strcasecmp((string) $name, 'Authorization') === 0) {
                $header = trim((string) $value);
                break;
            }
        }
    } elseif (function_exists('apache_request_headers')) {
        foreach (apache_request_headers() as $name => $value) {
            if (strcasecmp((string) $name, 'Authorization') === 0) {
                $header = trim((string) $value);
                break;
            }
        }
    }

    if ($header !== '' && preg_match('/^\s*Bearer\s+(\S+)\s*$/i', $header, $matches)) {
        return $matches[1];
    }

    return null;
}

/**
 * Validate the bearer token and return the authenticated user, or null.
 *
 * @return array{id:int, role:string, full_name:string, email:string}|null
 */
function auth_authenticate(mysqli $conn): ?array
{
    $token = auth_bearer_token();
    if ($token === null || $token === '') {
        return null;
    }

    auth_ensure_token_schema($conn);

    $hash = hash('sha256', $token);
    $stmt = $conn->prepare(
        "SELECT t.id AS token_id, t.user_id, u.role, u.full_name, u.email
         FROM api_tokens t
         INNER JOIN users u ON u.id = t.user_id
         WHERE t.token_hash = ? AND t.expires_at > NOW()
         LIMIT 1"
    );
    if (!$stmt) {
        return null;
    }
    $stmt->bind_param("s", $hash);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row) {
        return null;
    }

    $touch = $conn->prepare("UPDATE api_tokens SET last_used_at = NOW() WHERE id = ?");
    if ($touch) {
        $tokenId = (int) $row['token_id'];
        $touch->bind_param("i", $tokenId);
        $touch->execute();
        $touch->close();
    }

    return [
        'id' => (int) $row['user_id'],
        'role' => (string) $row['role'],
        'full_name' => (string) $row['full_name'],
        'email' => (string) $row['email'],
    ];
}

/**
 * Require a valid bearer token for the current request, or send 401 JSON.
 *
 * @return array{id:int, role:string, full_name:string, email:string}
 */
function auth_require_user(mysqli $conn): array
{
    $user = auth_authenticate($conn);
    if ($user === null) {
        http_response_code(401);
        header('Content-Type: application/json');
        echo json_encode([
            'success' => false,
            'message' => 'Unauthorized. Please log in again.',
        ]);
        exit;
    }
    return $user;
}

/**
 * Resolve which user an API request may act on.
 *
 * Members can only ever act on their own account, regardless of any user_id
 * sent by the client. Admins/coaches may target another member explicitly.
 */
function auth_resolve_user_id(array $authUser, $requestedId = null): int
{
    $requestedId = (int) $requestedId;
    $role = $authUser['role'] ?? '';

    if ($requestedId > 0 && ($role === 'admin' || $role === 'coach')) {
        return $requestedId;
    }

    return (int) $authUser['id'];
}
