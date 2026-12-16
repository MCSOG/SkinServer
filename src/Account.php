<?php

declare(strict_types=1);

/**
 * Account.php — 用户账户
 * 注册、登录、角色管理、皮肤/披风上传、邮箱验证。
 */
final class Account
{
    public static function register(): void
    {
        $body = Util::jsonBody();
        $email = trim((string) ($body['email'] ?? ''));
        $username = trim((string) ($body['username'] ?? ''));
        $password = (string) ($body['password'] ?? '');

        if ($email === '' || $username === '' || $password === '') {
            Response::error('Missing fields', 422);
        }
        RateLimiter::check('register', Util::clientIp() . ':' . strtolower($email));
        $created = self::createUser($username, $email, $password);
        RateLimiter::reset('register', Util::clientIp() . ':' . strtolower($email));

        Response::json(['ok' => true, 'requires_email_verification' => $created['verified'] === 0]);
    }

    /** 校验并创建普通用户（供注册与 OAuth 注册复用） */
    public static function createUser(string $username, string $email, string $password): array
    {
        if ($email === '' || $username === '' || $password === '') {
            Response::error('Missing fields', 422);
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            Response::error('Invalid email', 422);
        }
        if (!Util::validName($username)) {
            Response::error('Invalid username', 422);
        }
        if (strlen($password) < 6) {
            Response::error('Password too short (min 6)', 422);
        }
        if (Db::one('SELECT id FROM users WHERE email = ? OR username = ?', [$email, $username])) {
            Response::error('User already exists', 409);
        }

        $verified = Config::requireEmailVerification() ? 0 : 1;
        $userId = Db::insert(
            'INSERT INTO users (uuid, email, username, password_hash, role, email_verified, is_disabled, created_at)
             VALUES (?, ?, ?, ?, ?, ?, 0, NOW())',
            [Util::uuid(), $email, $username, password_hash($password, PASSWORD_DEFAULT), 'user', $verified]
        );
        if ($verified === 0) {
            self::sendVerificationFor($userId, $email);
        }
        return ['id' => $userId, 'verified' => $verified];
    }

    public static function login(): void
    {
        $body = Util::jsonBody();
        $username = trim((string) ($body['username'] ?? ''));
        $password = (string) ($body['password'] ?? '');
        if ($username === '' || $password === '') {
            Response::error('Missing fields', 422);
        }

        RateLimiter::check('login', Util::clientIp() . ':' . strtolower($username));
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
        RateLimiter::reset('login', Util::clientIp() . ':' . strtolower($username));

        $tokens = Auth::createToken((int) $user['id']);
        Response::json([
            'accessToken' => $tokens['accessToken'],
            'clientToken' => $tokens['clientToken'],
            'user' => self::publicUser($user),
        ]);
    }

    public static function logout(): void
    {
        if ($token = Util::bearerToken()) {
            Db::exec('DELETE FROM access_tokens WHERE access_token = ?', [$token]);
        }
        Response::noContent();
    }

    public static function me(): void
    {
        Response::json(self::publicUser(Auth::requireUser()));
    }

    // ------------------------------------------------------------------
    // 角色
    // ------------------------------------------------------------------

    public static function listProfiles(): void
    {
        $user = Auth::requireUser();
        Response::json([
            'profiles' => Db::all('SELECT uuid, name, skin_url, cape_url FROM profiles WHERE user_id = ?', [(int) $user['id']]),
        ]);
    }

    public static function createProfile(): void
    {
        $user = Auth::requireUser();
        $name = trim((string) (Util::jsonBody()['name'] ?? ''));
        if (!Util::validName($name)) {
            Response::error('Invalid name', 422);
        }
        if (Db::one('SELECT id FROM profiles WHERE name = ?', [$name])) {
            Response::error('Name already taken', 409);
        }
        $uuid = Util::uuid();
        Db::exec('INSERT INTO profiles (uuid, user_id, name, created_at) VALUES (?, ?, ?, NOW())', [$uuid, (int) $user['id'], $name]);
        Response::json(['uuid' => $uuid, 'name' => $name]);
    }

    public static function updateProfile(array $params): void
    {
        $user = Auth::requireUser();
        $uuid = Util::uuidDashed((string) ($params['uuid'] ?? ''));
        if ($uuid === '' || !Db::one('SELECT uuid FROM profiles WHERE uuid = ? AND user_id = ?', [$uuid, (int) $user['id']])) {
            Response::error('Profile not found', 404);
        }
        $body = Util::jsonBody();
        $skin = trim((string) ($body['skin_url'] ?? ''));
        $cape = trim((string) ($body['cape_url'] ?? ''));
        if ($skin !== '' && !Util::isFetchableUrl($skin)) {
            Response::error('Invalid skin URL', 422);
        }
        if ($cape !== '' && !Util::isFetchableUrl($cape)) {
            Response::error('Invalid cape URL', 422);
        }
        Db::exec(
            'UPDATE profiles SET skin_url = ?, cape_url = ? WHERE uuid = ? AND user_id = ?',
            [$skin !== '' ? $skin : null, $cape !== '' ? $cape : null, $uuid, (int) $user['id']]
        );
        Response::json(['ok' => true]);
    }

    public static function deleteProfile(array $params): void
    {
        $user = Auth::requireUser();
        $uuid = Util::uuidDashed((string) ($params['uuid'] ?? ''));
        if ($uuid === '' || Db::exec('DELETE FROM profiles WHERE uuid = ? AND user_id = ?', [$uuid, (int) $user['id']]) === 0) {
            Response::error('Profile not found', 404);
        }
        Response::json(['ok' => true]);
    }

    // ------------------------------------------------------------------
    // 皮肤 / 披风（控制台上传）
    // ------------------------------------------------------------------

    public static function uploadSkin(array $params): void
    {
        self::uploadTexture($params, 'skin_url', 'skin');
    }

    public static function uploadCape(array $params): void
    {
        self::uploadTexture($params, 'cape_url', 'cape');
    }

    public static function deleteSkin(array $params): void
    {
        self::deleteTexture($params, 'skin_url');
    }

    public static function deleteCape(array $params): void
    {
        self::deleteTexture($params, 'cape_url');
    }

    private static function uploadTexture(array $params, string $column, string $kind): void
    {
        $user = Auth::requireUser();
        $uuid = Util::uuidDashed((string) ($params['uuid'] ?? ''));
        if ($uuid === '' || !Db::one('SELECT uuid FROM profiles WHERE uuid = ? AND user_id = ?', [$uuid, (int) $user['id']])) {
            Response::error('Profile not found', 404);
        }
        if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
            Response::error('Upload failed', 400);
        }

        $url = self::validateAndStoreTexture($_FILES['file']['tmp_name'], $kind, true, false);
        Db::exec("UPDATE profiles SET {$column} = ? WHERE uuid = ?", [$url, $uuid]);
        Response::json(['url' => $url]);
    }

    /** 校验 PNG 体积、格式、尺寸并写入存储，返回访问 URL（供控制台与 Yggdrasil 共用） */
    public static function validateAndStoreTexture(string $tmp, string $kind, bool $isUpload, bool $yggError = false): string
    {
        $fail = static function (string $msg, int $status) use ($tmp, $isUpload, $yggError): void {
            if (!$isUpload) {
                @unlink($tmp);
            }
            if ($yggError) {
                Response::yggError('IllegalArgumentException', $msg, $status);
            }
            Response::error($msg, $status);
        };

        if ((filesize($tmp) ?: 0) > 5 * 1024 * 1024) {
            $fail('File too large', 413);
        }
        $info = @getimagesize($tmp);
        if (!$info || ($info['mime'] ?? '') !== 'image/png') {
            $fail('Invalid image', $yggError ? 400 : 422);
        }
        [$w, $h] = [(int) $info[0], (int) $info[1]];
        if ($kind === 'skin') {
            if ($w < 64 || $h < 32 || $w % 64 !== 0 || !($h === $w || $h * 2 === $w)) {
                $fail('Invalid skin dimensions', $yggError ? 400 : 422);
            }
        } else {
            if ($w < 64 || $h < 32 || $w % 64 !== 0 || $h % 32 !== 0 || $w !== $h * 2) {
                $fail('Invalid cape dimensions', $yggError ? 400 : 422);
            }
        }
        if ($w > 2048 || $h > 2048) {
            $fail('Image too large', 413);
        }
        if (function_exists('imagecreatefrompng')) {
            $img = @imagecreatefrompng($tmp);
            if ($img === false) {
                $fail('Invalid PNG image', $yggError ? 400 : 422);
            }
            imagedestroy($img);
        }

        $hash = (string) hash_file('sha256', $tmp);
        Storage::putTexture($hash, $tmp, 'image/png', $isUpload);
        if (!$isUpload) {
            @unlink($tmp);
        }
        return Config::baseUrl() . '/texture/' . $hash;
    }

    private static function deleteTexture(array $params, string $column): void
    {
        $user = Auth::requireUser();
        $uuid = Util::uuidDashed((string) ($params['uuid'] ?? ''));
        if ($uuid === '' || !Db::one('SELECT uuid FROM profiles WHERE uuid = ? AND user_id = ?', [$uuid, (int) $user['id']])) {
            Response::error('Profile not found', 404);
        }
        Db::exec("UPDATE profiles SET {$column} = NULL WHERE uuid = ?", [$uuid]);
        Response::json(['ok' => true]);
    }

    // ------------------------------------------------------------------
    // 邮箱验证
    // ------------------------------------------------------------------

    public static function verifyEmail(): void
    {
        $token = trim((string) (Util::jsonBody()['token'] ?? ''));
        $row = $token !== '' ? Db::one('SELECT id, user_id, expires_at, used_at FROM email_verifications WHERE token = ?', [$token]) : null;
        if (!$row) {
            Response::error('Invalid token', 400);
        }
        if (!empty($row['used_at'])) {
            Response::error('Token already used', 400);
        }
        if (strtotime((string) $row['expires_at']) < time()) {
            Response::error('Token expired', 400);
        }
        Db::exec('UPDATE users SET email_verified = 1 WHERE id = ?', [(int) $row['user_id']]);
        Db::exec('UPDATE email_verifications SET used_at = NOW() WHERE id = ?', [(int) $row['id']]);
        Response::json(['ok' => true]);
    }

    public static function resendVerification(): void
    {
        $email = trim((string) (Util::jsonBody()['email'] ?? ''));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            Response::error('Invalid email', 422);
        }
        RateLimiter::check('verify', Util::clientIp() . ':' . strtolower($email));
        $user = Db::one('SELECT id, email_verified FROM users WHERE email = ? LIMIT 1', [$email]);
        if ($user && (int) $user['email_verified'] === 0) {
            self::sendVerificationFor((int) $user['id'], $email);
        }
        // 不暴露邮箱是否存在，避免账号枚举；且不重置限流计数防止邮件轰炸
        Response::json(['ok' => true]);
    }

    /** 发送邮箱验证邮件（供 OAuth 注册流程复用） */
    public static function sendVerificationFor(int $userId, string $email): void
    {
        $token = bin2hex(random_bytes(32));
        Db::exec(
            'INSERT INTO email_verifications (user_id, token, expires_at, created_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 24 HOUR), NOW())',
            [$userId, $token]
        );
        $link = Config::baseUrl() . '/verify-email?token=' . $token;
        Mailer::send($email, '邮箱验证', "请点击以下链接完成邮箱验证：\r\n\r\n{$link}");
    }

    private static function publicUser(array $user): array
    {
        return [
            'id' => (int) $user['id'],
            'uuid' => $user['uuid'],
            'username' => $user['username'],
            'email' => $user['email'],
            'role' => $user['role'],
            'email_verified' => (int) $user['email_verified'],
        ];
    }
}
