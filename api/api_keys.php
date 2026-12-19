<?php
/**
 * TikTak - Professor API Key Management Endpoint
 * Strictly restricted to active browser sessions (cannot be called with an API key).
 */

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/ApiKeys.php';

if (!is_session_logged_in()) {
    http_response_code(401);
    echo json_encode([
        'success' => false,
        'error' => 'Unauthorized. API keys can only be managed from a logged-in teacher browser session.'
    ]);
    exit;
}

$user = current_user();
$userId = (string)($user['id'] ?? '');
$pdo = get_db_connection();

$raw = file_get_contents('php://input');
$input = json_decode($raw ?: '', true);
if (!is_array($input)) {
    $input = $_POST;
}

$action = $input['action'] ?? ($_GET['action'] ?? 'list');

if ($action === 'list') {
    $keys = ApiKeys::listKeys($pdo, $userId);
    echo json_encode([
        'success' => true,
        'keys' => $keys,
        'base_url' => get_base_url(),
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'POST method required.']);
    exit;
}

if ($action === 'create') {
    $label = trim((string)($input['label'] ?? 'Antigravity Agent'));
    $res = ApiKeys::generateKey($pdo, $user, $label);
    if (!$res['success']) {
        http_response_code(500);
        echo json_encode($res);
        exit;
    }

    echo json_encode([
        'success' => true,
        'key' => $res['key'],
        'base_url' => get_base_url(),
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'revoke') {
    $keyId = trim((string)($input['id'] ?? ''));
    if ($keyId === '') {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Missing key id.']);
        exit;
    }

    $ok = ApiKeys::revokeKey($pdo, $keyId, $userId);
    if (!$ok) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'API key not found or already revoked.']);
        exit;
    }

    echo json_encode([
        'success' => true,
        'revoked_id' => $keyId,
    ]);
    exit;
}

http_response_code(400);
echo json_encode(['success' => false, 'error' => 'Invalid action. Supported: list, create, revoke.']);
