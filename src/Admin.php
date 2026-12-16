<?php

declare(strict_types=1);

/**
 * Admin.php — 管理后台
 * 用户管理、OAuth 提供商配置、系统配置（部分写入 .env）。
 */
final class Admin
{
    /** 允许通过后台修改的配置项 */
    private const SETTINGS = [
        'BASE_URL', 'STORAGE_DRIVER', 'LOCAL_STORAGE_PATH',
        'S3_ENDPOINT', 'S3_REGION', 'S3_BUCKET', 'S3_ACCESS_KEY', 'S3_SECRET_KEY', 'S3_PREFIX', 'S3_PATH_STYLE',
        'CLOUDREVE_WEBDAV_URL', 'CLOUDREVE_WEBDAV_USER', 'CLOUDREVE_WEBDAV_PASS',
        'ONEDRIVE_WEBDAV_URL', 'ONEDRIVE_WEBDAV_USER', 'ONEDRIVE_WEBDAV_PASS',
        'MS_CLIENT_ID', 'MS_CLIENT_SECRET', 'MS_REDIRECT_URI', 'MS_TENANT',
        'MAIL_FROM', 'REQUIRE_EMAIL_VERIFICATION',
        'SMTP_HOST', 'SMTP_PORT', 'SMTP_USER', 'SMTP_PASS', 'SMTP_SECURE',
        'BLOCKED_SERVERS',
        'DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASS', 'DB_CONNECT_TIMEOUT',
    ];

    /** 写入 .env 的配置项（与 Config::get 的读取策略保持一致） */
    private const ENV_SETTINGS = [
        'BASE_URL', 'DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASS', 'DB_CONNECT_TIMEOUT',
    ];

    /** 敏感配置项：不向前端明文回显，提交空串时保持原值 */
    private const SECRET_SETTINGS = [
        'DB_PASS', 'SMTP_PASS', 'MS_CLIENT_SECRET', 'S3_SECRET_KEY', 'CLOUDREVE_WEBDAV_PASS', 'ONEDRIVE_WEBDAV_PASS',
    ];

    // ------------------------------------------------------------------
    // 用户管理
    // ------------------------------------------------------------------

    public static function users(): void
    {
        Auth::requireAdmin();
        Response::json([
            'users' => Db::all(
                'SELECT id, uuid, email, username, role, is_disabled, email_verified AS is_email_verified, created_at
                 FROM users ORDER BY id DESC'
            ),
        ]);
    }

    public static function disableUser(array $params): void
    {
        self::setDisabled($params, 1);
    }

    public static function enableUser(array $params): void
    {
        self::setDisabled($params, 0);
    }

    public static function promoteUser(array $params): void
    {
        self::setRole($params, 'admin');
    }

    public static function demoteUser(array $params): void
    {
        self::setRole($params, 'user');
    }

    public static function deleteUser(array $params): void
    {
        $admin = Auth::requireAdmin();
        $id = self::userId($params);
        $target = self::requireTargetUser($id);
        self::guardAdminModification($admin, $target, 'Cannot delete this admin account');
        Db::exec('DELETE FROM users WHERE id = ?', [$id]);
        Response::json(['message' => 'User deleted']);
    }

    public static function updateUser(array $params): void
    {
        $admin = Auth::requireAdmin();
        $id = self::userId($params);
        $target = self::requireTargetUser($id);
        $body = Util::jsonBody();

        $fields = [];
        $values = [];
        if (isset($body['username'])) {
            $username = trim((string) $body['username']);
            if (!Util::validName($username)) {
                Response::error('Invalid username', 422);
            }
            if (Db::one('SELECT id FROM users WHERE username = ? AND id != ? LIMIT 1', [$username, $id])) {
                Response::error('Username already taken', 409);
            }
            $fields[] = 'username = ?';
            $values[] = $username;
        }
        if (isset($body['email'])) {
            $email = trim((string) $body['email']);
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                Response::error('Invalid email', 422);
            }
            if (Db::one('SELECT id FROM users WHERE email = ? AND id != ? LIMIT 1', [$email, $id])) {
                Response::error('Email already in use', 409);
            }
            $fields[] = 'email = ?';
            $values[] = $email;
        }
        if (isset($body['role']) && in_array($body['role'], ['user', 'admin'], true)) {
            if ($body['role'] === 'user' && $target['role'] === 'admin') {
                self::guardAdminModification($admin, $target, 'Cannot demote this admin account');
            }
            $fields[] = 'role = ?';
            $values[] = $body['role'];
        }
        if (!$fields) {
            Response::error('No fields to update', 400);
        }
        $values[] = $id;
        Db::exec('UPDATE users SET ' . implode(', ', $fields) . ' WHERE id = ?', $values);
        Response::json(['message' => 'User updated']);
    }

    public static function updateEmailVerification(array $params): void
    {
        Auth::requireAdmin();
        $id = self::userId($params);
        self::requireTargetUser($id);
        $verified = !empty(Util::jsonBody()['is_verified']) ? 1 : 0;
        Db::exec('UPDATE users SET email_verified = ? WHERE id = ?', [$verified, $id]);
        Response::json(['message' => 'Email verification updated']);
    }

    private static function setDisabled(array $params, int $value): void
    {
        $admin = Auth::requireAdmin();
        $id = self::userId($params);
        $target = self::requireTargetUser($id);
        if ($value === 1) {
            self::guardAdminModification($admin, $target, 'Cannot disable this admin account');
        }
        Db::exec('UPDATE users SET is_disabled = ? WHERE id = ?', [$value, $id]);
        if ($value === 1) {
            // 禁用用户时立即吊销其所有现有令牌
            Db::exec('DELETE FROM access_tokens WHERE user_id = ?', [$id]);
        }
        Response::json(['ok' => true]);
    }

    private static function setRole(array $params, string $role): void
    {
        $admin = Auth::requireAdmin();
        $id = self::userId($params);
        $target = self::requireTargetUser($id);
        if ($role === 'user' && $target['role'] === 'admin') {
            self::guardAdminModification($admin, $target, 'Cannot demote this admin account');
        }
        Db::exec('UPDATE users SET role = ? WHERE id = ?', [$role, $id]);
        Response::json(['ok' => true]);
    }

    private static function requireTargetUser(int $id): array
    {
        $user = Db::one('SELECT id, role, is_disabled FROM users WHERE id = ? LIMIT 1', [$id]);
        if (!$user) {
            Response::error('User not found', 404);
        }
        return $user;
    }

    /** 防止管理员误删/禁用/降级自己或最后一个可用管理员 */
    private static function guardAdminModification(array $admin, array $target, string $message): void
    {
        if ((int) $target['id'] === (int) $admin['id']) {
            Response::error($message, 400);
        }
        if ($target['role'] === 'admin' && (int) $target['is_disabled'] === 0) {
            $cnt = Db::one('SELECT COUNT(*) AS c FROM users WHERE role = ? AND is_disabled = 0', ['admin']);
            if ((int) ($cnt['c'] ?? 0) <= 1) {
                Response::error('At least one active admin is required', 400);
            }
        }
    }

    private static function userId(array $params): int
    {
        $id = (int) ($params['id'] ?? 0);
        if ($id <= 0) {
            Response::error('Invalid user ID', 400);
        }
        return $id;
    }

    // ------------------------------------------------------------------
    // OAuth 提供商
    // ------------------------------------------------------------------

    private const OAUTH_FIELDS = ['key', 'name', 'authorize_url', 'token_url', 'user_url', 'client_id', 'client_secret', 'scope'];

    public static function oauthProviders(): void
    {
        Auth::requireAdmin();
        $rows = Db::all('SELECT id, `key`, name, authorize_url, token_url, user_url, client_id, client_secret, scope, enabled FROM oauth_providers ORDER BY id DESC');
        foreach ($rows as &$r) {
            $r['has_client_secret'] = ((string) $r['client_secret']) !== '';
            $r['client_secret'] = '';
        }
        unset($r);
        Response::json(['providers' => $rows]);
    }

    public static function createOAuthProvider(): void
    {
        Auth::requireAdmin();
        $body = Util::jsonBody();
        $fields = self::oauthFields($body, true);
        if (Db::one('SELECT id FROM oauth_providers WHERE `key` = ? LIMIT 1', [$fields['key']])) {
            Response::error('Provider key already exists', 409);
        }
        Db::exec(
            'INSERT INTO oauth_providers (`key`, name, authorize_url, token_url, user_url, client_id, client_secret, scope, enabled, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())',
            [...array_values($fields), !empty($body['enabled']) ? 1 : 0]
        );
        Response::json(['ok' => true]);
    }

    public static function updateOAuthProvider(array $params): void
    {
        Auth::requireAdmin();
        $id = (int) ($params['id'] ?? 0);
        $existing = $id > 0 ? Db::one('SELECT id, client_secret FROM oauth_providers WHERE id = ? LIMIT 1', [$id]) : null;
        if (!$existing) {
            Response::error('Provider not found', 404);
        }
        $body = Util::jsonBody();
        $fields = self::oauthFields($body, false);
        if ($fields['key'] === '' || $fields['name'] === '' || $fields['authorize_url'] === '' || $fields['token_url'] === '' || $fields['user_url'] === '' || $fields['client_id'] === '') {
            Response::error('Missing fields', 422);
        }
        if (Db::one('SELECT id FROM oauth_providers WHERE `key` = ? AND id != ? LIMIT 1', [$fields['key'], $id])) {
            Response::error('Provider key already exists', 409);
        }
        // 提交空 secret 时保留原密钥
        if ($fields['client_secret'] === '') {
            $fields['client_secret'] = (string) $existing['client_secret'];
        }
        Db::exec(
            'UPDATE oauth_providers SET `key` = ?, name = ?, authorize_url = ?, token_url = ?, user_url = ?, client_id = ?, client_secret = ?, scope = ?, enabled = ?, updated_at = NOW() WHERE id = ?',
            [...array_values($fields), !empty($body['enabled']) ? 1 : 0, $id]
        );
        Response::json(['ok' => true]);
    }

    public static function deleteOAuthProvider(array $params): void
    {
        Auth::requireAdmin();
        $id = (int) ($params['id'] ?? 0);
        if ($id <= 0 || Db::exec('DELETE FROM oauth_providers WHERE id = ?', [$id]) === 0) {
            Response::error('Provider not found', 404);
        }
        Response::json(['ok' => true]);
    }

    private static function oauthFields(array $body, bool $required): array
    {
        $out = [];
        foreach (self::OAUTH_FIELDS as $f) {
            $out[$f] = trim((string) ($body[$f] ?? ''));
            if ($required && $out[$f] === '') {
                Response::error('Missing fields', 422);
            }
        }
        foreach (['authorize_url', 'token_url', 'user_url'] as $urlField) {
            if ($out[$urlField] !== '') {
                $parts = parse_url($out[$urlField]);
                if (!$parts || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true) || empty($parts['host'])) {
                    Response::error("Invalid {$urlField}", 422);
                }
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------
    // 系统配置
    // ------------------------------------------------------------------

    public static function getSettings(): void
    {
        Auth::requireAdmin();
        $map = [];
        $secretsSet = [];
        foreach (self::SETTINGS as $k) {
            $val = Config::get($k) ?? '';
            if (in_array($k, self::SECRET_SETTINGS, true)) {
                if ($val !== '') {
                    $secretsSet[] = $k;
                }
                $map[$k] = '';
            } else {
                $map[$k] = $val;
            }
        }
        Response::json(['settings' => $map, 'secrets_set' => $secretsSet]);
    }

    public static function updateSettings(): void
    {
        Auth::requireAdmin();
        $body = Util::jsonBody();
        $envUpdates = [];

        foreach ($body as $key => $value) {
            if (!in_array($key, self::SETTINGS, true)) {
                continue;
            }
            $val = trim((string) $value);
            // 敏感项提交空串时保持原值，避免前端未回显导致误清空
            if (in_array($key, self::SECRET_SETTINGS, true) && $val === '') {
                continue;
            }
            if ($key === 'BASE_URL' && $val !== '') {
                $parts = parse_url($val);
                if (!$parts || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true) || empty($parts['host'])) {
                    Response::error('Invalid BASE_URL', 422);
                }
                $val = rtrim($val, '/');
            }
            if (in_array($key, self::ENV_SETTINGS, true)) {
                $envUpdates[$key] = $val;
            } else {
                Db::exec('REPLACE INTO settings (`key`, `value`, updated_at) VALUES (?, ?, NOW())', [$key, $val]);
            }
        }

        if ($envUpdates) {
            if (!Config::writeEnv(dirname(__DIR__) . '/.env', $envUpdates)) {
                Response::error('Failed to write .env file', 500);
            }
        }
        Config::reload();
        Response::json(['ok' => true]);
    }
}
