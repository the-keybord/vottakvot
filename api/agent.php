<?php
/**
 * TikTak - Unified Agent REST API
 * Enables AI coding agents and CLI tools to authenticate via Bearer API Key
 * and create, inspect, update, deploy micro-hosting projects, and upload files.
 */

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/ApiKeys.php';
require_once __DIR__ . '/../includes/MinioClient.php';
require_once __DIR__ . '/../includes/GithubSync.php';

function agent_json(array $data, int $statusCode = 200): void {
    http_response_code($statusCode);
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function agent_compute_expiry(?string $preset, ?string $customExpiry = null): ?string {
    $preset = $preset ?: 'never';
    $now = time();
    switch ($preset) {
        case '1h': return date('Y-m-d H:i:s', $now + 3600);
        case '6h': return date('Y-m-d H:i:s', $now + 21600);
        case '24h': return date('Y-m-d H:i:s', $now + 86400);
        case '3d': return date('Y-m-d H:i:s', $now + (86400 * 3));
        case '7d': return date('Y-m-d H:i:s', $now + (86400 * 7));
        case '30d': return date('Y-m-d H:i:s', $now + (86400 * 30));
        case 'custom':
            if (!empty($customExpiry)) {
                $ts = strtotime($customExpiry);
                if ($ts !== false) return date('Y-m-d H:i:s', $ts);
            }
            return null;
        case 'never':
        default:
            return null;
    }
}

function agent_clean_links(array $links): array {
    $clean = [];
    foreach ($links as $lnk) {
        if (!is_array($lnk)) continue;
        $lTitle = trim((string)($lnk['title'] ?? ''));
        $lUrl = trim((string)($lnk['url'] ?? ''));
        if ($lTitle === '' && $lUrl === '') continue;
        if ($lTitle === '') $lTitle = $lUrl;
        if ($lUrl !== '') {
            if (is_valid_resource_code(strtoupper($lUrl))) {
                $lUrl = '/code=' . strtoupper($lUrl);
            } elseif (preg_match('/^code=(.+)$/i', $lUrl, $m) && is_valid_resource_code(strtoupper($m[1]))) {
                $lUrl = '/code=' . strtoupper($m[1]);
            } elseif (!preg_match('~^(https?://|/|#)~i', $lUrl)) {
                $lUrl = 'https://' . $lUrl;
            }
        }
        $clean[] = ['title' => $lTitle, 'url' => $lUrl];
    }
    return $clean;
}

function agent_clean_cards(array $cards): array {
    $clean = [];
    foreach ($cards as $idx => $card) {
        if (!is_array($card)) continue;
        $cTitle = trim((string)($card['title'] ?? ''));
        $cUrl = trim((string)($card['url'] ?? ''));
        if ($cTitle === '' && $cUrl === '') continue;
        if ($cUrl !== '') {
            if (is_valid_resource_code(strtoupper($cUrl))) {
                $cUrl = '/code=' . strtoupper($cUrl);
            } elseif (preg_match('/^code=(.+)$/i', $cUrl, $m) && is_valid_resource_code(strtoupper($m[1]))) {
                $cUrl = '/code=' . strtoupper($m[1]);
            } elseif (!preg_match('~^(https?://|/|#)~i', $cUrl)) {
                $cUrl = 'https://' . $cUrl;
            }
        }
        $clean[] = [
            'id' => trim((string)($card['id'] ?? ('card_' . ($idx + 1) . '_' . substr(md5(uniqid('', true)), 0, 6)))),
            'title' => $cTitle !== '' ? $cTitle : 'Resource ' . ($idx + 1),
            'url' => $cUrl,
            'icon' => trim((string)($card['icon'] ?? '🔗')),
            'color' => trim((string)($card['color'] ?? '#6366f1')),
            'desc' => trim((string)($card['desc'] ?? '')),
        ];
    }
    return $clean;
}

function agent_user_owns(array $resource, string $userId): bool {
    $ownerId = (string)($resource['user_id'] ?? '');
    if ($ownerId === '' || $ownerId === $userId) {
        return true;
    }
    // Handle legacy prof numeric ID '1' vs PocketBase ID 'tyoun07mmiuck1b'
    $profIds = ['1', 'tyoun07mmiuck1b'];
    if (in_array($ownerId, $profIds, true) && in_array($userId, $profIds, true)) {
        return true;
    }
    return false;
}

function agent_find_owned_resource($pdo, string $userId, string $code = '', string $id = ''): ?array {
    $resource = null;
    if ($code !== '') {
        $stmt = $pdo->prepare("SELECT * FROM resources WHERE code = ? LIMIT 1");
        $stmt->execute([strtoupper(trim($code))]);
        $resource = $stmt->fetch();
    } elseif ($id !== '') {
        $stmt = $pdo->prepare("SELECT * FROM resources WHERE id = ? AND user_id = ? LIMIT 1");
        $stmt->execute([$id, $userId]);
        $resource = $stmt->fetch();
    }
    if (!$resource || !agent_user_owns($resource, $userId)) {
        return null;
    }
    return $resource;
}

function agent_format_resource(array $r, string $baseUrl, bool $detailed = false, $pdo = null): array {
    $code = (string)$r['code'];
    $type = (string)$r['type'];
    $exp = format_expiry_status($r['expires_at'] ?? null);

    $item = [
        'id' => (string)$r['id'],
        'code' => $code,
        'title' => (string)($r['title'] ?? ''),
        'type' => $type,
        'url' => $baseUrl . '/code=' . $code,
        'direct_url' => $baseUrl . '/' . $code,
        'visits_count' => (int)($r['visits_count'] ?? 0),
        'expires_at' => $r['expires_at'] ?? null,
        'is_expired' => $exp['is_expired'],
        'expiry_label' => $exp['label'],
        'created_at' => $r['created_at'] ?? null,
        'updated_at' => $r['updated_at'] ?? null,
    ];

    if ($type === 'hosting') {
        $item['site_url'] = $baseUrl . '/sites/' . $code . '/';
    }

    if ($detailed) {
        if ($type === 'redirect') {
            $item['content_link'] = (string)($r['content_link'] ?? '');
        } elseif ($type === 'text') {
            $item['content_text'] = (string)($r['content_text'] ?? '');
        } elseif ($type === 'links') {
            $item['links'] = json_decode($r['content_text'] ?? '[]', true) ?: [];
        } elseif ($type === 'hosting') {
            $item['site_summary'] = get_site_summary($code);
            $ghRaw = GithubSync::decodeConfig($r['content_link'] ?? '');
            $item['github_config'] = GithubSync::maskConfigForUi($ghRaw, $code, $baseUrl);
        } elseif ($type === 'course') {
            $cData = json_decode($r['content_text'] ?? '', true);
            $item['cards'] = (is_array($cData) && isset($cData['cards']) && is_array($cData['cards'])) ? $cData['cards'] : [];
            if ($pdo) {
                $fStmt = $pdo->prepare("SELECT * FROM resource_files WHERE resource_id = ? ORDER BY upload_date DESC, uploaded_at DESC");
                $fStmt->execute([$r['id']]);
                $item['files'] = array_map(function ($f) use ($baseUrl) {
                    return [
                        'id' => (string)$f['id'],
                        'filename' => $f['stored_filename'],
                        'original_filename' => $f['original_filename'],
                        'size' => (int)$f['file_size'],
                        'size_formatted' => format_file_size((int)$f['file_size']),
                        'is_pinned' => !empty($f['is_pinned']),
                        'upload_date' => $f['upload_date'],
                        'download_url' => $baseUrl . '/api/files.php?action=download&file_id=' . $f['id'],
                    ];
                }, $fStmt->fetchAll() ?: []);
            }
        } elseif ($type === 'files' && $pdo) {
            $fStmt = $pdo->prepare("SELECT * FROM resource_files WHERE resource_id = ? ORDER BY upload_date DESC, uploaded_at DESC");
            $fStmt->execute([$r['id']]);
            $item['files'] = array_map(function ($f) use ($baseUrl) {
                return [
                    'id' => (string)$f['id'],
                    'filename' => $f['stored_filename'],
                    'original_filename' => $f['original_filename'],
                    'size' => (int)$f['file_size'],
                    'size_formatted' => format_file_size((int)$f['file_size']),
                    'is_pinned' => !empty($f['is_pinned']),
                    'upload_date' => $f['upload_date'],
                    'download_url' => $baseUrl . '/api/files.php?action=download&file_id=' . $f['id'],
                ];
            }, $fStmt->fetchAll() ?: []);
        }
    }

    return $item;
}

function agent_default_title(string $type, string $code, string $contentLink = ''): string {
    switch ($type) {
        case 'redirect': return parse_url($contentLink, PHP_URL_HOST) ?: 'Redirect Link';
        case 'text': return 'Shared Note ' . $code;
        case 'hosting': return 'Micro Site ' . $code;
        case 'links': return 'Link List ' . $code;
        case 'course': return 'Course Hub ' . $code;
        case 'files':
        default: return 'File Console ' . $code;
    }
}

function agent_bool(mixed $val): bool {
    if (is_bool($val)) return $val;
    if (is_int($val)) return $val !== 0;
    $s = strtolower(trim((string)$val));
    return in_array($s, ['1', 'true', 'yes', 'on'], true);
}

// Parse request body (JSON or multipart/form-data)
$contentType = $_SERVER['CONTENT_TYPE'] ?? '';
$input = [];
if (stripos($contentType, 'application/json') !== false) {
    $decoded = json_decode(file_get_contents('php://input') ?: '', true);
    if (is_array($decoded)) {
        $input = $decoded;
    }
} else {
    $raw = file_get_contents('php://input');
    $decoded = json_decode($raw ?: '', true);
    if (is_array($decoded)) {
        $input = array_merge($_POST, $decoded);
    } else {
        $input = $_POST;
    }
}

$action = trim((string)($_GET['action'] ?? ($input['action'] ?? '')));
$baseUrl = get_base_url();

// ============================================================================
// Public Action: schema (Self-describing API metadata)
// ============================================================================
if ($action === 'schema') {
    agent_json([
        'success' => true,
        'api' => 'TikTak Agent REST API',
        'version' => '1.0',
        'base_url' => $baseUrl,
        'auth' => 'Authorization: Bearer tk_live_... (or X-API-Key header)',
        'code_rules' => [
            'default_length' => CODE_DEFAULT_LENGTH,
            'min_length' => CODE_MIN_LENGTH,
            'max_length' => CODE_MAX_LENGTH,
            'pattern' => '^[A-Z0-9](?:[A-Z0-9-]*[A-Z0-9])?$',
        ],
        'resource_types' => ['hosting', 'redirect', 'text', 'links', 'files', 'course'],
        'actions' => [
            'schema', 'whoami', 'list_resources', 'get_resource',
            'create_resource', 'update_resource', 'delete_resource',
            'deploy_site', 'site_file', 'upload_files', 'delete_file',
        ],
    ]);
}

// ============================================================================
// Authenticate Request (Bearer API Key or active teacher browser session)
// ============================================================================
$pdo = get_db_connection();
$apiUser = ApiKeys::authenticateRequest($pdo);
if ($apiUser !== null) {
    set_api_user($apiUser);
}

if (!is_logged_in()) {
    agent_json([
        'success' => false,
        'error' => 'Unauthorized. Provide a valid Authorization: Bearer <api_key> header.'
    ], 401);
}

$user = current_user();
$userId = (string)$user['id'];

// ============================================================================
// Action: whoami
// ============================================================================
if ($action === 'whoami' || $action === '') {
    agent_json([
        'success' => true,
        'user' => [
            'id' => $userId,
            'username' => $user['username'],
            'name' => $user['name'],
            'auth_type' => $user['auth_type'] ?? 'api_key',
            'key_label' => $user['key_label'] ?? null,
        ],
        'base_url' => $baseUrl,
        'code_rules' => [
            'default_length' => CODE_DEFAULT_LENGTH,
            'min_length' => CODE_MIN_LENGTH,
            'max_length' => CODE_MAX_LENGTH,
        ],
        'resource_types' => ['hosting', 'redirect', 'text', 'links', 'files', 'course'],
    ]);
}

// ============================================================================
// Action: list_resources
// ============================================================================
if ($action === 'list_resources') {
    $typeFilter = strtolower(trim((string)($_GET['type'] ?? ($input['type'] ?? ''))));
    $search = strtolower(trim((string)($_GET['search'] ?? ($input['search'] ?? ''))));

    $stmt = $pdo->prepare("SELECT * FROM resources WHERE user_id = ? ORDER BY created_at DESC");
    $stmt->execute([$userId]);
    $rows = $stmt->fetchAll() ?: [];

    $items = [];
    foreach ($rows as $r) {
        if ($typeFilter !== '' && strtolower((string)$r['type']) !== $typeFilter) {
            continue;
        }
        if ($search !== '') {
            $haystack = strtolower(($r['code'] ?? '') . ' ' . ($r['title'] ?? ''));
            if (strpos($haystack, $search) === false) {
                continue;
            }
        }
        $items[] = agent_format_resource($r, $baseUrl, false);
    }

    agent_json([
        'success' => true,
        'count' => count($items),
        'resources' => $items,
    ]);
}

// ============================================================================
// Action: get_resource
// ============================================================================
if ($action === 'get_resource') {
    $code = strtoupper(trim((string)($_GET['code'] ?? ($input['code'] ?? ''))));
    $id = trim((string)($_GET['id'] ?? ($input['id'] ?? '')));

    if ($code === '' && $id === '') {
        agent_json(['success' => false, 'error' => 'Provide code or id.'], 400);
    }

    $resource = agent_find_owned_resource($pdo, $userId, $code, $id);
    if (!$resource) {
        agent_json(['success' => false, 'error' => 'Resource not found or access denied.'], 404);
    }

    agent_json([
        'success' => true,
        'resource' => agent_format_resource($resource, $baseUrl, true, $pdo),
    ]);
}

// ============================================================================
// Action: create_resource
// ============================================================================
if ($action === 'create_resource') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        agent_json(['success' => false, 'error' => 'POST method required.'], 405);
    }

    $rawCode = trim((string)($input['code'] ?? ''));
    $title = trim((string)($input['title'] ?? ''));
    $rawType = strtolower(trim((string)($input['type'] ?? 'hosting')));
    $validTypes = ['redirect', 'text', 'files', 'hosting', 'links', 'course'];
    if (!in_array($rawType, $validTypes, true)) {
        agent_json(['success' => false, 'error' => 'Invalid resource type. Must be one of: ' . implode(', ', $validTypes)], 400);
    }
    $type = $rawType;
    $ifExists = strtolower(trim((string)($input['if_exists'] ?? 'error')));
    $contentLink = trim((string)($input['content_link'] ?? ($input['url'] ?? '')));
    $contentText = (string)($input['content_text'] ?? ($input['text'] ?? ''));
    $expiryPreset = (string)($input['expiry_preset'] ?? 'never');
    $customExpiry = $input['custom_expiry'] ?? null;

    $existingResource = null;
    if ($rawCode === '') {
        $code = generate_unique_code($pdo);
    } else {
        $code = strtoupper($rawCode);
        if (!is_valid_resource_code($code)) {
            agent_json([
                'success' => false,
                'error' => 'Access code must be ' . CODE_MIN_LENGTH . '–' . CODE_MAX_LENGTH . ' characters using only uppercase letters (A–Z), numbers (0–9), and internal dashes (-).'
            ], 400);
        }
        if (is_reserved_resource_code($code)) {
            agent_json(['success' => false, 'error' => "Access code '{$code}' is reserved by the system."], 400);
        }
        $checkStmt = $pdo->prepare("SELECT * FROM resources WHERE code = ? LIMIT 1");
        $checkStmt->execute([$code]);
        $found = $checkStmt->fetch();
        if ($found) {
            if ($ifExists === 'update' && agent_user_owns($found, $userId)) {
                $existingResource = $found;
            } else {
                agent_json(['success' => false, 'error' => "Access code '{$code}' is already taken."], 409);
            }
        }
    }

    // Prepare type-specific content
    if ($type === 'redirect') {
        if ($contentLink === '') {
            agent_json(['success' => false, 'error' => 'Destination URL (content_link or url) is required for redirect resources.'], 400);
        }
        if (!preg_match('~^https?://~i', $contentLink)) {
            $contentLink = 'https://' . $contentLink;
        }
    } elseif ($type === 'text') {
        if (trim($contentText) === '') {
            agent_json(['success' => false, 'error' => 'Text content (content_text or text) cannot be empty.'], 400);
        }
    } elseif ($type === 'hosting') {
        $siteDir = ensure_site_dir($code);
        $ghEnabled = agent_bool($input['github_enabled'] ?? false);
        $ghRepoInput = trim((string)($input['github_repo'] ?? ''));
        if ($ghEnabled && $ghRepoInput !== '') {
            $ghConfig = GithubSync::parseRepoInput(
                $ghRepoInput,
                trim((string)($input['github_branch'] ?? '')),
                trim((string)($input['github_subdir'] ?? ''))
            );
            if (!$ghConfig) {
                agent_json(['success' => false, 'error' => 'Invalid GitHub repository format.'], 400);
            }
            $ghConfig['enabled'] = true;
            $ghConfig['code'] = $code;
            $ghToken = trim((string)($input['github_token'] ?? ''));
            if ($ghToken !== '') $ghConfig['token'] = $ghToken;
            $ghConfig['webhook_secret'] = bin2hex(random_bytes(16));
            $syncRes = GithubSync::syncToDirectory($ghConfig, $siteDir);
            if (!$syncRes['success']) {
                agent_json(['success' => false, 'error' => $syncRes['error'] ?? 'GitHub sync failed.'], 500);
            }
            $ghConfig['last_synced_at'] = $syncRes['synced_at'];
            $contentLink = json_encode($ghConfig, JSON_UNESCAPED_SLASHES);
            if ($title === '') $title = $ghConfig['owner'] . '/' . $ghConfig['repo'];
        } elseif (!$existingResource && !agent_bool($input['skip_default_index'] ?? false)) {
            $indexContent = trim($contentText) !== '' ? $contentText : get_default_site_template($code, $title);
            $indexPath = safe_site_path($code, 'index.php');
            if ($indexPath) {
                file_put_contents($indexPath, $indexContent);
            }
        }
    } elseif ($type === 'links') {
        $links = [];
        if (isset($input['links']) && is_array($input['links'])) {
            $links = $input['links'];
        } elseif (trim($contentText) !== '') {
            $dec = json_decode($contentText, true);
            if (is_array($dec)) $links = $dec;
        }
        $contentText = json_encode(agent_clean_links($links), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    } elseif ($type === 'course') {
        $cards = [];
        if (isset($input['cards']) && is_array($input['cards'])) {
            $cards = agent_clean_cards($input['cards']);
        } elseif (trim($contentText) !== '') {
            $dec = json_decode($contentText, true);
            if (is_array($dec) && isset($dec['cards']) && is_array($dec['cards'])) {
                $cards = agent_clean_cards($dec['cards']);
            }
        }
        $contentText = json_encode(['cards' => $cards, 'updated_at' => date('Y-m-d H:i:s')], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    if ($title === '') {
        $title = $existingResource ? ($existingResource['title'] ?? agent_default_title($type, $code, $contentLink)) : agent_default_title($type, $code, $contentLink);
    }

    if ($existingResource) {
        $update = $pdo->prepare("UPDATE resources SET code = ?, title = ?, content_link = ?, content_text = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ? AND user_id = ?");
        $update->execute([$code, $title, $contentLink, $contentText, $existingResource['id'], $userId]);
        $fresh = agent_find_owned_resource($pdo, $userId, $code);
        agent_json([
            'success' => true,
            'created' => false,
            'updated' => true,
            'resource' => $fresh ? agent_format_resource($fresh, $baseUrl, true, $pdo) : ['code' => $code, 'url' => $baseUrl . '/code=' . $code],
        ]);
    }

    $expiresAt = agent_compute_expiry($expiryPreset, is_string($customExpiry) ? $customExpiry : null);
    $insert = $pdo->prepare("INSERT INTO resources (user_id, code, title, type, content_link, content_text, expires_at) VALUES (?, ?, ?, ?, ?, ?, ?)");
    $insert->execute([$userId, $code, $title, $type, $contentLink, $contentText, $expiresAt]);

    $fresh = agent_find_owned_resource($pdo, $userId, $code);
    agent_json([
        'success' => true,
        'created' => true,
        'resource' => $fresh ? agent_format_resource($fresh, $baseUrl, true, $pdo) : [
            'id' => (string)$pdo->lastInsertId(),
            'code' => $code,
            'title' => $title,
            'type' => $type,
            'url' => $baseUrl . '/code=' . $code,
            'direct_url' => $baseUrl . '/' . $code,
            'site_url' => $type === 'hosting' ? $baseUrl . '/sites/' . $code . '/' : null,
        ],
    ], 201);
}

// ============================================================================
// Action: update_resource
// ============================================================================
if ($action === 'update_resource') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        agent_json(['success' => false, 'error' => 'POST method required.'], 405);
    }

    $code = strtoupper(trim((string)($input['code'] ?? '')));
    $id = trim((string)($input['id'] ?? ''));
    $existingRes = agent_find_owned_resource($pdo, $userId, $code, $id);
    if (!$existingRes) {
        agent_json(['success' => false, 'error' => 'Resource not found or access denied.'], 404);
    }

    $resId = (string)$existingRes['id'];
    $oldCode = (string)$existingRes['code'];
    $finalCode = $oldCode;
    $type = (string)$existingRes['type'];

    $newCode = strtoupper(trim((string)($input['new_code'] ?? '')));
    if ($newCode !== '' && $newCode !== $oldCode) {
        if (!is_valid_resource_code($newCode)) {
            agent_json([
                'success' => false,
                'error' => 'Access code must be ' . CODE_MIN_LENGTH . '–' . CODE_MAX_LENGTH . ' characters using only uppercase letters (A–Z), numbers (0–9), and internal dashes (-).'
            ], 400);
        }
        if (is_reserved_resource_code($newCode)) {
            agent_json(['success' => false, 'error' => "Access code '{$newCode}' is reserved by the system."], 400);
        }
        $check = $pdo->prepare("SELECT id FROM resources WHERE code = ? AND id != ? LIMIT 1");
        $check->execute([$newCode, $resId]);
        if ($check->fetch()) {
            agent_json(['success' => false, 'error' => "Access code '{$newCode}' is already taken."], 409);
        }

        if ($type === 'hosting') {
            if (!rename_site_directory($oldCode, $newCode)) {
                agent_json(['success' => false, 'error' => "Failed to rename site folder from '{$oldCode}' to '{$newCode}'."], 500);
            }
        }
        rename_resource_storage($oldCode, $newCode, $resId, $pdo);
        $finalCode = $newCode;
    }

    $title = array_key_exists('title', $input) ? trim((string)$input['title']) : (string)$existingRes['title'];
    $contentLink = (string)($existingRes['content_link'] ?? '');
    $contentText = (string)($existingRes['content_text'] ?? '');

    if ($type === 'hosting') {
        $savedConfig = GithubSync::decodeConfig($contentLink);
        if ($savedConfig) {
            $savedConfig['code'] = $finalCode;
            $contentLink = json_encode($savedConfig, JSON_UNESCAPED_SLASHES);
        }
    } elseif ($type === 'redirect' && (array_key_exists('content_link', $input) || array_key_exists('url', $input))) {
        $contentLink = trim((string)($input['content_link'] ?? ($input['url'] ?? '')));
        if ($contentLink !== '' && !preg_match('~^https?://~i', $contentLink)) {
            $contentLink = 'https://' . $contentLink;
        }
    } elseif ($type === 'text' && (array_key_exists('content_text', $input) || array_key_exists('text', $input))) {
        $contentText = (string)($input['content_text'] ?? ($input['text'] ?? ''));
    } elseif ($type === 'links' && isset($input['links']) && is_array($input['links'])) {
        $contentText = json_encode(agent_clean_links($input['links']), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    } elseif ($type === 'course' && isset($input['cards']) && is_array($input['cards'])) {
        $contentText = json_encode([
            'cards' => agent_clean_cards($input['cards']),
            'updated_at' => date('Y-m-d H:i:s'),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    $update = $pdo->prepare("UPDATE resources SET code = ?, title = ?, content_link = ?, content_text = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ? AND user_id = ?");
    $update->execute([$finalCode, $title, $contentLink, $contentText, $resId, $userId]);

    // Optional expiry update or extension
    if (isset($input['extend_hours']) && (int)$input['extend_hours'] > 0) {
        $hours = (int)$input['extend_hours'];
        $baseTime = time();
        if (!empty($existingRes['expires_at']) && strtotime($existingRes['expires_at']) > $baseTime) {
            $baseTime = strtotime($existingRes['expires_at']);
        }
        $newExp = date('Y-m-d H:i:s', $baseTime + ($hours * 3600));
        $pdo->prepare("UPDATE resources SET expires_at = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ? AND user_id = ?")
            ->execute([$newExp, $resId, $userId]);
    } elseif (array_key_exists('expiry_preset', $input)) {
        $newExp = agent_compute_expiry((string)$input['expiry_preset'], isset($input['custom_expiry']) ? (string)$input['custom_expiry'] : null);
        $pdo->prepare("UPDATE resources SET expires_at = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ? AND user_id = ?")
            ->execute([$newExp, $resId, $userId]);
    }

    $fresh = agent_find_owned_resource($pdo, $userId, $finalCode);
    agent_json([
        'success' => true,
        'resource' => $fresh ? agent_format_resource($fresh, $baseUrl, true, $pdo) : ['code' => $finalCode],
    ]);
}

// ============================================================================
// Action: delete_resource
// ============================================================================
if ($action === 'delete_resource') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        agent_json(['success' => false, 'error' => 'POST method required.'], 405);
    }

    $code = strtoupper(trim((string)($input['code'] ?? '')));
    $id = trim((string)($input['id'] ?? ''));
    $resource = agent_find_owned_resource($pdo, $userId, $code, $id);
    if (!$resource) {
        agent_json(['success' => false, 'error' => 'Resource not found or access denied.'], 404);
    }

    $resId = (string)$resource['id'];
    $resCode = (string)$resource['code'];
    $deleteSiteFiles = agent_bool($input['delete_site_files'] ?? false);

    if (in_array($resource['type'], ['files', 'course'], true)) {
        try {
            $minio = MinioClient::getInstance();
            $minio->deleteFolder($resCode);
        } catch (\Throwable $e) {}
        $pdo->prepare("DELETE FROM resource_files WHERE resource_id = ?")->execute([$resId]);
    } elseif ($resource['type'] === 'hosting' && $deleteSiteFiles) {
        delete_site_directory($resCode);
    }

    $pdo->prepare("DELETE FROM resources WHERE id = ? AND user_id = ?")->execute([$resId, $userId]);

    agent_json([
        'success' => true,
        'deleted' => [
            'id' => $resId,
            'code' => $resCode,
            'site_files_deleted' => ($resource['type'] === 'hosting' && $deleteSiteFiles),
        ],
    ]);
}

// ============================================================================
// Action: deploy_site (One-shot micro-hosting deploy via ZIP, multipart, or JSON)
// ============================================================================
if ($action === 'deploy_site') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        agent_json(['success' => false, 'error' => 'POST method required.'], 405);
    }

    @set_time_limit(600);
    @ini_set('memory_limit', '512M');

    $rawCode = trim((string)($input['code'] ?? ($_GET['code'] ?? '')));
    $title = trim((string)($input['title'] ?? ''));
    $clean = agent_bool($input['clean'] ?? false);
    $subfolder = trim((string)($input['subfolder'] ?? ''), " \t\n\r\0\x0B/");
    $createIfMissing = array_key_exists('create_if_missing', $input) ? agent_bool($input['create_if_missing']) : true;
    $expiryPreset = (string)($input['expiry_preset'] ?? 'never');
    $customExpiry = isset($input['custom_expiry']) ? (string)$input['custom_expiry'] : null;

    $resource = null;
    $createdNew = false;

    if ($rawCode !== '') {
        $code = strtoupper($rawCode);
        if (!is_valid_resource_code($code)) {
            agent_json([
                'success' => false,
                'error' => 'Access code must be ' . CODE_MIN_LENGTH . '–' . CODE_MAX_LENGTH . ' characters using only uppercase letters (A–Z), numbers (0–9), and internal dashes (-).'
            ], 400);
        }
        if (is_reserved_resource_code($code)) {
            agent_json(['success' => false, 'error' => "Access code '{$code}' is reserved by the system."], 400);
        }

        $stmt = $pdo->prepare("SELECT * FROM resources WHERE code = ? LIMIT 1");
        $stmt->execute([$code]);
        $found = $stmt->fetch();

        if ($found) {
            if (!agent_user_owns($found, $userId)) {
                agent_json(['success' => false, 'error' => "Access code '{$code}' is already owned by another account."], 403);
            }
            if (($found['type'] ?? '') !== 'hosting') {
                agent_json(['success' => false, 'error' => "Resource '{$code}' exists with type '{$found['type']}', not 'hosting'."], 409);
            }
            $resource = $found;
        } elseif (!$createIfMissing) {
            agent_json(['success' => false, 'error' => "Hosting resource '{$code}' not found."], 404);
        }
    } else {
        $code = generate_unique_code($pdo);
    }

    if (!$resource) {
        $finalTitle = $title !== '' ? $title : 'Micro Site ' . $code;
        $expiresAt = agent_compute_expiry($expiryPreset, $customExpiry);
        $insert = $pdo->prepare("INSERT INTO resources (user_id, code, title, type, content_link, content_text, expires_at) VALUES (?, ?, ?, ?, ?, ?, ?)");
        $insert->execute([$userId, $code, $finalTitle, 'hosting', '', '', $expiresAt]);
        $resource = agent_find_owned_resource($pdo, $userId, $code);
        $createdNew = true;
    } elseif ($title !== '' && $title !== ($resource['title'] ?? '')) {
        $pdo->prepare("UPDATE resources SET code = ?, title = ?, content_link = ?, content_text = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ? AND user_id = ?")
            ->execute([$code, $title, $resource['content_link'] ?? '', $resource['content_text'] ?? '', $resource['id'], $userId]);
    }

    $siteDir = ensure_site_dir($code);
    $targetBase = $subfolder !== '' ? safe_site_path($code, $subfolder) : realpath($siteDir);
    if (!$targetBase) {
        agent_json(['success' => false, 'error' => 'Invalid subfolder path.'], 400);
    }
    if (!is_dir($targetBase)) {
        @mkdir($targetBase, 0777, true);
    }

    // Optional clean deploy
    if ($clean) {
        if ($subfolder === '') {
            empty_site_directory($code);
        } elseif (is_dir($targetBase)) {
            $it = new RecursiveDirectoryIterator($targetBase, RecursiveDirectoryIterator::SKIP_DOTS);
            $itFiles = new RecursiveIteratorIterator($it, RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($itFiles as $f) {
                if ($f->isDir()) @rmdir($f->getRealPath());
                else @unlink($f->getRealPath());
            }
        }
    }

    $deployedCount = 0;
    $totalBytes = 0;
    $errors = [];

    // Mode A: ZIP archive upload ($_FILES['archive'])
    if (!empty($_FILES['archive']) && $_FILES['archive']['error'] === UPLOAD_ERR_OK) {
        if (!class_exists('ZipArchive')) {
            agent_json(['success' => false, 'error' => 'ZipArchive extension is not enabled on this server.'], 500);
        }
        $zip = new ZipArchive();
        if ($zip->open($_FILES['archive']['tmp_name']) !== true) {
            agent_json(['success' => false, 'error' => 'Uploaded archive could not be opened as a valid ZIP.'], 400);
        }
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $rawName = $zip->getNameIndex($i);
            if ($rawName === false) continue;
            $entryName = str_replace(['\\', "\0"], ['/', ''], $rawName);
            $isDir = str_ends_with($entryName, '/');
            $relEntry = ($subfolder !== '' ? $subfolder . '/' : '') . ltrim($entryName, '/');
            $dest = safe_site_path($code, $relEntry);
            if (!$dest || $dest === realpath($siteDir)) continue;

            if ($isDir) {
                if (!is_dir($dest)) @mkdir($dest, 0777, true);
            } else {
                $parent = dirname($dest);
                if (!is_dir($parent)) @mkdir($parent, 0777, true);
                $stream = $zip->getStream($rawName);
                if ($stream) {
                    $out = @fopen($dest, 'wb');
                    if ($out) {
                        $bytes = stream_copy_to_stream($stream, $out);
                        fclose($out);
                        $deployedCount++;
                        $totalBytes += (int)$bytes;
                    }
                    fclose($stream);
                }
            }
        }
        $zip->close();
    }

    // Mode B: Multipart files[] (+ optional paths[])
    if (!empty($_FILES['files'])) {
        $fArr = $_FILES['files'];
        $paths = $_POST['paths'] ?? [];
        if (!is_array($paths)) $paths = [$paths];

        $normalized = [];
        if (is_array($fArr['name'])) {
            $cnt = count($fArr['name']);
            for ($i = 0; $i < $cnt; $i++) {
                $normalized[] = [
                    'name' => $fArr['name'][$i],
                    'tmp_name' => $fArr['tmp_name'][$i],
                    'error' => $fArr['error'][$i],
                    'size' => (int)$fArr['size'][$i],
                    'rel_path' => isset($paths[$i]) && trim((string)$paths[$i]) !== '' ? trim((string)$paths[$i]) : basename($fArr['name'][$i]),
                ];
            }
        } else {
            $normalized[] = [
                'name' => $fArr['name'],
                'tmp_name' => $fArr['tmp_name'],
                'error' => $fArr['error'],
                'size' => (int)$fArr['size'],
                'rel_path' => isset($paths[0]) && trim((string)$paths[0]) !== '' ? trim((string)$paths[0]) : basename($fArr['name']),
            ];
        }

        foreach ($normalized as $nf) {
            if ($nf['error'] !== UPLOAD_ERR_OK) {
                $errors[] = "Upload failed for {$nf['name']} (code {$nf['error']})";
                continue;
            }
            $relEntry = ($subfolder !== '' ? $subfolder . '/' : '') . ltrim($nf['rel_path'], '/');
            $dest = safe_site_path($code, $relEntry);
            if (!$dest || $dest === realpath($siteDir)) {
                $errors[] = "Invalid path: {$nf['rel_path']}";
                continue;
            }
            $parent = dirname($dest);
            if (!is_dir($parent)) @mkdir($parent, 0777, true);
            if (move_uploaded_file($nf['tmp_name'], $dest) || @copy($nf['tmp_name'], $dest)) {
                $deployedCount++;
                $totalBytes += (int)@filesize($dest);
            } else {
                $errors[] = "Could not save {$nf['rel_path']}";
            }
        }
    }

    // Mode C: JSON inline files array [{path, content, encoding}]
    if (!empty($input['files']) && is_array($input['files'])) {
        foreach ($input['files'] as $jf) {
            if (!is_array($jf) || empty($jf['path'])) continue;
            $relEntry = ($subfolder !== '' ? $subfolder . '/' : '') . ltrim((string)$jf['path'], '/');
            $dest = safe_site_path($code, $relEntry);
            if (!$dest || $dest === realpath($siteDir)) {
                $errors[] = "Invalid path: {$jf['path']}";
                continue;
            }
            $rawContent = (string)($jf['content'] ?? '');
            $encoding = strtolower((string)($jf['encoding'] ?? 'utf8'));
            $data = ($encoding === 'base64') ? base64_decode($rawContent, true) : $rawContent;
            if ($data === false) {
                $errors[] = "Invalid base64 content for {$jf['path']}";
                continue;
            }
            $parent = dirname($dest);
            if (!is_dir($parent)) @mkdir($parent, 0777, true);
            $written = file_put_contents($dest, $data);
            if ($written !== false) {
                $deployedCount++;
                $totalBytes += (int)$written;
            } else {
                $errors[] = "Failed to write {$jf['path']}";
            }
        }
    }

    if ($deployedCount === 0 && !empty($errors)) {
        agent_json(['success' => false, 'error' => implode('; ', $errors), 'errors' => $errors], 400);
    }

    if ($resource && !empty($resource['id'])) {
        try {
            $pdo->prepare("UPDATE resources SET updated_at = CURRENT_TIMESTAMP WHERE id = ?")->execute([$resource['id']]);
        } catch (\Throwable $e) {}
    }

    agent_json([
        'success' => true,
        'created' => $createdNew,
        'code' => $code,
        'url' => $baseUrl . '/code=' . $code,
        'direct_url' => $baseUrl . '/' . $code,
        'site_url' => $baseUrl . '/sites/' . $code . '/',
        'files_deployed' => $deployedCount,
        'total_bytes' => $totalBytes,
        'total_bytes_formatted' => format_file_size($totalBytes),
        'errors' => $errors,
        'summary' => get_site_summary($code),
    ], $createdNew ? 201 : 200);
}

// ============================================================================
// Action: site_file (list, read, write, delete individual files in sites/{code}/)
// ============================================================================
if ($action === 'site_file') {
    $code = strtoupper(trim((string)($_GET['code'] ?? ($input['code'] ?? ''))));
    $op = strtolower(trim((string)($_GET['op'] ?? ($input['op'] ?? 'list'))));
    $path = trim((string)($_GET['path'] ?? ($input['path'] ?? '')));

    $resource = agent_find_owned_resource($pdo, $userId, $code);
    if (!$resource || ($resource['type'] ?? '') !== 'hosting') {
        agent_json(['success' => false, 'error' => 'Hosting resource not found or access denied.'], 404);
    }

    ensure_site_dir($code);

    if ($op === 'list') {
        agent_json([
            'success' => true,
            'code' => $code,
            'site_url' => $baseUrl . '/sites/' . $code . '/',
            'summary' => get_site_summary($code),
        ]);
    }

    if ($path === '') {
        agent_json(['success' => false, 'error' => 'Missing file path.'], 400);
    }

    $target = safe_site_path($code, $path);
    $siteRoot = realpath(get_site_dir($code));
    if (!$target || $target === $siteRoot) {
        agent_json(['success' => false, 'error' => 'Invalid file path.'], 400);
    }

    if ($op === 'read') {
        if (!is_file($target)) {
            agent_json(['success' => false, 'error' => "File not found: {$path}"], 404);
        }
        $bytes = file_get_contents($target);
        $isText = is_text_editable_file($path);
        agent_json([
            'success' => true,
            'code' => $code,
            'path' => $path,
            'size' => filesize($target),
            'encoding' => $isText ? 'utf8' : 'base64',
            'content' => $isText ? $bytes : base64_encode($bytes),
        ]);
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        agent_json(['success' => false, 'error' => 'POST method required for write/delete.'], 405);
    }

    if ($op === 'write') {
        $rawContent = (string)($input['content'] ?? '');
        $encoding = strtolower((string)($input['encoding'] ?? 'utf8'));
        $data = ($encoding === 'base64') ? base64_decode($rawContent, true) : $rawContent;
        if ($data === false) {
            agent_json(['success' => false, 'error' => 'Invalid base64 content.'], 400);
        }
        $parent = dirname($target);
        if (!is_dir($parent)) @mkdir($parent, 0777, true);
        if (file_put_contents($target, $data) === false) {
            agent_json(['success' => false, 'error' => 'Failed to write file.'], 500);
        }
        $pdo->prepare("UPDATE resources SET updated_at = CURRENT_TIMESTAMP WHERE id = ?")->execute([$resource['id']]);
        agent_json([
            'success' => true,
            'code' => $code,
            'path' => $path,
            'size' => filesize($target),
            'site_url' => $baseUrl . '/sites/' . $code . '/',
        ]);
    }

    if ($op === 'delete') {
        if (!file_exists($target)) {
            agent_json(['success' => false, 'error' => "Path not found: {$path}"], 404);
        }
        if (is_dir($target)) {
            $it = new RecursiveDirectoryIterator($target, RecursiveDirectoryIterator::SKIP_DOTS);
            $itFiles = new RecursiveIteratorIterator($it, RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($itFiles as $f) {
                if ($f->isDir()) @rmdir($f->getRealPath());
                else @unlink($f->getRealPath());
            }
            @rmdir($target);
        } else {
            @unlink($target);
        }
        agent_json([
            'success' => true,
            'code' => $code,
            'deleted' => $path,
        ]);
    }

    agent_json(['success' => false, 'error' => 'Invalid op. Supported: list, read, write, delete.'], 400);
}

// ============================================================================
// Action: upload_files (Upload files into a 'files' or 'course' resource)
// ============================================================================
if ($action === 'upload_files') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        agent_json(['success' => false, 'error' => 'POST method required.'], 405);
    }

    @set_time_limit(600);
    @ini_set('memory_limit', '512M');

    $rawCode = trim((string)($input['code'] ?? ($_GET['code'] ?? '')));
    $type = strtolower(trim((string)($input['type'] ?? 'files')));
    if (!in_array($type, ['files', 'course'], true)) {
        $type = 'files';
    }
    $title = trim((string)($input['title'] ?? ''));
    $pin = agent_bool($input['pin'] ?? false);
    $createIfMissing = array_key_exists('create_if_missing', $input) ? agent_bool($input['create_if_missing']) : true;
    $expiryPreset = (string)($input['expiry_preset'] ?? 'never');
    $customExpiry = isset($input['custom_expiry']) ? (string)$input['custom_expiry'] : null;

    $resource = null;
    $createdNew = false;

    if ($rawCode !== '') {
        $code = strtoupper($rawCode);
        if (!is_valid_resource_code($code)) {
            agent_json([
                'success' => false,
                'error' => 'Access code must be ' . CODE_MIN_LENGTH . '–' . CODE_MAX_LENGTH . ' characters using only uppercase letters (A–Z), numbers (0–9), and internal dashes (-).'
            ], 400);
        }
        if (is_reserved_resource_code($code)) {
            agent_json(['success' => false, 'error' => "Access code '{$code}' is reserved by the system."], 400);
        }

        $stmt = $pdo->prepare("SELECT * FROM resources WHERE code = ? LIMIT 1");
        $stmt->execute([$code]);
        $found = $stmt->fetch();
        if ($found) {
            if (!agent_user_owns($found, $userId)) {
                agent_json(['success' => false, 'error' => "Access code '{$code}' is owned by another account."], 403);
            }
            if (!in_array($found['type'] ?? '', ['files', 'course'], true)) {
                agent_json(['success' => false, 'error' => "Resource '{$code}' is type '{$found['type']}', expected 'files' or 'course'."], 409);
            }
            $resource = $found;
        } elseif (!$createIfMissing) {
            agent_json(['success' => false, 'error' => "Resource '{$code}' not found."], 404);
        }
    } else {
        $code = generate_unique_code($pdo);
    }

    if (!$resource) {
        $finalTitle = $title !== '' ? $title : agent_default_title($type, $code);
        $initialText = $type === 'course' ? json_encode(['cards' => []], JSON_UNESCAPED_SLASHES) : '';
        $expiresAt = agent_compute_expiry($expiryPreset, $customExpiry);
        $insert = $pdo->prepare("INSERT INTO resources (user_id, code, title, type, content_link, content_text, expires_at) VALUES (?, ?, ?, ?, ?, ?, ?)");
        $insert->execute([$userId, $code, $finalTitle, $type, '', $initialText, $expiresAt]);
        $resource = agent_find_owned_resource($pdo, $userId, $code);
        $createdNew = true;
    }

    // Collect uploaded files from $_FILES['files'] or $_FILES['file']
    $incoming = [];
    if (!empty($_FILES['files'])) {
        $f = $_FILES['files'];
        if (is_array($f['name'])) {
            $cnt = count($f['name']);
            for ($i = 0; $i < $cnt; $i++) {
                $incoming[] = [
                    'name' => $f['name'][$i],
                    'tmp_name' => $f['tmp_name'][$i],
                    'type' => $f['type'][$i] ?? 'application/octet-stream',
                    'size' => (int)$f['size'][$i],
                    'error' => $f['error'][$i],
                ];
            }
        } else {
            $incoming[] = [
                'name' => $f['name'],
                'tmp_name' => $f['tmp_name'],
                'type' => $f['type'] ?? 'application/octet-stream',
                'size' => (int)$f['size'],
                'error' => $f['error'],
            ];
        }
    } elseif (!empty($_FILES['file'])) {
        $f = $_FILES['file'];
        $incoming[] = [
            'name' => $f['name'],
            'tmp_name' => $f['tmp_name'],
            'type' => $f['type'] ?? 'application/octet-stream',
            'size' => (int)$f['size'],
            'error' => $f['error'],
        ];
    }

    if (empty($incoming)) {
        agent_json(['success' => false, 'error' => 'No files received. Send multipart files[] or file.'], 400);
    }

    $minio = MinioClient::getInstance();
    $uploaded = [];
    $errors = [];
    $uploadDate = date('Y-m-d');
    $uploadedAt = date('Y-m-d H:i:s');
    $ipHash = hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1') . 'tiktak_salt');

    foreach ($incoming as $uf) {
        if ($uf['error'] !== UPLOAD_ERR_OK) {
            $errors[] = "Upload failed for {$uf['name']} (code {$uf['error']})";
            continue;
        }
        if ($uf['size'] <= 0) {
            $errors[] = "Empty file skipped: {$uf['name']}";
            continue;
        }
        if ($uf['size'] > MAX_UPLOAD_SIZE_BYTES) {
            $errors[] = "File exceeds 500 MB limit: {$uf['name']}";
            continue;
        }

        $origName = basename($uf['name']);
        $storedName = generate_suffixed_filename($pdo, $resource['id'], $origName);
        $s3Key = "{$code}/{$storedName}";
        $mimeType = $uf['type'] ?: 'application/octet-stream';
        if ($mimeType === 'application/octet-stream' && function_exists('mime_content_type')) {
            $det = @mime_content_type($uf['tmp_name']);
            if ($det) $mimeType = $det;
        }

        if (!$minio->putObject($s3Key, $uf['tmp_name'], $mimeType, false)) {
            $errors[] = "Storage upload failed for {$origName}";
            continue;
        }

        $ins = $pdo->prepare("INSERT INTO resource_files (resource_id, code, original_filename, stored_filename, s3_key, file_size, mime_type, upload_date, uploaded_at, ip_hash) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $ins->execute([
            $resource['id'],
            $code,
            $origName,
            $storedName,
            $s3Key,
            $uf['size'],
            $mimeType,
            $uploadDate,
            $uploadedAt,
            $ipHash,
        ]);
        $fileId = (string)$pdo->lastInsertId();

        if ($pin && $fileId !== '') {
            try {
                $pdo->prepare("UPDATE resource_files SET is_pinned = ? WHERE id = ?")->execute([1, $fileId]);
            } catch (\Throwable $e) {}
        }

        $uploaded[] = [
            'id' => $fileId,
            'filename' => $storedName,
            'original_filename' => $origName,
            'size' => $uf['size'],
            'size_formatted' => format_file_size($uf['size']),
            'is_pinned' => $pin,
            'download_url' => $baseUrl . '/api/files.php?action=download&file_id=' . $fileId,
        ];
    }

    if (empty($uploaded) && !empty($errors)) {
        agent_json(['success' => false, 'error' => implode('; ', $errors), 'errors' => $errors], 400);
    }

    agent_json([
        'success' => true,
        'created' => $createdNew,
        'code' => $code,
        'type' => $resource['type'],
        'url' => $baseUrl . '/code=' . $code,
        'direct_url' => $baseUrl . '/' . $code,
        'uploaded_count' => count($uploaded),
        'files' => $uploaded,
        'errors' => $errors,
    ], $createdNew ? 201 : 200);
}

// ============================================================================
// Action: delete_file (Delete an uploaded file from a files/course resource)
// ============================================================================
if ($action === 'delete_file') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        agent_json(['success' => false, 'error' => 'POST method required.'], 405);
    }

    $fileId = trim((string)($input['file_id'] ?? ''));
    if ($fileId === '') {
        agent_json(['success' => false, 'error' => 'Missing file_id.'], 400);
    }

    $stmt = $pdo->prepare("SELECT * FROM resource_files WHERE id = ? LIMIT 1");
    $stmt->execute([$fileId]);
    $file = $stmt->fetch();
    if (!$file) {
        agent_json(['success' => false, 'error' => 'File not found.'], 404);
    }

    $ownerRes = agent_find_owned_resource($pdo, $userId, (string)($file['code'] ?? ''), (string)($file['resource_id'] ?? ''));
    if (!$ownerRes) {
        agent_json(['success' => false, 'error' => 'Access denied to this file.'], 403);
    }

    $minio = MinioClient::getInstance();
    $minio->deleteObject($file['s3_key']);
    $pdo->prepare("DELETE FROM resource_files WHERE id = ?")->execute([$fileId]);

    agent_json([
        'success' => true,
        'deleted_file_id' => $fileId,
        'filename' => $file['stored_filename'],
    ]);
}

agent_json(['success' => false, 'error' => "Unknown action '{$action}'. Call ?action=schema to list supported actions."], 400);
