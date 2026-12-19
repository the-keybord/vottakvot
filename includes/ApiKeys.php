<?php
/**
 * TikTak - Agent API Key Management & Bearer Authentication
 * Supports PocketBase (tiktak_api_keys), MySQL/SQLite (api_keys), and optional
 * TIKTAK_AGENT_API_KEY environment variable fallback.
 */

require_once __DIR__ . '/../config/config.php';

class ApiKeys {
    private static bool $pbCollectionChecked = false;

    /**
     * PocketBase collection name
     */
    public static function pbCollectionName(): string {
        $pfx = defined('POCKETBASE_TABLE_PREFIX') ? POCKETBASE_TABLE_PREFIX : 'tiktak_';
        return $pfx . 'api_keys';
    }

    /**
     * Extract Bearer token or X-API-Key from incoming HTTP request headers
     */
    public static function extractTokenFromRequest(): ?string {
        $authHeader = '';

        if (!empty($_SERVER['HTTP_AUTHORIZATION'])) {
            $authHeader = trim((string)$_SERVER['HTTP_AUTHORIZATION']);
        } elseif (!empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
            $authHeader = trim((string)$_SERVER['REDIRECT_HTTP_AUTHORIZATION']);
        } elseif (function_exists('getallheaders')) {
            $headers = getallheaders();
            if (is_array($headers)) {
                foreach ($headers as $k => $v) {
                    if (strcasecmp((string)$k, 'Authorization') === 0) {
                        $authHeader = trim((string)$v);
                        break;
                    }
                }
            }
        }

        if ($authHeader !== '') {
            if (preg_match('/^Bearer\s+(.+)$/i', $authHeader, $m)) {
                return trim($m[1]);
            }
            // Allow raw tk_live_... token in Authorization header as well
            if (str_starts_with($authHeader, 'tk_')) {
                return $authHeader;
            }
        }

        if (!empty($_SERVER['HTTP_X_API_KEY'])) {
            return trim((string)$_SERVER['HTTP_X_API_KEY']);
        }

        if (function_exists('getallheaders')) {
            $headers = getallheaders();
            if (is_array($headers)) {
                foreach ($headers as $k => $v) {
                    if (strcasecmp((string)$k, 'X-API-Key') === 0) {
                        $val = trim((string)$v);
                        if ($val !== '') return $val;
                    }
                }
            }
        }

        return null;
    }

    /**
     * Ensure PocketBase tiktak_api_keys collection exists (auto-provisioned via superuser)
     */
    public static function ensurePocketBaseCollection(PocketBase $pb): bool {
        if (self::$pbCollectionChecked) {
            return true;
        }

        $colName = self::pbCollectionName();
        $existing = $pb->getCollection($colName);
        if ($existing && !empty($existing['name'])) {
            self::$pbCollectionChecked = true;
            return true;
        }

        $schema = [
            'name' => $colName,
            'type' => 'base',
            'system' => false,
            'fields' => [
                ['name' => 'user_id', 'type' => 'text', 'required' => true],
                ['name' => 'username', 'type' => 'text', 'required' => false],
                ['name' => 'user_name', 'type' => 'text', 'required' => false],
                ['name' => 'label', 'type' => 'text', 'required' => true, 'presentable' => true],
                ['name' => 'key_prefix', 'type' => 'text', 'required' => true],
                ['name' => 'key_hash', 'type' => 'text', 'required' => true],
                ['name' => 'is_active', 'type' => 'bool', 'required' => false],
                ['name' => 'last_used_at', 'type' => 'text', 'required' => false],
                ['name' => 'created_at', 'type' => 'text', 'required' => false],
            ],
            'indexes' => [
                "CREATE UNIQUE INDEX `idx_{$colName}_hash` ON `{$colName}` (`key_hash`)",
                "CREATE INDEX `idx_{$colName}_user` ON `{$colName}` (`user_id`)",
            ],
            // Superuser-only access rules: never publicly readable via PocketBase REST API
            'listRule' => null,
            'viewRule' => null,
            'createRule' => null,
            'updateRule' => null,
            'deleteRule' => null,
        ];

        $created = $pb->createCollection($schema);
        if (!empty($created['id']) || !empty($created['name'])) {
            self::$pbCollectionChecked = true;
            return true;
        }

        return false;
    }

    /**
     * Generate a new API key for a teacher account.
     * Returns metadata plus one-time plaintext `raw_key`.
     */
    public static function generateKey($pdo, array $user, string $label = 'Agent Key'): array {
        $label = trim($label);
        if ($label === '') {
            $label = 'Agent Key';
        }
        if (strlen($label) > 80) {
            $label = substr($label, 0, 80);
        }

        $rawKey = 'tk_live_' . bin2hex(random_bytes(24));
        $keyPrefix = substr($rawKey, 0, 16);
        $keyHash = hash('sha256', $rawKey);
        $now = gmdate('Y-m-d H:i:s') . ' UTC';

        $userId = (string)($user['id'] ?? '');
        $username = (string)($user['username'] ?? 'prof');
        $userName = (string)($user['name'] ?? 'Professor');

        if ($pdo instanceof PocketBasePDO) {
            $pb = $pdo->getPocketBase();
            if (!self::ensurePocketBaseCollection($pb)) {
                return ['success' => false, 'error' => 'Failed to initialize API keys collection in PocketBase.'];
            }

            $created = $pb->create(self::pbCollectionName(), [
                'user_id' => $userId,
                'username' => $username,
                'user_name' => $userName,
                'label' => $label,
                'key_prefix' => $keyPrefix,
                'key_hash' => $keyHash,
                'is_active' => true,
                'last_used_at' => '',
                'created_at' => $now,
            ]);

            if (empty($created['id'])) {
                return [
                    'success' => false,
                    'error' => $created['message'] ?? 'Failed to store API key in PocketBase.',
                ];
            }

            return [
                'success' => true,
                'key' => [
                    'id' => $created['id'],
                    'label' => $label,
                    'key_prefix' => $keyPrefix,
                    'raw_key' => $rawKey,
                    'is_active' => true,
                    'last_used_at' => null,
                    'created_at' => $now,
                ],
            ];
        }

        // MySQL / SQLite PDO
        $stmt = $pdo->prepare(
            "INSERT INTO api_keys (user_id, username, user_name, label, key_prefix, key_hash, is_active, created_at) VALUES (?, ?, ?, ?, ?, ?, 1, ?)"
        );
        $stmt->execute([$userId, $username, $userName, $label, $keyPrefix, $keyHash, date('Y-m-d H:i:s')]);
        $newId = (string)$pdo->lastInsertId();

        return [
            'success' => true,
            'key' => [
                'id' => $newId,
                'label' => $label,
                'key_prefix' => $keyPrefix,
                'raw_key' => $rawKey,
                'is_active' => true,
                'last_used_at' => null,
                'created_at' => $now,
            ],
        ];
    }

    /**
     * List API keys belonging to a teacher (never includes key_hash)
     */
    public static function listKeys($pdo, string $userId): array {
        if ($pdo instanceof PocketBasePDO) {
            $pb = $pdo->getPocketBase();
            $col = self::pbCollectionName();
            if (!self::ensurePocketBaseCollection($pb)) {
                return [];
            }

            $records = $pb->getFullList($col, [
                'filter' => "user_id='" . addslashes($userId) . "'",
            ]);

            if ($pb->getLastHttpCode() >= 400) {
                $all = $pb->getFullList($col);
                $records = array_values(array_filter($all, function ($r) use ($userId) {
                    return (string)($r['user_id'] ?? '') === $userId;
                }));
            }

            $out = [];
            foreach ($records as $r) {
                if (isset($r['is_active']) && !$r['is_active']) {
                    continue;
                }
                $out[] = [
                    'id' => (string)$r['id'],
                    'label' => (string)($r['label'] ?? 'Agent Key'),
                    'key_prefix' => (string)($r['key_prefix'] ?? 'tk_live_...'),
                    'is_active' => !empty($r['is_active']),
                    'last_used_at' => !empty($r['last_used_at']) ? $r['last_used_at'] : null,
                    'created_at' => !empty($r['created_at']) ? $r['created_at'] : ($r['created'] ?? ''),
                ];
            }

            usort($out, fn($a, $b) => strcmp($b['created_at'], $a['created_at']));
            return $out;
        }

        // MySQL / SQLite PDO
        $stmt = $pdo->prepare("SELECT id, label, key_prefix, is_active, last_used_at, created_at FROM api_keys WHERE user_id = ? AND is_active = 1 ORDER BY created_at DESC");
        $stmt->execute([$userId]);
        $rows = $stmt->fetchAll();

        return array_map(function ($r) {
            return [
                'id' => (string)$r['id'],
                'label' => (string)$r['label'],
                'key_prefix' => (string)$r['key_prefix'],
                'is_active' => !empty($r['is_active']),
                'last_used_at' => !empty($r['last_used_at']) ? $r['last_used_at'] : null,
                'created_at' => (string)($r['created_at'] ?? ''),
            ];
        }, $rows ?: []);
    }

    /**
     * Revoke (delete) an API key belonging to the given teacher
     */
    public static function revokeKey($pdo, string $keyId, string $userId): bool {
        if ($keyId === '') {
            return false;
        }

        if ($pdo instanceof PocketBasePDO) {
            $pb = $pdo->getPocketBase();
            $col = self::pbCollectionName();
            $rec = $pb->getRecord($col, $keyId);
            if (!$rec || (string)($rec['user_id'] ?? '') !== $userId) {
                return false;
            }
            return $pb->delete($col, $keyId);
        }

        $stmt = $pdo->prepare("DELETE FROM api_keys WHERE id = ? AND user_id = ?");
        $stmt->execute([$keyId, $userId]);
        return $stmt->rowCount() > 0;
    }

    /**
     * Authenticate incoming HTTP request via Bearer token or X-API-Key header.
     * Returns authenticated user array or null if missing/invalid.
     */
    public static function authenticateRequest($pdo): ?array {
        $rawToken = self::extractTokenFromRequest();
        if ($rawToken === null || $rawToken === '') {
            return null;
        }

        // 1. Optional static environment key fallback (great for headless servers / tests)
        $envKey = trim((string)(getenv('TIKTAK_AGENT_API_KEY') ?: ''));
        if ($envKey !== '' && hash_equals($envKey, $rawToken)) {
            $defaultUserId = (defined('DB_DRIVER') && DB_DRIVER === 'pocketbase') ? 'tyoun07mmiuck1b' : '1';
            if ($pdo instanceof PocketBasePDO) {
                try {
                    $pb = $pdo->getPocketBase();
                    $pfx = defined('POCKETBASE_TABLE_PREFIX') ? POCKETBASE_TABLE_PREFIX : 'tiktak_';
                    $profRec = $pb->getFirstListItem($pfx . 'users', "email='prof@tiktak.md'");
                    if ($profRec && !empty($profRec['id'])) {
                        $defaultUserId = (string)$profRec['id'];
                    }
                } catch (\Throwable $e) {
                    // Fallback to default ID
                }
            }
            return [
                'id' => $defaultUserId,
                'username' => defined('DEFAULT_PROF_USERNAME') ? DEFAULT_PROF_USERNAME : 'prof',
                'name' => defined('DEFAULT_PROF_NAME') ? DEFAULT_PROF_NAME : 'Professor',
                'key_id' => 'env',
                'key_label' => 'Environment Key',
            ];
        }

        // 2. Database / PocketBase hashed key lookup
        $keyHash = hash('sha256', $rawToken);
        $now = gmdate('Y-m-d H:i:s') . ' UTC';

        if ($pdo instanceof PocketBasePDO) {
            $pb = $pdo->getPocketBase();
            $col = self::pbCollectionName();

            $rec = $pb->getFirstListItem($col, "key_hash='" . addslashes($keyHash) . "'");
            if (!$rec && $pb->getLastHttpCode() === 404) {
                return null;
            }
            if (!$rec && $pb->getLastHttpCode() >= 400) {
                $all = $pb->getFullList($col);
                foreach ($all as $item) {
                    if (hash_equals((string)($item['key_hash'] ?? ''), $keyHash)) {
                        $rec = $item;
                        break;
                    }
                }
            }

            if (!$rec || empty($rec['is_active']) || !hash_equals((string)($rec['key_hash'] ?? ''), $keyHash)) {
                return null;
            }

            // Update last_used_at (non-blocking)
            try {
                $pb->update($col, $rec['id'], ['last_used_at' => $now]);
            } catch (\Throwable $e) {}

            return [
                'id' => (string)$rec['user_id'],
                'username' => (string)($rec['username'] ?: 'prof'),
                'name' => (string)($rec['user_name'] ?: 'Professor'),
                'key_id' => (string)$rec['id'],
                'key_label' => (string)($rec['label'] ?? 'Agent Key'),
            ];
        }

        // MySQL / SQLite PDO
        try {
            $stmt = $pdo->prepare("SELECT * FROM api_keys WHERE key_hash = ? AND is_active = 1 LIMIT 1");
            $stmt->execute([$keyHash]);
            $row = $stmt->fetch();
        } catch (\Throwable $e) {
            return null;
        }

        if (!$row || !hash_equals((string)$row['key_hash'], $keyHash)) {
            return null;
        }

        try {
            $up = $pdo->prepare("UPDATE api_keys SET last_used_at = ? WHERE id = ?");
            $up->execute([date('Y-m-d H:i:s'), $row['id']]);
        } catch (\Throwable $e) {}

        return [
            'id' => (string)$row['user_id'],
            'username' => (string)($row['username'] ?: 'prof'),
            'name' => (string)($row['user_name'] ?: 'Professor'),
            'key_id' => (string)$row['id'],
            'key_label' => (string)($row['label'] ?? 'Agent Key'),
        ];
    }
}
