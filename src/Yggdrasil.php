<?php

declare(strict_types=1);

/**
 * Yggdrasil.php — Yggdrasil 协议实现
 * 认证服务器、会话服务器、角色查询、纹理上传/下发、密钥与签名。
 */
final class Yggdrasil
{
    // ------------------------------------------------------------------
    // 元数据 / 公钥
    // ------------------------------------------------------------------

    public static function meta(): void
    {
        self::ensureKeys();
        $base = Config::baseUrl();
        $pub = self::publicKeyPem();

        Response::json([
            'meta' => [
                'serverName' => 'MCSOGSkins',
                'implementationName' => 'MCSOG Skin Server',
                'implementationVersion' => '1.0.0',
                'links' => [
                    'homepage' => $base,
                    'register' => $base . '/register',
                ],
                'feature.non_email_login' => true,
                'feature.legacy_skin_api' => true,
                'feature.enable_profile_key' => true,
                'feature.username_check' => true,
                'feature.enable_mojang_anti_features' => true,
            ],
            'skinDomains' => [parse_url($base, PHP_URL_HOST) ?: 'localhost'],
            'signaturePublickey' => $pub,
            'authenticationServer' => $base . '/authserver',
            'sessionServer' => $base . '/sessionserver',
            'apiRoot' => $base . '/api',
            'register' => $base . '/register',
        ]);
    }

    public static function publicKeys(): void
    {
        self::ensureKeys();
        $raw = str_replace(
            ['-----BEGIN PUBLIC KEY-----', '-----END PUBLIC KEY-----', "\n", "\r"],
            '',
            self::publicKeyPem()
        );
        $key = ['publicKey' => $raw];
        Response::json(['playerCertificateKeys' => [$key], 'profilePropertyKeys' => [$key]]);
    }

    // ------------------------------------------------------------------
    // 认证服务器
    // ------------------------------------------------------------------

    public static function authenticate(): void
    {
        $body = Util::jsonBody();
        $username = trim((string) ($body['username'] ?? ''));
        $password = (string) ($body['password'] ?? '');
        if ($username === '' || $password === '') {
            Response::yggError('ForbiddenOperationException', 'Invalid credentials. Invalid username or password.', 403);
        }

        RateLimiter::check('authenticate', Util::clientIp() . ':' . strtolower($username));

        // 允许用角色名登录：先按角色名定位所属用户
        $profile = Db::one('SELECT uuid, name, user_id FROM profiles WHERE name = ? LIMIT 1', [$username]);
        $user = null;
        if ($profile) {
            $candidate = Db::one('SELECT * FROM users WHERE id = ? LIMIT 1', [(int) $profile['user_id']]);
            if ($candidate && password_verify($password, $candidate['password_hash'])) {
                $user = $candidate;
            } else {
                $profile = null;
            }
        }
        if (!$user) {
            $candidate = Db::one('SELECT * FROM users WHERE username = ? OR email = ? LIMIT 1', [$username, $username]);
            if ($candidate && password_verify($password, $candidate['password_hash'])) {
                $user = $candidate;
            }
        }
        if (!$user || (int) $user['is_disabled'] === 1) {
            Response::yggError('ForbiddenOperationException', 'Invalid credentials. Invalid username or password.', 403);
        }
        if (Config::requireEmailVerification() && (int) $user['email_verified'] === 0) {
            Response::yggError('ForbiddenOperationException', 'Account email is not verified.', 403);
        }
        RateLimiter::reset('authenticate', Util::clientIp() . ':' . strtolower($username));

        $tokens = Auth::createToken((int) $user['id'], isset($body['clientToken']) ? (string) $body['clientToken'] : null);
        $available = array_map(
            fn ($p) => ['id' => Util::uuidRaw($p['uuid']), 'name' => $p['name']],
            Db::all('SELECT uuid, name FROM profiles WHERE user_id = ?', [(int) $user['id']])
        );

        $selected = null;
        if ($profile) {
            $selected = ['id' => Util::uuidRaw($profile['uuid']), 'name' => $profile['name']];
        } elseif (count($available) === 1) {
            $selected = $available[0];
        }

        $payload = [
            'accessToken' => $tokens['accessToken'],
            'clientToken' => $tokens['clientToken'],
            'availableProfiles' => $available,
        ];
        if ($selected) {
            $payload['selectedProfile'] = $selected;
        }
        if (!empty($body['requestUser'])) {
            $payload['user'] = ['id' => (string) $user['uuid'], 'properties' => [['name' => 'preferredLanguage', 'value' => 'zh-CN']]];
        }
        Response::json($payload);
    }

    public static function refresh(): void
    {
        $body = Util::jsonBody();
        $accessToken = (string) ($body['accessToken'] ?? '');
        $clientToken = (string) ($body['clientToken'] ?? '');
        if ($accessToken === '') {
            Response::yggError('ForbiddenOperationException', 'Invalid token.', 403);
        }

        $row = $clientToken !== ''
            ? Db::one(
                'SELECT t.*, u.uuid AS user_uuid, u.is_disabled, u.email_verified
                 FROM access_tokens t JOIN users u ON u.id = t.user_id
                 WHERE t.access_token = ? AND t.client_token = ? AND t.expires_at > NOW()',
                [$accessToken, $clientToken]
            )
            : Db::one(
                'SELECT t.*, u.uuid AS user_uuid, u.is_disabled, u.email_verified
                 FROM access_tokens t JOIN users u ON u.id = t.user_id
                 WHERE t.access_token = ? AND t.expires_at > NOW()',
                [$accessToken]
            );
        if (!$row || (int) $row['is_disabled'] === 1 || (Config::requireEmailVerification() && (int) $row['email_verified'] === 0)) {
            Response::yggError('ForbiddenOperationException', 'Invalid token.', 403);
        }

        $available = array_map(
            fn ($p) => ['id' => Util::uuidRaw($p['uuid']), 'name' => $p['name']],
            Db::all('SELECT uuid, name FROM profiles WHERE user_id = ?', [(int) $row['user_id']])
        );

        // 先校验 selectedProfile 再吊销旧令牌，避免校验失败导致旧令牌丢失
        $selected = null;
        $requested = $body['selectedProfile']['id'] ?? null;
        if ($requested !== null) {
            foreach ($available as $p) {
                if ($p['id'] === $requested) {
                    $selected = $p;
                    break;
                }
            }
            if (!$selected) {
                Response::yggError('ForbiddenOperationException', 'Invalid profile.', 403);
            }
        } elseif (count($available) === 1) {
            $selected = $available[0];
        }

        Db::exec('DELETE FROM access_tokens WHERE id = ?', [(int) $row['id']]);
        $tokens = Auth::createToken((int) $row['user_id'], (string) $row['client_token']);

        $payload = ['accessToken' => $tokens['accessToken'], 'clientToken' => $tokens['clientToken']];
        if ($selected) {
            $payload['selectedProfile'] = $selected;
        }
        if (!empty($body['requestUser'])) {
            $payload['user'] = ['id' => (string) $row['user_uuid'], 'properties' => [['name' => 'preferredLanguage', 'value' => 'zh-CN']]];
        }
        Response::json($payload);
    }

    public static function validate(): void
    {
        $body = Util::jsonBody();
        $accessToken = (string) ($body['accessToken'] ?? '');
        $clientToken = (string) ($body['clientToken'] ?? '');
        $row = null;
        if ($accessToken !== '') {
            $row = $clientToken !== ''
                ? Db::one(
                    'SELECT u.is_disabled, u.email_verified FROM access_tokens t JOIN users u ON u.id = t.user_id
                     WHERE t.access_token = ? AND t.client_token = ? AND t.expires_at > NOW()',
                    [$accessToken, $clientToken]
                )
                : Db::one(
                    'SELECT u.is_disabled, u.email_verified FROM access_tokens t JOIN users u ON u.id = t.user_id
                     WHERE t.access_token = ? AND t.expires_at > NOW()',
                    [$accessToken]
                );
        }
        if (!$row || (int) $row['is_disabled'] === 1 || (Config::requireEmailVerification() && (int) $row['email_verified'] === 0)) {
            Response::yggError('ForbiddenOperationException', 'Invalid token.', 403);
        }
        Response::noContent();
    }

    public static function invalidate(): void
    {
        $body = Util::jsonBody();
        $accessToken = (string) ($body['accessToken'] ?? '');
        $clientToken = (string) ($body['clientToken'] ?? '');
        if ($accessToken !== '' && $clientToken !== '') {
            Db::exec('DELETE FROM access_tokens WHERE access_token = ? AND client_token = ?', [$accessToken, $clientToken]);
        }
        Response::noContent();
    }

    public static function signout(): void
    {
        $body = Util::jsonBody();
        $username = trim((string) ($body['username'] ?? ''));
        $password = (string) ($body['password'] ?? '');
        if ($username === '' || $password === '') {
            Response::yggError('ForbiddenOperationException', 'Invalid credentials. Invalid username or password.', 403);
        }
        RateLimiter::check('signout', Util::clientIp() . ':' . strtolower($username));
        $user = Db::one('SELECT * FROM users WHERE username = ? OR email = ? LIMIT 1', [$username, $username]);
        if (!$user || !password_verify($password, $user['password_hash'])) {
            Response::yggError('ForbiddenOperationException', 'Invalid credentials. Invalid username or password.', 403);
        }
        RateLimiter::reset('signout', Util::clientIp() . ':' . strtolower($username));
        Db::exec('DELETE FROM access_tokens WHERE user_id = ?', [(int) $user['id']]);
        Response::noContent();
    }

    // ------------------------------------------------------------------
    // 会话服务器
    // ------------------------------------------------------------------

    public static function join(): void
    {
        $body = Util::jsonBody();
        $accessToken = (string) ($body['accessToken'] ?? '');
        $selectedProfile = (string) ($body['selectedProfile'] ?? '');
        $serverId = (string) ($body['serverId'] ?? '');
        if ($accessToken === '' || $selectedProfile === '' || $serverId === '') {
            Response::yggError('IllegalArgumentException', 'Invalid request.', 400);
        }

        $tokenRow = Db::one(
            'SELECT t.user_id, u.is_disabled, u.email_verified FROM access_tokens t JOIN users u ON u.id = t.user_id
             WHERE t.access_token = ? AND t.expires_at > NOW()',
            [$accessToken]
        );
        $uuid = Util::uuidDashed($selectedProfile);
        $validUser = $tokenRow && (int) $tokenRow['is_disabled'] === 0
            && (!Config::requireEmailVerification() || (int) $tokenRow['email_verified'] === 1);
        $profile = ($validUser && $uuid !== '')
            ? Db::one('SELECT uuid FROM profiles WHERE uuid = ? AND user_id = ?', [$uuid, (int) $tokenRow['user_id']])
            : null;
        if (!$profile) {
            Response::yggError('ForbiddenOperationException', 'Invalid token.', 403);
        }

        Db::exec('DELETE FROM joins WHERE profile_uuid = ?', [$uuid]);
        Db::exec('INSERT INTO joins (profile_uuid, server_id, created_at) VALUES (?, ?, NOW())', [$uuid, $serverId]);
        Response::noContent();
    }

    public static function hasJoined(): void
    {
        $username = (string) ($_GET['username'] ?? '');
        $serverId = (string) ($_GET['serverId'] ?? '');
        if ($username === '' || $serverId === '') {
            Response::yggError('IllegalArgumentException', 'Invalid request.', 400);
        }

        $profile = Db::one('SELECT * FROM profiles WHERE name = ? LIMIT 1', [$username]);
        $join = $profile
            ? Db::one('SELECT id FROM joins WHERE profile_uuid = ? AND server_id = ? AND created_at > DATE_SUB(NOW(), INTERVAL 60 SECOND)', [$profile['uuid'], $serverId])
            : null;
        if (!$join) {
            Response::noContent();
        }
        // 消费后删除，防止重放
        Db::exec('DELETE FROM joins WHERE id = ?', [(int) $join['id']]);

        Response::json([
            'id' => Util::uuidRaw($profile['uuid']),
            'name' => $profile['name'],
            'properties' => self::texturesProperties($profile, true, false),
            'profileActions' => [],
        ]);
    }

    public static function profile(array $params): void
    {
        $uuid = Util::uuidDashed((string) ($params['uuid'] ?? ''));
        $profile = $uuid !== '' ? Db::one('SELECT uuid, name, skin_url, cape_url FROM profiles WHERE uuid = ?', [$uuid]) : null;
        if (!$profile) {
            Response::noContent();
        }
        Response::json([
            'id' => Util::uuidRaw($profile['uuid']),
            'name' => $profile['name'],
            'properties' => self::texturesProperties($profile, ($_GET['unsigned'] ?? '') === 'false', true),
            'profileActions' => [],
        ]);
    }

    // ------------------------------------------------------------------
    // 角色查询
    // ------------------------------------------------------------------

    public static function profilesByNames(): void
    {
        $names = array_values(array_filter(Util::jsonBody(), 'is_string'));
        if (count($names) === 0) {
            Response::json([]);
        }
        if (count($names) > 100) {
            Response::yggError('IllegalArgumentException', 'Not more than 100 profile name per call is allowed.', 400);
        }
        $ph = implode(',', array_fill(0, count($names), '?'));
        $rows = Db::all("SELECT uuid, name FROM profiles WHERE name IN ({$ph})", $names);
        Response::json(array_map(fn ($p) => ['id' => Util::uuidRaw($p['uuid']), 'name' => $p['name']], $rows));
    }

    public static function profileByName(array $params): void
    {
        $name = (string) ($params['username'] ?? '');
        $profile = $name !== '' ? Db::one('SELECT uuid, name FROM profiles WHERE name = ? LIMIT 1', [$name]) : null;
        if (!$profile) {
            Response::noContent();
        }
        Response::json(['id' => Util::uuidRaw($profile['uuid']), 'name' => $profile['name']]);
    }

    public static function nameHistory(array $params): void
    {
        $uuid = Util::uuidDashed((string) ($params['uuid'] ?? ''));
        $profile = $uuid !== '' ? Db::one('SELECT name FROM profiles WHERE uuid = ? LIMIT 1', [$uuid]) : null;
        if (!$profile) {
            Response::yggError('NotFoundException', 'Not Found', 404);
        }
        Response::json([['name' => $profile['name']]]);
    }

    // ------------------------------------------------------------------
    // 客户端附加接口
    // ------------------------------------------------------------------

    public static function playerAttributes(): void
    {
        self::requireTokenUser();
        Response::json([
            'privileges' => self::privilegesPayload(),
            'profanityFilterPreferences' => ['profanityFilterOn' => false],
            'banStatus' => ['bannedScopes' => (object) []],
        ]);
    }

    public static function privileges(): void
    {
        self::requireTokenUser();
        Response::json(['privileges' => self::privilegesPayload()]);
    }

    public static function events(): void
    {
        $raw = (string) file_get_contents('php://input');
        if ($raw === '') {
            Response::noContent();
        }
        if (strlen($raw) > 65536) {
            Response::error('Payload too large', 413);
        }
        if (json_decode($raw, true) === null && json_last_error() !== JSON_ERROR_NONE) {
            Response::error('Invalid JSON', 400);
        }
        self::requireTokenUser();
        Response::noContent();
    }

    public static function playerCertificates(): void
    {
        $user = self::requireTokenUser();
        RateLimiter::check('certificates', (string) $user['id'], 10, 60, 60);
        self::ensureKeys();

        $profile = Db::one('SELECT uuid FROM profiles WHERE user_id = ? LIMIT 1', [(int) $user['id']]);
        if (!$profile) {
            Response::yggError('ForbiddenOperationException', 'Access token does not have a selected profile.', 400);
        }

        $config = ['digest_alg' => 'sha256', 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
        $res = openssl_pkey_new($config);
        if (!$res) {
            Response::yggError('ServerError', 'Could not generate keys.', 500);
        }
        openssl_pkey_export($res, $privatePem, null, $config);
        $privatePem = str_replace(['-----BEGIN PRIVATE KEY-----', '-----END PRIVATE KEY-----'], ['-----BEGIN RSA PRIVATE KEY-----', '-----END RSA PRIVATE KEY-----'], (string) $privatePem);

        $details = openssl_pkey_get_details($res);
        $der = base64_decode(str_replace(['-----BEGIN PUBLIC KEY-----', '-----END PUBLIC KEY-----', "\n", "\r"], '', $details['key']));
        $publicMojangPem = "-----BEGIN RSA PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 76, "\n") . "-----END RSA PUBLIC KEY-----\n";

        // 签名与返回的 expiresAt 使用完全相同的时间戳，确保客户端验签一致
        $now = time();
        $expiresAtSec = $now + 48 * 3600;
        $refreshedAfterSec = $now + 24 * 3600;
        $expiresMs = $expiresAtSec * 1000;

        $sigV1 = self::sign((string) $expiresMs . $publicMojangPem);
        $uuidBytes = hex2bin(Util::uuidRaw($profile['uuid']));
        $expiresBytes = pack('N2', intdiv($expiresMs, 0x100000000), $expiresMs & 0xFFFFFFFF);
        $sigV2 = self::sign($uuidBytes . $expiresBytes . $der);
        if ($sigV1 === null || $sigV2 === null) {
            Response::yggError('ServerError', 'Failed to sign public key.', 500);
        }

        Response::json([
            'keyPair' => ['privateKey' => $privatePem, 'publicKey' => $publicMojangPem],
            'publicKeySignature' => $sigV1,
            'publicKeySignatureV2' => $sigV2,
            'expiresAt' => (new DateTimeImmutable('@' . $expiresAtSec))->format('Y-m-d\TH:i:s.v\Z'),
            'refreshedAfter' => (new DateTimeImmutable('@' . $refreshedAfterSec))->format('Y-m-d\TH:i:s.v\Z'),
        ]);
    }

    public static function privacyBlocklist(): void
    {
        Response::json(['blockedProfiles' => []]);
    }

    /** GET /minecraftservices/minecraft/profile — 新版客户端查询当前玩家资料 */
    public static function mcProfile(): void
    {
        $user = self::requireTokenUser();
        $profile = Db::one('SELECT uuid, name, skin_url, cape_url FROM profiles WHERE user_id = ? LIMIT 1', [(int) $user['id']]);
        if (!$profile) {
            Response::yggError('NOT_FOUND', 'The server has not found anything matching the request URI', 404);
        }
        Response::json(self::formatMcProfile($profile));
    }

    /** GET /minecraftservices/minecraft/profile/name/{username}/available */
    public static function mcNameAvailable(array $params): void
    {
        self::requireTokenUser();
        $name = (string) ($params['username'] ?? '');
        if (!Util::validName($name)) {
            Response::json(['status' => 'NOT_ALLOWED']);
        }
        $exists = (bool) Db::one('SELECT id FROM profiles WHERE name = ? LIMIT 1', [$name]);
        Response::json(['status' => $exists ? 'DUPLICATE' : 'AVAILABLE']);
    }

    /** GET /minecraftservices/minecraft/profile/namechange */
    public static function mcNameChange(): void
    {
        $user = self::requireTokenUser();
        $created = !empty($user['created_at']) ? (new DateTimeImmutable((string) $user['created_at']))->format('Y-m-d\TH:i:s\Z') : gmdate('Y-m-d\TH:i:s\Z');
        Response::json(['nameChangeAllowed' => false, 'createdAt' => $created]);
    }

    /** GET /minecraftservices/rollout/v1/msamigration */
    public static function mcRolloutMsaMigration(): void
    {
        self::requireTokenUser();
        Response::json(['feature' => 'msamigration', 'rollout' => false]);
    }

    /** POST /minecraftservices/player/report — 兼容客户端举报接口 */
    public static function mcReport(): void
    {
        self::requireTokenUser();
        Response::noContent();
    }

    /** POST /minecraftservices/minecraft/profile/skins — 新版客户端上传/设置皮肤 */
    public static function mcUploadSkin(): void
    {
        $user = self::requireTokenUser();
        $profile = Db::one('SELECT uuid, name, skin_url, cape_url FROM profiles WHERE user_id = ? LIMIT 1', [(int) $user['id']]);
        if (!$profile) {
            Response::yggError('NOT_FOUND', 'Profile not found.', 404);
        }
        $contentType = strtolower($_SERVER['CONTENT_TYPE'] ?? '');
        if (str_contains($contentType, 'application/json')) {
            $body = Util::jsonBody();
            $url = trim((string) ($body['url'] ?? ''));
            if ($url === '' || !Util::isFetchableUrl($url)) {
                Response::yggError('IllegalArgumentException', 'Invalid skin URL.', 400);
            }
        } else {
            if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 5 * 1024 * 1024) {
                Response::yggError('IllegalArgumentException', 'File too large.', 413);
            }
            $tmp = self::extractUpload();
            if ($tmp === null) {
                Response::yggError('IllegalArgumentException', 'Invalid request.', 400);
            }
            $url = Account::validateAndStoreTexture($tmp, 'skin', is_uploaded_file($tmp), true);
        }
        Db::exec('UPDATE profiles SET skin_url = ? WHERE uuid = ?', [$url, $profile['uuid']]);
        $profile['skin_url'] = $url;
        Response::json(self::formatMcProfile($profile));
    }

    /** DELETE /minecraftservices/minecraft/profile/skins/active */
    public static function mcDeleteActiveSkin(): void
    {
        $user = self::requireTokenUser();
        $profile = Db::one('SELECT uuid FROM profiles WHERE user_id = ? LIMIT 1', [(int) $user['id']]);
        if ($profile) {
            Db::exec('UPDATE profiles SET skin_url = NULL WHERE uuid = ?', [$profile['uuid']]);
        }
        Response::noContent();
    }

    /** DELETE /minecraftservices/minecraft/profile/capes/active */
    public static function mcDeleteActiveCape(): void
    {
        $user = self::requireTokenUser();
        $profile = Db::one('SELECT uuid FROM profiles WHERE user_id = ? LIMIT 1', [(int) $user['id']]);
        if ($profile) {
            Db::exec('UPDATE profiles SET cape_url = NULL WHERE uuid = ?', [$profile['uuid']]);
        }
        Response::noContent();
    }

    private static function formatMcProfile(array $profile): array
    {
        $skins = [];
        if (!empty($profile['skin_url'])) {
            $skins[] = [
                'id' => Util::uuidRaw($profile['uuid']),
                'state' => 'ACTIVE',
                'url' => (string) $profile['skin_url'],
                'variant' => 'CLASSIC',
            ];
        }
        $capes = [];
        if (!empty($profile['cape_url'])) {
            $capes[] = [
                'id' => Util::uuidRaw($profile['uuid']),
                'state' => 'ACTIVE',
                'url' => (string) $profile['cape_url'],
                'alias' => 'Cape',
            ];
        }
        return [
            'id' => Util::uuidRaw($profile['uuid']),
            'name' => $profile['name'],
            'skins' => $skins,
            'capes' => $capes,
            'profileActions' => [],
        ];
    }

    public static function blockedServers(): void
    {
        $raw = trim((string) Config::get('BLOCKED_SERVERS', ''));
        if ($raw === '') {
            Response::noContent();
        }
        $lines = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $raw)), fn ($l) => $l !== ''));
        header('Content-Type: text/plain; charset=utf-8');
        echo implode("\n", $lines);
        exit;
    }

    // ------------------------------------------------------------------
    // 纹理上传 / 下发
    // ------------------------------------------------------------------

    /** PUT /api/user/profile/{uuid}/{textureType} */
    public static function uploadTexture(array $params): void
    {
        $user = self::requireTokenUser();
        $uuid = Util::uuidDashed((string) ($params['uuid'] ?? ''));
        $type = strtolower((string) ($params['textureType'] ?? ''));
        if ($uuid === '' || !in_array($type, ['skin', 'cape'], true)) {
            Response::yggError('IllegalArgumentException', 'Invalid request.', 400);
        }
        if (!Db::one('SELECT uuid FROM profiles WHERE uuid = ? AND user_id = ?', [$uuid, (int) $user['id']])) {
            Response::yggError('ForbiddenOperationException', 'Invalid token.', 403);
        }
        // 限制上传体积，避免超大请求耗尽内存
        if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 5 * 1024 * 1024) {
            Response::yggError('IllegalArgumentException', 'File too large.', 413);
        }
        $tmp = self::extractUpload();
        if ($tmp === null) {
            Response::yggError('IllegalArgumentException', 'Invalid request.', 400);
        }
        $url = Account::validateAndStoreTexture($tmp, $type, is_uploaded_file($tmp), true);

        Db::exec('UPDATE profiles SET ' . ($type === 'skin' ? 'skin_url' : 'cape_url') . ' = ? WHERE uuid = ?', [$url, $uuid]);
        Response::noContent();
    }

    /** DELETE /api/user/profile/{uuid}/{textureType} */
    public static function deleteTexture(array $params): void
    {
        $user = self::requireTokenUser();
        $uuid = Util::uuidDashed((string) ($params['uuid'] ?? ''));
        $type = strtolower((string) ($params['textureType'] ?? ''));
        if ($uuid === '' || !in_array($type, ['skin', 'cape'], true)) {
            Response::yggError('IllegalArgumentException', 'Invalid request.', 400);
        }
        if (!Db::one('SELECT uuid FROM profiles WHERE uuid = ? AND user_id = ?', [$uuid, (int) $user['id']])) {
            Response::yggError('ForbiddenOperationException', 'Invalid token.', 403);
        }
        Db::exec('UPDATE profiles SET ' . ($type === 'skin' ? 'skin_url' : 'cape_url') . ' = NULL WHERE uuid = ?', [$uuid]);
        Response::noContent();
    }

    /** GET /texture/{hash} — 按内容哈希读取并输出 PNG */
    public static function texture(array $params): void
    {
        $hash = str_ireplace('.png', '', (string) ($params['hash'] ?? ''));
        if (!preg_match('/^[a-f0-9]{64}$/i', $hash)) {
            http_response_code(404);
            exit;
        }
        $etag = '"' . strtolower($hash) . '"';
        if (trim($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
            http_response_code(304);
            exit;
        }
        $body = Storage::readTexture(strtolower($hash));
        if ($body === null) {
            http_response_code(404);
            exit;
        }
        header('Content-Type: image/png');
        header('Content-Length: ' . strlen($body));
        header('Cache-Control: public, max-age=31536000');
        header('ETag: ' . $etag);
        echo $body;
        exit;
    }

    /** GET /texture/{type}/{id} — 重定向到角色纹理 */
    public static function textureRedirect(array $params): void
    {
        $type = strtolower((string) ($params['type'] ?? ''));
        $id = (string) ($params['id'] ?? '');
        if (!in_array($type, ['skin', 'cape'], true) || $id === '') {
            http_response_code(404);
            exit;
        }
        $profile = Db::one('SELECT skin_url, cape_url FROM profiles WHERE uuid = ? LIMIT 1', [Util::uuidDashed($id)])
            ?? Db::one('SELECT skin_url, cape_url FROM profiles WHERE name = ? LIMIT 1', [$id]);
        $url = $profile ? ($type === 'skin' ? $profile['skin_url'] : $profile['cape_url']) : null;
        if (!$url || !Util::isFetchableUrl($url)) {
            http_response_code(404);
            exit;
        }
        header('Location: ' . $url, true, 302);
        exit;
    }

    /** GET /MinecraftSkins/{name}.png — 旧版启动器兼容 */
    public static function legacySkin(array $params): void
    {
        $name = (string) ($params['name'] ?? '');
        $profile = $name !== '' ? Db::one('SELECT skin_url FROM profiles WHERE name = ? LIMIT 1', [$name]) : null;
        $url = (string) ($profile['skin_url'] ?? '');
        // 仅抓取可安全访问的 http(s) 地址，禁止重定向跟随防止 SSRF
        if ($url === '' || !Util::isFetchableUrl($url)) {
            http_response_code(404);
            exit;
        }
        $body = '';
        $maxBytes = 5 * 1024 * 1024;
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$body, $maxBytes): int {
                if (strlen($body) + strlen($chunk) > $maxBytes) {
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        $ok = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($ok === false || $code !== 200 || !str_starts_with($body, "\x89PNG\r\n\x1a\n")) {
            http_response_code(404);
            exit;
        }
        header('Content-Type: image/png');
        header('Content-Length: ' . strlen($body));
        header('Cache-Control: public, max-age=31536000');
        echo $body;
        exit;
    }

    // ------------------------------------------------------------------
    // 内部方法
    // ------------------------------------------------------------------

    private static function privilegesPayload(): array
    {
        return [
            'onlineChat' => ['enabled' => true],
            'multiplayerServer' => ['enabled' => true],
            'multiplayerRealms' => ['enabled' => false],
            'telemetry' => ['enabled' => true],
            'optionalTelemetry' => ['enabled' => true],
        ];
    }

    /** 通过 Bearer accessToken 获取用户 */
    private static function requireTokenUser(): array
    {
        $token = Util::bearerToken();
        $user = $token ? Auth::userByToken($token) : null;
        if (!$user || (int) $user['is_disabled'] === 1 || (Config::requireEmailVerification() && (int) $user['email_verified'] === 0)) {
            Response::yggError('ForbiddenOperationException', 'Invalid token.', 403);
        }
        return $user;
    }
    /** 从 multipart / 原始请求体中提取上传的临时文件 */
    private static function extractUpload(): ?string
    {
        if (!empty($_FILES)) {
            foreach ($_FILES as $file) {
                if (is_array($file['tmp_name'])) {
                    $i = array_key_first($file['tmp_name']);
                    if ($i !== null && ($file['error'][$i] ?? 1) === UPLOAD_ERR_OK) {
                        return $file['tmp_name'][$i];
                    }
                } elseif (($file['error'] ?? 1) === UPLOAD_ERR_OK) {
                    return $file['tmp_name'];
                }
            }
            return null;
        }

        $raw = (string) file_get_contents('php://input');
        if ($raw === '') {
            return null;
        }
        $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
        if (stripos($contentType, 'multipart/form-data') !== false) {
            if (!preg_match('/boundary=(.+)$/i', $contentType, $m)) {
                return null;
            }
            foreach (explode('--' . trim($m[1], '"'), $raw) as $part) {
                $part = ltrim($part, "\r\n");
                $pos = strpos($part, "\r\n\r\n");
                if ($pos === false) {
                    continue;
                }
                if (str_contains(strtolower(substr($part, 0, $pos)), 'filename=')) {
                    $body = preg_replace("/(\r\n)?--$/", '', substr($part, $pos + 4));
                    $tmp = tempnam(sys_get_temp_dir(), 'yggtex_');
                    if ($tmp !== false) {
                        file_put_contents($tmp, $body);
                        return $tmp;
                    }
                }
            }
            return null;
        }

        $tmp = tempnam(sys_get_temp_dir(), 'yggtex_');
        if ($tmp === false) {
            return null;
        }
        file_put_contents($tmp, $raw);
        return $tmp;
    }

    /** 生成角色的 properties（textures，必要时附带签名） */
    private static function texturesProperties(array $profile, bool $sign, bool $uploadable): array
    {
        $textures = [
            'timestamp' => (int) (microtime(true) * 1000),
            'profileId' => Util::uuidRaw($profile['uuid']),
            'profileName' => $profile['name'],
            'textures' => [],
        ];
        if (!empty($profile['skin_url'])) {
            $textures['textures']['SKIN'] = ['url' => $profile['skin_url']];
        }
        if (!empty($profile['cape_url'])) {
            $textures['textures']['CAPE'] = ['url' => $profile['cape_url']];
        }

        $value = base64_encode(json_encode($textures, JSON_UNESCAPED_SLASHES));
        $prop = ['name' => 'textures', 'value' => $value];
        if ($sign && ($sig = self::sign($value)) !== null) {
            $prop['signature'] = $sig;
        }

        $properties = [$prop];
        if ($uploadable) {
            $properties[] = ['name' => 'uploadableTextures', 'value' => 'skin,cape'];
        }
        return $properties;
    }

    // ------------------------------------------------------------------
    // 密钥与签名
    // ------------------------------------------------------------------

    private static function keysDir(): string
    {
        return dirname(__DIR__) . '/keys';
    }

    private static function ensureKeys(): void
    {
        $dir = self::keysDir();
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $priv = $dir . '/private.pem';
        $pub = $dir . '/public.pem';
        if (is_file($priv) && filesize($priv) > 0 && is_file($pub)) {
            return;
        }

        $config = ['digest_alg' => 'sha1', 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
        $res = openssl_pkey_new($config) ?: openssl_pkey_new();
        if (!$res) {
            error_log('OpenSSL key generation failed: ' . openssl_error_string());
            return;
        }
        openssl_pkey_export($res, $privPem, null, $config) || openssl_pkey_export($res, $privPem);
        $details = openssl_pkey_get_details($res);
        if ($privPem && !empty($details['key'])) {
            file_put_contents($priv, $privPem);
            file_put_contents($pub, $details['key']);
        }
    }

    private static function publicKeyPem(): string
    {
        $pub = self::keysDir() . '/public.pem';
        $key = is_file($pub) ? (string) file_get_contents($pub) : '';
        return str_replace("\r\n", "\n", $key);
    }

    /** 使用服务端私钥签名（SHA1，兼容 Yggdrasil 纹理签名） */
    private static function sign(string $data): ?string
    {
        self::ensureKeys();
        $privFile = self::keysDir() . '/private.pem';
        if (!is_file($privFile)) {
            return null;
        }
        $key = openssl_pkey_get_private((string) file_get_contents($privFile));
        if (!$key) {
            error_log('Invalid private key: ' . openssl_error_string());
            return null;
        }
        $signature = '';
        if (!openssl_sign($data, $signature, $key, OPENSSL_ALGO_SHA1)) {
            return null;
        }
        return base64_encode($signature);
    }
}
