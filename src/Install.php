<?php

declare(strict_types=1);

/**
 * Install.php — 安装向导
 * 写入 .env、初始化数据库结构、创建管理员并生成安装锁。
 */
final class Install
{
    private static function lockPath(): string
    {
        return dirname(__DIR__) . '/install.lock';
    }

    private static function envPath(): string
    {
        return dirname(__DIR__) . '/.env';
    }

    public static function status(): void
    {
        $installed = is_file(self::lockPath());
        if ($installed) {
            Response::json(['installed' => true]);
        }
        Response::json([
            'installed' => false,
            'checks' => self::envChecks(),
        ]);
    }

    /** 安装前运行环境与目录权限预检 */
    private static function envChecks(): array
    {
        $root = dirname(__DIR__);
        $envFile = self::envPath();
        $rootWritable = is_writable($root) && (!is_file($envFile) || is_writable($envFile));

        $dirWritable = static function (string $dir) use ($root): bool {
            if (is_dir($dir)) {
                return is_writable($dir);
            }
            $parent = dirname($dir);
            return is_dir($parent) ? is_writable($parent) : is_writable($root);
        };

        return [
            ['name' => 'PHP >= 8.0', 'ok' => PHP_VERSION_ID >= 80000, 'required' => true, 'detail' => PHP_VERSION],
            ['name' => 'mysqli 扩展', 'ok' => extension_loaded('mysqli'), 'required' => true, 'detail' => '数据库连接'],
            ['name' => 'openssl 扩展', 'ok' => extension_loaded('openssl'), 'required' => true, 'detail' => 'Yggdrasil 签名与密钥'],
            ['name' => 'curl 扩展', 'ok' => extension_loaded('curl'), 'required' => true, 'detail' => 'OAuth / 正版验证 / WebDAV'],
            ['name' => 'gd 扩展（可选）', 'ok' => extension_loaded('gd'), 'required' => false, 'detail' => '上传 PNG 图像解码校验'],
            ['name' => '根目录可写', 'ok' => $rootWritable, 'required' => true, 'detail' => '写入 .env 与 install.lock'],
            ['name' => 'keys/ 可写', 'ok' => $dirWritable($root . '/keys'), 'required' => true, 'detail' => '存放 RSA 密钥对'],
            ['name' => 'logs/ 可写', 'ok' => $dirWritable($root . '/logs'), 'required' => true, 'detail' => '存放运行日志'],
            ['name' => 'public/textures/ 可写', 'ok' => $dirWritable($root . '/public/textures'), 'required' => true, 'detail' => '本地纹理存储'],
        ];
    }

    /** 使用提交的数据库参数测试连接 */
    public static function testDb(): void
    {
        // 安装完成后不再允许匿名探测数据库连接
        if (is_file(self::lockPath())) {
            Auth::requireAdmin();
        }
        if (!extension_loaded('mysqli')) {
            Response::error('mysqli extension is not installed', 500);
        }
        $body = Util::jsonBody();
        try {
            $link = self::connect([
                'host' => (string) ($body['db_host'] ?? '127.0.0.1'),
                'port' => (int) ($body['db_port'] ?? 3306),
                'name' => (string) ($body['db_name'] ?? 'yggdrasil'),
                'user' => (string) ($body['db_user'] ?? 'root'),
                'pass' => (string) ($body['db_pass'] ?? ''),
            ]);
            $link->close();
        } catch (Throwable $e) {
            Response::error('Database connection failed', 400, ['details' => $e->getMessage()]);
        }
        Response::json(['ok' => true]);
    }

    public static function install(): void
    {
        if (is_file(self::lockPath())) {
            Response::error('Already installed', 409);
        }

        // 前置校验运行环境与目录权限，避免中途失败留下半成品配置
        foreach (self::envChecks() as $check) {
            if ($check['required'] && !$check['ok']) {
                Response::error('Environment check failed: ' . $check['name'], 500);
            }
        }

        $body = Util::jsonBody();
        $email = trim((string) ($body['email'] ?? ''));
        $username = trim((string) ($body['username'] ?? ''));
        $password = (string) ($body['password'] ?? '');
        if ($email === '' || $username === '' || $password === '') {
            Response::error('Missing admin fields', 422);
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
        $baseUrl = rtrim(trim((string) ($body['base_url'] ?? 'http://localhost:8000')), '/');
        $parts = parse_url($baseUrl);
        if (!$parts || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true) || empty($parts['host'])) {
            Response::error('Invalid base_url', 422);
        }

        $dbCfg = [
            'host' => (string) ($body['db_host'] ?? '127.0.0.1'),
            'port' => (int) ($body['db_port'] ?? 3306),
            'name' => (string) ($body['db_name'] ?? 'yggdrasil'),
            'user' => (string) ($body['db_user'] ?? 'root'),
            'pass' => (string) ($body['db_pass'] ?? ''),
        ];

        // 1. 先验证数据库连通性，失败时不写入 .env
        try {
            $probe = self::connect($dbCfg);
            $probe->close();
        } catch (Throwable $e) {
            Response::error('Database connection failed', 400, ['details' => $e->getMessage()]);
        }

        // 2. 写入环境配置（同时更新运行时 Config）
        $written = Config::writeEnv(self::envPath(), [
            'BASE_URL' => $baseUrl,
            'APP_SECRET' => bin2hex(random_bytes(32)),
            'DB_HOST' => $dbCfg['host'],
            'DB_PORT' => (string) $dbCfg['port'],
            'DB_NAME' => $dbCfg['name'],
            'DB_USER' => $dbCfg['user'],
            'DB_PASS' => $dbCfg['pass'],
        ]);
        if (!$written) {
            Response::error('Failed to write .env file', 500);
        }

        // 3. 初始化数据库结构
        self::initSchema();

        // 4. 创建管理员
        if (Db::one('SELECT id FROM users WHERE role = ? LIMIT 1', ['admin'])) {
            Response::error('Admin already exists', 409);
        }
        Db::exec(
            'INSERT INTO users (uuid, email, username, password_hash, role, email_verified, is_disabled, created_at)
             VALUES (?, ?, ?, ?, ?, 1, 0, NOW())',
            [Util::uuid(), $email, $username, password_hash($password, PASSWORD_DEFAULT), 'admin']
        );

        // 5. 保存邮件相关配置到 settings 表
        foreach ([
            'MAIL_FROM' => 'mail_from',
            'REQUIRE_EMAIL_VERIFICATION' => 'require_email_verification',
            'SMTP_HOST' => 'smtp_host',
            'SMTP_PORT' => 'smtp_port',
            'SMTP_USER' => 'smtp_user',
            'SMTP_PASS' => 'smtp_pass',
            'SMTP_SECURE' => 'smtp_secure',
        ] as $key => $field) {
            if (isset($body[$field]) && (string) $body[$field] !== '') {
                Db::exec('REPLACE INTO settings (`key`, `value`, updated_at) VALUES (?, ?, NOW())', [$key, (string) $body[$field]]);
            }
        }
        Config::reload();

        // 6. 确保运行所需数据目录存在
        $root = dirname(__DIR__);
        foreach ([$root . '/keys', $root . '/logs', $root . '/public/textures'] as $dir) {
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
        }

        // 7. 写入安装锁
        if (@file_put_contents(self::lockPath(), 'installed_at=' . date('c')) === false) {
            Response::error('Failed to write install.lock', 500);
        }
        Response::json(['ok' => true]);
    }

    private static function initSchema(): void
    {
        $sql = @file_get_contents(dirname(__DIR__) . '/db/schema.sql');
        if ($sql === false || trim($sql) === '') {
            Response::error('Schema file not found', 500);
        }
        try {
            Db::script($sql);
        } catch (Throwable $e) {
            Response::error('Schema init failed', 500, ['details' => $e->getMessage()]);
        }
    }

    /** 使用显式参数创建 mysqli 连接（不污染全局连接） */
    private static function connect(array $cfg): mysqli
    {
        mysqli_report(MYSQLI_REPORT_OFF);
        $link = mysqli_init();
        $link->options(MYSQLI_OPT_CONNECT_TIMEOUT, 5);
        $ok = @$link->real_connect($cfg['host'], $cfg['user'], $cfg['pass'], $cfg['name'], $cfg['port']);
        if (!$ok) {
            throw new RuntimeException(mysqli_connect_error() ?: 'connect failed');
        }
        $link->set_charset('utf8mb4');
        return $link;
    }
}
