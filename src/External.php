<?php

declare(strict_types=1);

/**
 * External.php — 第三方账号集成
 * OAuth：通过 GitHub/Google/Discord/Microsoft 等登录或绑定。
 * Official：微软账号正版验证，同步官方角色名 / UUID / 皮肤 / 披风。
 */
final class OAuth
{
    private const STATE_TTL = 1800;

    /** 已启用的提供商（登录页用） */
    public static function providers(): void
    {
        Response::json(['providers' => Db::all('SELECT `key`, name FROM oauth_providers WHERE enabled = 1 ORDER BY id')]);
    }

    /** 当前登录用户可绑定的提供商 */
    public static function listProviders(): void
    {
        $user = Auth::requireUser();
        $providers = Db::all('SELECT `key`, name FROM oauth_providers WHERE enabled = 1 ORDER BY id');
        foreach ($providers as &$p) {
            $p['isBound'] = (bool) Db::one(
                'SELECT 1 FROM oauth_links WHERE provider = ? AND user_id = ? LIMIT 1',
                [$p['key'], (int) $user['id']]
            );
        }
        unset($p);
        Response::json(['providers' => $providers]);
    }

    public static function redirect(array $params): void
    {
        $key = (string) ($params['provider'] ?? '');
        $provider = self::loadProvider($key);
        if (!$provider) {
            Response::error('Provider not configured', 400);
        }

        header('Location: ' . self::buildAuthorizeUrl($key, $provider, ['ts' => time()]), true, 302);
        exit;
    }

    /** 已登录用户获取绑定跳转地址（避免在 URL 中传递 Bearer 令牌） */
    public static function bindUrl(array $params): void
    {
        $user = Auth::requireUser();
        $key = (string) ($params['provider'] ?? '');
        $provider = self::loadProvider($key);
        if (!$provider) {
            Response::error('Provider not configured', 400);
        }

        Response::json(['url' => self::buildAuthorizeUrl($key, $provider, ['ts' => time(), 'uid' => (int) $user['id']])]);
    }

    private static function buildAuthorizeUrl(string $key, array $provider, array $state): string
    {
        $query = http_build_query([
            'response_type' => 'code',
            'client_id' => $provider['client_id'],
            'redirect_uri' => Config::baseUrl() . "/oauth/{$key}/callback",
            'scope' => $provider['scope'],
            'state' => self::signState($state),
        ]);
        return $provider['authorize_url'] . '?' . $query;
    }

    public static function callback(array $params): void
    {
        $key = (string) ($params['provider'] ?? '');
        $provider = self::loadProvider($key);
        $code = (string) ($_GET['code'] ?? '');
        $state = self::verifyState((string) ($_GET['state'] ?? ''));
        if (!$provider || $code === '' || $state === null) {
            self::redirectError('Invalid request');
        }

        try {
            $token = self::exchangeToken($provider, $code, $key);
            $info = self::fetchUserInfo($key, $provider, $token);
        } catch (Throwable $e) {
            self::redirectError('OAuth failed: ' . $e->getMessage());
        }

        $providerUserId = (string) ($info['id'] ?? '');
        if ($providerUserId === '') {
            self::redirectError('Invalid user info from provider');
        }

        // A. 绑定到已登录用户
        if (isset($state['uid'])) {
            $target = (int) $state['uid'];
            $existing = Db::one('SELECT user_id FROM oauth_links WHERE provider = ? AND provider_user_id = ?', [$key, $providerUserId]);
            if ($existing && (int) $existing['user_id'] !== $target) {
                self::redirectError('This account is already linked to another user.');
            }
            if (!$existing) {
                Db::exec('INSERT INTO oauth_links (user_id, provider, provider_user_id, created_at) VALUES (?, ?, ?, NOW())', [$target, $key, $providerUserId]);
            }
            self::redirectSuccess(['message' => '绑定成功']);
            return;
        }

        // B. 已有绑定 → 校验账号状态后通过一次性登录码回跳
        $linked = Db::one(
            'SELECT u.* FROM oauth_links l JOIN users u ON u.id = l.user_id WHERE l.provider = ? AND l.provider_user_id = ?',
            [$key, $providerUserId]
        );
        if ($linked) {
            self::finishOAuthLogin($linked);
            return;
        }

        // C. 仅当第三方邮箱已验证时，才允许自动匹配并绑定已有用户（防止未验证邮箱接管账号）
        $email = trim((string) ($info['email'] ?? ''));
        if ($email !== '' && !empty($info['email_verified']) && ($byEmail = Db::one('SELECT * FROM users WHERE email = ? LIMIT 1', [$email]))) {
            if ((int) $byEmail['is_disabled'] === 1) {
                self::redirectError('Account is disabled');
            }
            if (Config::requireEmailVerification() && (int) $byEmail['email_verified'] === 0) {
                self::redirectError('Email not verified');
            }
            Db::exec('INSERT INTO oauth_links (user_id, provider, provider_user_id, created_at) VALUES (?, ?, ?, NOW())', [(int) $byEmail['id'], $key, $providerUserId]);
            self::finishOAuthLogin($byEmail);
            return;
        }

        // D. 未匹配 → 交由前端选择注册或绑定已有账号
        $pending = bin2hex(random_bytes(32));
        Db::exec(
            'INSERT INTO oauth_pending_states (token, data, expires_at, created_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 30 MINUTE), NOW())',
            [$pending, json_encode(['type' => 'bind', 'provider' => $key, 'id' => $providerUserId, 'name' => $info['username'] ?? 'User', 'email' => $email])]
        );
        header('Location: ' . Config::baseUrl() . '/oauth-bind?pending=' . urlencode($pending) . '&provider=' . urlencode($key), true, 302);
        exit;
    }

    /** 校验账号状态并签发一次性短期登录码，避免在重定向 URL 中暴露 accessToken */
    private static function finishOAuthLogin(array $user): void
    {
        if ((int) $user['is_disabled'] === 1) {
            self::redirectError('Account is disabled');
        }
        if (Config::requireEmailVerification() && (int) $user['email_verified'] === 0) {
            self::redirectError('Email not verified');
        }
        $code = bin2hex(random_bytes(32));
        Db::exec(
            'INSERT INTO oauth_pending_states (token, data, expires_at, created_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 60 SECOND), NOW())',
            [$code, json_encode(['type' => 'login', 'uid' => (int) $user['id']])]
        );
        self::redirectSuccess(['code' => $code]);
    }

    /** 前端用一次性登录码换取 accessToken */
    public static function exchange(): void
    {
        $code = trim((string) (Util::jsonBody()['code'] ?? ''));
        $row = $code !== '' ? Db::one('SELECT data, expires_at FROM oauth_pending_states WHERE token = ?', [$code]) : null;
        if (!$row || strtotime((string) $row['expires_at']) < time()) {
            Response::error('Invalid code', 400);
        }
        $data = json_decode((string) $row['data'], true);
        if (!is_array($data) || ($data['type'] ?? '') !== 'login' || empty($data['uid'])) {
            Response::error('Invalid code', 400);
        }
        Db::exec('DELETE FROM oauth_pending_states WHERE token = ?', [$code]);

        $user = Db::one('SELECT * FROM users WHERE id = ? LIMIT 1', [(int) $data['uid']]);
        if (!$user || (int) $user['is_disabled'] === 1) {
            Response::error('Forbidden', 403);
        }
        if (Config::requireEmailVerification() && (int) $user['email_verified'] === 0) {
            Response::error('Email not verified', 403);
        }
        $tokens = Auth::createToken((int) $user['id']);
        Response::json(['accessToken' => $tokens['accessToken'], 'clientToken' => $tokens['clientToken']]);
    }

    public static function confirm(): void
    {
        $body = Util::jsonBody();
        $pending = (string) ($body['pending_token'] ?? '');
        $row = $pending !== '' ? Db::one('SELECT data, expires_at FROM oauth_pending_states WHERE token = ?', [$pending]) : null;
        if (!$row || strtotime((string) $row['expires_at']) < time()) {
            Response::error('Invalid token', 400);
        }
        $decoded = json_decode((string) $row['data'], true);
        $data = is_array($decoded) ? $decoded : [];
        if (($data['type'] ?? 'bind') !== 'bind') {
            Response::error('Invalid token', 400);
        }
        $key = (string) ($data['provider'] ?? '');
        $providerUserId = (string) ($data['id'] ?? '');
        if ($key === '' || $providerUserId === '' || Db::one('SELECT id FROM oauth_links WHERE provider = ? AND provider_user_id = ?', [$key, $providerUserId])) {
            Response::error('Already linked', 400);
        }

        $action = (string) ($body['action'] ?? '');
        if ($action === 'login') {
            $username = trim((string) ($body['username'] ?? ''));
            $password = (string) ($body['password'] ?? '');
            if ($username === '' || $password === '') {
                Response::error('Missing fields', 422);
            }
            RateLimiter::check('oauth_confirm_login', Util::clientIp() . ':' . strtolower($username));
            $user = Db::one('SELECT * FROM users WHERE username = ? OR email = ? LIMIT 1', [$username, $username]);
            if (!$user || !password_verify($password, $user['password_hash'])) {
                Response::error('Invalid credentials', 403);
            }
            if ((int) $user['is_disabled'] === 1) {
                Response::error('Forbidden', 403);
            }
            if (Config::requireEmailVerification() && (int) $user['email_verified'] === 0) {
                Response::error('Email not verified', 403);
            }
            RateLimiter::reset('oauth_confirm_login', Util::clientIp() . ':' . strtolower($username));
            $userId = (int) $user['id'];
            $requiresVerification = false;
        } elseif ($action === 'register') {
            $username = trim((string) ($body['username'] ?? ''));
            $email = trim((string) ($body['email'] ?? ''));
            $password = (string) ($body['password'] ?? '');
            $created = Account::createUser($username, $email, $password);
            $userId = (int) $created['id'];
            $requiresVerification = $created['verified'] === 0;
        } else {
            Response::error('Invalid action', 400);
        }

        Db::exec('INSERT INTO oauth_links (user_id, provider, provider_user_id, created_at) VALUES (?, ?, ?, NOW())', [$userId, $key, $providerUserId]);
        Db::exec('DELETE FROM oauth_pending_states WHERE token = ?', [$pending]);

        if ($requiresVerification) {
            Response::json(['ok' => true, 'requires_email_verification' => true]);
        }
        $tokens = Auth::createToken($userId);
        Response::json(['accessToken' => $tokens['accessToken'], 'clientToken' => $tokens['clientToken']]);
    }

    public static function unbind(array $params): void
    {
        $user = Auth::requireUser();
        $key = (string) ($params['provider'] ?? '');
        if ($key === '') {
            Response::error('Provider key is required', 400);
        }
        Db::exec('DELETE FROM oauth_links WHERE provider = ? AND user_id = ?', [$key, (int) $user['id']]);
        Response::json(['message' => 'Unbound successfully']);
    }

    // ------------------------------------------------------------------

    private static function loadProvider(string $key): ?array
    {
        return $key !== ''
            ? Db::one('SELECT * FROM oauth_providers WHERE `key` = ? AND enabled = 1 LIMIT 1', [$key])
            : null;
    }

    private static function signState(array $data): string
    {
        $json = (string) json_encode($data);
        return base64_encode($json . '.' . hash_hmac('sha256', $json, Config::appSecret()));
    }

    private static function verifyState(string $state): ?array
    {
        $decoded = base64_decode($state, true);
        if ($decoded === false || !str_contains($decoded, '.')) {
            return null;
        }
        [$json, $sig] = explode('.', $decoded, 2);
        if (!hash_equals(hash_hmac('sha256', $json, Config::appSecret()), $sig)) {
            return null;
        }
        $data = json_decode($json, true);
        if (!is_array($data) || !isset($data['ts']) || time() - $data['ts'] > self::STATE_TTL) {
            return null;
        }
        return $data;
    }

    private static function exchangeToken(array $provider, string $code, string $key): string
    {
        $resp = self::curlJson((string) $provider['token_url'], [
            'grant_type' => 'authorization_code',
            'client_id' => $provider['client_id'],
            'client_secret' => $provider['client_secret'],
            'code' => $code,
            'redirect_uri' => Config::baseUrl() . "/oauth/{$key}/callback",
        ], ['Accept: application/json']);
        $token = $resp['access_token'] ?? '';
        if ($token === '') {
            throw new RuntimeException('OAuth token exchange failed');
        }
        return (string) $token;
    }

    private static function fetchUserInfo(string $key, array $provider, string $token): array
    {
        $headers = ['Authorization: Bearer ' . $token, 'Accept: application/json'];
        if ($key === 'github') {
            $headers[] = 'User-Agent: Yggdrasil-Auth';
        }
        $user = self::curlJson((string) $provider['user_url'], [], $headers, 'GET');

        // GitHub 邮箱需检查 verified 状态，避免未验证邮箱自动绑定已有账号
        $githubEmailVerified = false;
        if ($key === 'github') {
            $emails = self::curlJson('https://api.github.com/user/emails', [], $headers, 'GET');
            if (is_array($emails)) {
                foreach ($emails as $e) {
                    if (!empty($e['primary']) && !empty($e['verified']) && !empty($e['email'])) {
                        $user['email'] = $e['email'];
                        $githubEmailVerified = true;
                        break;
                    }
                }
            }
        }

        return match ($key) {
            'github' => ['id' => $user['id'] ?? '', 'username' => $user['login'] ?? '', 'email' => $user['email'] ?? '', 'email_verified' => $githubEmailVerified],
            'google' => ['id' => $user['sub'] ?? '', 'username' => $user['name'] ?? ($user['email'] ?? ''), 'email' => $user['email'] ?? '', 'email_verified' => !empty($user['email_verified'])],
            'discord' => ['id' => $user['id'] ?? '', 'username' => $user['username'] ?? '', 'email' => $user['email'] ?? '', 'email_verified' => !empty($user['verified'])],
            'microsoft' => ['id' => $user['id'] ?? '', 'username' => $user['displayName'] ?? ($user['userPrincipalName'] ?? ''), 'email' => $user['userPrincipalName'] ?? '', 'email_verified' => !empty($user['userPrincipalName'])],
            default => ['id' => $user['sub'] ?? ($user['id'] ?? ''), 'username' => $user['name'] ?? '', 'email' => $user['email'] ?? '', 'email_verified' => !empty($user['email_verified'])],
        };
    }

    private static function curlJson(string $url, array $data, array $headers, string $method = 'POST'): array
    {
        $ch = curl_init();
        if ($method === 'GET' && $data) {
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($data);
        } elseif ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($data));
        }
        curl_setopt_array($ch, [CURLOPT_URL => $url, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 20]);
        $result = curl_exec($ch);
        curl_close($ch);
        $decoded = json_decode((string) $result, true);
        return is_array($decoded) ? $decoded : [];
    }

    private static function redirectSuccess(array $params): void
    {
        header('Location: ' . Config::baseUrl() . '/auth-callback?' . http_build_query($params), true, 302);
        exit;
    }

    private static function redirectError(string $message): void
    {
        header('Location: ' . Config::baseUrl() . '/auth-callback?error=' . urlencode($message), true, 302);
        exit;
    }
}

/**
 * Official — 微软账号正版验证与同步。
 */
final class Official
{
    public static function health(): void
    {
        Auth::requireAdmin();
        $probes = [
            'ms_openid' => 'https://login.microsoftonline.com/consumers/v2.0/.well-known/openid-configuration',
            'mc_profile' => 'https://api.minecraftservices.com/minecraft/profile',
        ];
        $results = [];
        foreach ($probes as $k => $url) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_NOBODY => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10]);
            curl_exec($ch);
            $results[$k] = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
        }
        Response::json(['curl' => function_exists('curl_init'), 'openssl' => extension_loaded('openssl'), 'results' => $results]);
    }

    public static function msAuthUrl(): void
    {
        $user = Auth::requireUser();
        $cfg = Config::microsoft();
        if ($cfg['client_id'] === '' || $cfg['client_secret'] === '') {
            Response::error('Microsoft auth not configured', 500);
        }
        $state = bin2hex(random_bytes(16));
        Db::exec(
            'INSERT INTO oauth_states (provider, state, user_id, expires_at, created_at) VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL 10 MINUTE), NOW())',
            ['microsoft', $state, (int) $user['id']]
        );
        $query = http_build_query([
            'client_id' => $cfg['client_id'],
            'response_type' => 'code',
            'redirect_uri' => $cfg['redirect_uri'],
            'scope' => 'XboxLive.signin offline_access',
            'state' => $state,
            'prompt' => 'select_account',
        ]);
        Response::json(['url' => 'https://login.microsoftonline.com/' . rawurlencode($cfg['tenant']) . '/oauth2/v2.0/authorize?' . $query]);
    }

    public static function msExchange(): void
    {
        $user = Auth::requireUser();
        $body = Util::jsonBody();
        $code = trim((string) ($body['code'] ?? ''));
        $state = trim((string) ($body['state'] ?? ''));
        if ($code === '' || $state === '') {
            Response::error('Missing code/state', 422);
        }
        $row = Db::one('SELECT id, user_id FROM oauth_states WHERE provider = ? AND state = ? AND expires_at > NOW() LIMIT 1', ['microsoft', $state]);
        if (!$row || (int) $row['user_id'] !== (int) $user['id']) {
            Response::error('Invalid state', 400);
        }
        Db::exec('DELETE FROM oauth_states WHERE id = ?', [(int) $row['id']]);

        $cfg = Config::microsoft();
        $msToken = self::msToken($cfg, $code);
        $xbl = self::postJson('https://user.auth.xboxlive.com/user/authenticate', [
            'Properties' => ['AuthMethod' => 'RPS', 'SiteName' => 'user.auth.xboxlive.com', 'RpsTicket' => 'd=' . $msToken],
            'RelyingParty' => 'http://auth.xboxlive.com',
            'TokenType' => 'JWT',
        ]);
        $xsts = self::postJson('https://xsts.auth.xboxlive.com/xsts/authorize', [
            'Properties' => ['SandboxId' => 'RETAIL', 'UserTokens' => [$xbl['Token'] ?? '']],
            'RelyingParty' => 'rp://api.minecraftservices.com/',
            'TokenType' => 'JWT',
        ]);
        $uhs = $xsts['DisplayClaims']['xui'][0]['uhs'] ?? '';
        if (empty($xbl['Token']) || $uhs === '') {
            Response::error('Xbox Live auth failed', 401);
        }
        $mc = self::postJson('https://api.minecraftservices.com/authentication/login_with_xbox', [
            'identityToken' => 'XBL3.0 x=' . $uhs . ';' . $xsts['Token'],
        ]);
        if (empty($mc['access_token'])) {
            Response::error('Minecraft auth failed', 401);
        }

        self::syncProfile($user, self::fetchProfile((string) $mc['access_token']));
    }

    public static function verifyAndSync(): void
    {
        $user = Auth::requireUser();
        $accessToken = trim((string) (Util::jsonBody()['access_token'] ?? ''));
        if ($accessToken === '') {
            Response::error('Missing access_token', 422);
        }
        self::syncProfile($user, self::fetchProfile($accessToken));
    }

    // ------------------------------------------------------------------

    private static function syncProfile(array $user, array $profile): void
    {
        $uuidNoDash = (string) ($profile['id'] ?? '');
        $name = (string) ($profile['name'] ?? '');
        if ($uuidNoDash === '' || !Util::validName($name)) {
            Response::error('Official profile invalid', 400);
        }
        $uuid = Util::uuidDashed($uuidNoDash);
        $skin = self::pickTexture($profile['skins'] ?? []);
        $cape = self::pickTexture($profile['capes'] ?? []);

        $byUuid = Db::one('SELECT user_id FROM profiles WHERE uuid = ? LIMIT 1', [$uuid]);
        if ($byUuid && (int) $byUuid['user_id'] !== (int) $user['id']) {
            Response::error('Profile already bound to another user', 409);
        }
        $byName = Db::one('SELECT user_id FROM profiles WHERE name = ? LIMIT 1', [$name]);
        if ($byName && (int) $byName['user_id'] !== (int) $user['id']) {
            Response::error('Name already taken', 409);
        }

        if ($byUuid) {
            Db::exec('UPDATE profiles SET name = ?, skin_url = ?, cape_url = ? WHERE uuid = ?', [$name, $skin, $cape, $uuid]);
        } else {
            Db::exec('INSERT INTO profiles (uuid, user_id, name, skin_url, cape_url, created_at) VALUES (?, ?, ?, ?, ?, NOW())', [$uuid, (int) $user['id'], $name, $skin, $cape]);
        }
        Response::json(['uuid' => $uuid, 'name' => $name, 'skin_url' => $skin, 'cape_url' => $cape]);
    }

    private static function msToken(array $cfg, string $code): string
    {
        $resp = self::postForm('https://login.microsoftonline.com/' . rawurlencode($cfg['tenant']) . '/oauth2/v2.0/token', [
            'client_id' => $cfg['client_id'],
            'client_secret' => $cfg['client_secret'],
            'code' => $code,
            'grant_type' => 'authorization_code',
            'redirect_uri' => $cfg['redirect_uri'],
        ]);
        if (empty($resp['access_token'])) {
            Response::error('Microsoft token exchange failed', 400);
        }
        return (string) $resp['access_token'];
    }

    private static function fetchProfile(string $accessToken): array
    {
        $ch = curl_init('https://api.minecraftservices.com/minecraft/profile');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $accessToken, 'Accept: application/json'],
            CURLOPT_TIMEOUT => 20,
        ]);
        $resp = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($resp === false || $code < 200 || $code >= 300) {
            Response::error('Official verification failed', 401, ['status' => $code]);
        }
        return (array) json_decode((string) $resp, true);
    }

    private static function pickTexture(array $list): ?string
    {
        foreach ($list as $item) {
            if (($item['state'] ?? '') === 'ACTIVE' && !empty($item['url'])) {
                return (string) $item['url'];
            }
        }
        return !empty($list[0]['url']) ? (string) $list[0]['url'] : null;
    }

    private static function postJson(string $url, array $payload): array
    {
        return self::request($url, (string) json_encode($payload), 'application/json');
    }

    private static function postForm(string $url, array $payload): array
    {
        return self::request($url, http_build_query($payload), 'application/x-www-form-urlencoded');
    }

    private static function request(string $url, string $body, string $contentType): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: ' . $contentType],
            CURLOPT_TIMEOUT => 20,
        ]);
        $resp = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($resp === false || $code < 200 || $code >= 300) {
            Response::error('Request failed', 400, ['status' => $code]);
        }
        return (array) json_decode((string) $resp, true);
    }
}
