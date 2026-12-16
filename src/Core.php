<?php

declare(strict_types=1);

/**
 * Core.php — 基础设施合集
 * 同类性质的支撑代码集中于此：配置、数据库、响应、工具、路由、认证、限流、邮件。
 */

// ---------------------------------------------------------------------------
// Config — 配置：优先 .env / 运行时值，其次数据库 settings 表
// ---------------------------------------------------------------------------
final class Config
{
    /** @var array<string,string> */
    private static array $env = [];
    private static ?array $settings = null;

    public static function loadEnv(string $path): void
    {
        if (!is_file($path)) {
            return;
        }
        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
                continue;
            }
            [$k, $v] = array_map('trim', explode('=', $line, 2));
            if ($k !== '') {
                self::$env[$k] = $v;
            }
        }
    }

    /** 设置运行时配置（不写入 .env） */
    public static function set(string $key, string $value): void
    {
        self::$env[$key] = $value;
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        // 数据库连接、站点地址与签名密钥不从数据库读取，避免连接递归
        $envOnly = str_starts_with($key, 'DB_') || $key === 'BASE_URL' || $key === 'APP_SECRET';
        if (!$envOnly) {
            self::loadSettings();
            if (array_key_exists($key, self::$settings)) {
                return (self::$settings[$key] === '' && $default !== null) ? $default : self::$settings[$key];
            }
        }
        if (array_key_exists($key, self::$env)) {
            // 空值视为未设置，回退到默认值（DB_PASS 等空默认不受影响）
            return (self::$env[$key] === '' && $default !== null) ? $default : self::$env[$key];
        }
        $value = getenv($key);
        if ($value !== false && $value !== '') {
            return $value;
        }
        return $default;
    }

    public static function reload(): void
    {
        self::$settings = null;
    }

    /**
     * 将键值合并写入 .env（已存在的键覆盖，其余保留），并更新运行时配置。
     * 返回 false 表示写入失败。
     */
    public static function writeEnv(string $path, array $values): bool
    {
        $lines = is_file($path) ? (file($path, FILE_IGNORE_NEW_LINES) ?: []) : [];
        $remaining = $values;
        foreach ($lines as $i => $line) {
            $trim = trim($line);
            if ($trim === '' || $trim[0] === '#' || !str_contains($line, '=')) {
                continue;
            }
            [$k] = array_map('trim', explode('=', $line, 2));
            if (array_key_exists($k, $remaining)) {
                $lines[$i] = $k . '=' . self::cleanEnvValue((string) $remaining[$k]);
                unset($remaining[$k]);
            }
        }
        foreach ($remaining as $k => $v) {
            $lines[] = $k . '=' . self::cleanEnvValue((string) $v);
        }

        foreach ($values as $k => $v) {
            self::set($k, self::cleanEnvValue((string) $v));
        }
        return @file_put_contents($path, implode(PHP_EOL, $lines) . PHP_EOL) !== false;
    }

    /** 去除换行，防止向 .env 注入额外配置行 */
    private static function cleanEnvValue(string $value): string
    {
        return str_replace(["\r", "\n"], '', $value);
    }

    private static function loadSettings(): void
    {
        if (self::$settings !== null) {
            return;
        }
        try {
            $rows = Db::all('SELECT `key`, `value` FROM settings');
            self::$settings = array_column($rows, 'value', 'key');
        } catch (Throwable) {
            self::$settings = [];
        }
    }

    public static function baseUrl(): string
    {
        return rtrim((string) self::get('BASE_URL', 'http://localhost:8000'), '/');
    }

    public static function storageDriver(): string
    {
        return strtolower((string) self::get('STORAGE_DRIVER', 'local'));
    }

    public static function localStoragePath(): string
    {
        return (string) self::get('LOCAL_STORAGE_PATH', dirname(__DIR__) . '/public/textures');
    }

    /** WebDAV 配置（cloudreve / onedrive 通用） */
    public static function webdav(string $driver): array
    {
        $p = strtoupper($driver);
        return [
            'url' => rtrim((string) self::get($p . '_WEBDAV_URL', ''), '/'),
            'user' => (string) self::get($p . '_WEBDAV_USER', ''),
            'pass' => (string) self::get($p . '_WEBDAV_PASS', ''),
        ];
    }

    /** S3 兼容对象存储配置（AWS S3 / Cloudflare R2 / MinIO / OSS 等） */
    public static function s3(): array
    {
        $pathStyle = self::get('S3_PATH_STYLE', '1');
        return [
            'endpoint' => rtrim((string) self::get('S3_ENDPOINT', ''), '/'),
            'region' => trim((string) self::get('S3_REGION', 'us-east-1')) ?: 'us-east-1',
            'bucket' => trim((string) self::get('S3_BUCKET', '')),
            'access_key' => trim((string) self::get('S3_ACCESS_KEY', '')),
            'secret_key' => (string) self::get('S3_SECRET_KEY', ''),
            'prefix' => trim((string) self::get('S3_PREFIX', 'textures'), '/'),
            'path_style' => $pathStyle !== '0' && strtolower((string) $pathStyle) !== 'false',
        ];
    }

    public static function microsoft(): array
    {
        return [
            'client_id' => (string) self::get('MS_CLIENT_ID', ''),
            'client_secret' => (string) self::get('MS_CLIENT_SECRET', ''),
            'redirect_uri' => (string) self::get('MS_REDIRECT_URI', self::baseUrl() . '/ms-callback'),
            'tenant' => (string) self::get('MS_TENANT', 'consumers'),
        ];
    }

    public static function mailFrom(): ?string
    {
        return self::get('MAIL_FROM');
    }

    public static function smtp(): array
    {
        return [
            'host' => (string) self::get('SMTP_HOST', ''),
            'port' => (int) self::get('SMTP_PORT', '587'),
            'user' => (string) self::get('SMTP_USER', ''),
            'pass' => (string) self::get('SMTP_PASS', ''),
            'secure' => strtolower((string) self::get('SMTP_SECURE', 'tls')),
        ];
    }

    public static function requireEmailVerification(): bool
    {
        $v = self::get('REQUIRE_EMAIL_VERIFICATION', '1');
        return $v !== '0' && strtolower((string) $v) !== 'false';
    }

    public static function appSecret(): string
    {
        $secret = (string) self::get('APP_SECRET', '');
        if ($secret !== '') {
            return $secret;
        }
        // 未配置时生成随机密钥并持久化，避免使用可预测的固定回退值
        $file = dirname(__DIR__) . '/keys/app_secret';
        if (is_file($file)) {
            $stored = trim((string) file_get_contents($file));
            if ($stored !== '') {
                return $stored;
            }
        }
        $generated = bin2hex(random_bytes(32));
        $dir = dirname($file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        @file_put_contents($file, $generated);
        return $generated;
    }
}

// ---------------------------------------------------------------------------
// Db — mysqli 封装，全部使用预处理语句
// ---------------------------------------------------------------------------
final class Db
{
    private static ?mysqli $conn = null;

    /** 获取（并缓存）mysqli 连接 */
    public static function conn(): mysqli
    {
        if (self::$conn instanceof mysqli) {
            return self::$conn;
        }
        mysqli_report(MYSQLI_REPORT_OFF);
        $link = mysqli_init();
        $link->options(MYSQLI_OPT_CONNECT_TIMEOUT, (int) Config::get('DB_CONNECT_TIMEOUT', '10'));
        $ok = @$link->real_connect(
            (string) Config::get('DB_HOST', '127.0.0.1'),
            (string) Config::get('DB_USER', 'root'),
            (string) Config::get('DB_PASS', ''),
            (string) Config::get('DB_NAME', 'yggdrasil'),
            (int) Config::get('DB_PORT', '3306')
        );
        if (!$ok) {
            error_log('DB connection failed: ' . mysqli_connect_error());
            Response::error('Database unavailable', 503);
        }
        $link->set_charset('utf8mb4');
        // 之后所有数据库错误抛出 mysqli_sql_exception，交由统一异常处理
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        return self::$conn = $link;
    }

    /** 预处理并执行，返回语句对象（全部使用预处理语句，杜绝 SQL 注入） */
    public static function stmt(string $sql, array $params = []): mysqli_stmt
    {
        try {
            return self::prepare(self::conn(), $sql, $params);
        } catch (mysqli_sql_exception $e) {
            // 连接断开时重连一次
            if (stripos($e->getMessage(), 'gone away') !== false || stripos($e->getMessage(), 'Lost connection') !== false) {
                self::$conn = null;
                return self::prepare(self::conn(), $sql, $params);
            }
            error_log('DB error: ' . $e->getMessage());
            throw $e;
        }
    }

    private static function prepare(mysqli $link, string $sql, array $params): mysqli_stmt
    {
        $statement = $link->prepare($sql);
        if ($params) {
            $values = array_values($params);
            $bind = [self::types($values)];
            foreach ($values as $i => $_) {
                $bind[] = &$values[$i];
            }
            call_user_func_array([$statement, 'bind_param'], $bind);
        }
        $statement->execute();
        return $statement;
    }

    /** 依据值类型推断绑定类型，保证数字以数字方式绑定 */
    private static function types(array $values): string
    {
        $types = '';
        foreach ($values as $v) {
            $types .= is_int($v) ? 'i' : (is_float($v) ? 'd' : 's');
        }
        return $types;
    }

    public static function one(string $sql, array $params = []): ?array
    {
        $statement = self::stmt($sql, $params);
        $rows = self::rows($statement);
        $statement->close();
        return $rows[0] ?? null;
    }

    public static function all(string $sql, array $params = []): array
    {
        $statement = self::stmt($sql, $params);
        $rows = self::rows($statement);
        $statement->close();
        return $rows;
    }

    /** 读取结果集为关联数组（无 mysqlnd 时回退到 bind_result） */
    private static function rows(mysqli_stmt $statement): array
    {
        if (method_exists($statement, 'get_result')) {
            $result = $statement->get_result();
            $rows = $result->fetch_all(MYSQLI_ASSOC);
            $result->free();
            return $rows;
        }

        $meta = $statement->result_metadata();
        if (!$meta) {
            return [];
        }
        $row = [];
        $bind = [];
        foreach ($meta->fetch_fields() as $field) {
            $row[$field->name] = null;
            $bind[] = &$row[$field->name];
        }
        $meta->free();
        call_user_func_array([$statement, 'bind_result'], $bind);

        $rows = [];
        while ($statement->fetch()) {
            $copy = [];
            foreach ($row as $k => $v) {
                $copy[$k] = $v;
            }
            $rows[] = $copy;
        }
        return $rows;
    }

    public static function exec(string $sql, array $params = []): int
    {
        $statement = self::stmt($sql, $params);
        $affected = $statement->affected_rows;
        $statement->close();
        return $affected;
    }

    public static function insert(string $sql, array $params = []): int
    {
        $statement = self::stmt($sql, $params);
        $statement->close();
        return (int) self::conn()->insert_id;
    }

    /** 执行多语句脚本（用于导入 schema） */
    public static function script(string $sql): void
    {
        $link = self::conn();
        if (!$link->multi_query($sql)) {
            error_log('DB script failed: ' . $link->error);
            throw new RuntimeException('Schema init failed: ' . $link->error);
        }
        do {
            if ($result = $link->store_result()) {
                $result->free();
            }
        } while ($link->more_results() && $link->next_result());
    }
}

// ---------------------------------------------------------------------------
// Response — 统一 JSON / Yggdrasil 错误响应
// ---------------------------------------------------------------------------
final class Response
{
    public static function json(array $data, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    /** 空响应（Yggdrasil 成功时常见 204） */
    public static function noContent(): void
    {
        http_response_code(204);
        exit;
    }

    public static function error(string $message, int $status = 400, array $extra = []): void
    {
        self::json(array_merge(['error' => $message], $extra), $status);
    }

    public static function yggError(string $error, string $message, int $status): void
    {
        self::json(['error' => $error, 'errorMessage' => $message], $status);
    }
}

// ---------------------------------------------------------------------------
// Util — 通用工具
// ---------------------------------------------------------------------------
final class Util
{
    public static function uuid(): string
    {
        $d = random_bytes(16);
        $d[6] = chr((ord($d[6]) & 0x0f) | 0x40);
        $d[8] = chr((ord($d[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($d), 4));
    }

    /** 去掉短横线 */
    public static function uuidRaw(string $uuid): string
    {
        return str_replace('-', '', $uuid);
    }

    /** 补全短横线；非法长度返回空串 */
    public static function uuidDashed(string $uuid): string
    {
        $raw = self::uuidRaw($uuid);
        if (strlen($raw) !== 32 || !ctype_xdigit($raw)) {
            return '';
        }
        return substr($raw, 0, 8) . '-' . substr($raw, 8, 4) . '-' . substr($raw, 12, 4)
            . '-' . substr($raw, 16, 4) . '-' . substr($raw, 20);
    }

    public static function jsonBody(): array
    {
        $data = json_decode((string) file_get_contents('php://input'), true);
        return is_array($data) ? $data : [];
    }

    public static function bearerToken(): ?string
    {
        $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
        return preg_match('/Bearer\s+(\S+)/i', $header, $m) ? $m[1] : null;
    }

    public static function validName(string $name): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9_]{3,16}$/', $name);
    }

    public static function clientIp(): string
    {
        return $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    }

    /**
     * 判断 URL 是否可安全抓取/重定向：仅允许 http(s)；
     * 非本站主机不得指向内网或保留地址（同时校验 IPv4 与 IPv6），防止 SSRF。
     */
    public static function isFetchableUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (!$parts || empty($parts['scheme']) || empty($parts['host'])) {
            return false;
        }
        if (!in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            return false;
        }
        $host = strtolower(trim((string) $parts['host'], '[]'));
        $selfHost = strtolower(trim((string) parse_url(Config::baseUrl(), PHP_URL_HOST), '[]'));
        if ($selfHost !== '' && $host === $selfHost) {
            return true;
        }
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return (bool) filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
        }

        $ips = [];
        if (function_exists('dns_get_record')) {
            $records = @dns_get_record($host, DNS_A | DNS_AAAA) ?: [];
            foreach ($records as $r) {
                if (!empty($r['ip'])) {
                    $ips[] = $r['ip'];
                } elseif (!empty($r['ipv6'])) {
                    $ips[] = $r['ipv6'];
                }
            }
        }
        if (!$ips) {
            $fallback = @gethostbynamel($host);
            if (is_array($fallback)) {
                $ips = $fallback;
            }
        }
        if (!$ips) {
            return false;
        }
        foreach ($ips as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return false;
            }
        }
        return true;
    }

    /** 概率性清理过期临时记录，防止表无限膨胀 */
    public static function maybeGc(): void
    {
        try {
            if (random_int(1, 100) !== 1) {
                return;
            }
            Db::exec('DELETE FROM access_tokens WHERE expires_at <= NOW()');
            Db::exec('DELETE FROM joins WHERE created_at < DATE_SUB(NOW(), INTERVAL 5 MINUTE)');
            Db::exec('DELETE FROM oauth_states WHERE expires_at <= NOW()');
            Db::exec('DELETE FROM oauth_pending_states WHERE expires_at <= NOW()');
            Db::exec('DELETE FROM email_verifications WHERE expires_at <= NOW() OR used_at IS NOT NULL');
            Db::exec('DELETE FROM auth_attempts WHERE last_attempt < DATE_SUB(NOW(), INTERVAL 1 DAY) AND (blocked_until IS NULL OR blocked_until <= NOW())');
        } catch (Throwable) {
            // 清理失败不影响主流程
        }
    }
}

// ---------------------------------------------------------------------------
// Router — 简单正则路由
// ---------------------------------------------------------------------------
final class Router
{
    /** @var array<int,array{0:string,1:string,2:callable}> */
    private array $routes = [];

    public function add(string $method, string $pattern, callable $handler): void
    {
        $regex = '#^' . preg_replace('#\{([a-zA-Z_]\w*)\}#', '(?P<$1>[^/]+)', $pattern) . '$#';
        $this->routes[] = [$method, $regex, $handler];
    }

    /** 批量注册同一处理器的多个别名 */
    public function addMany(array $methods, array $patterns, callable $handler): void
    {
        foreach ($patterns as $pattern) {
            foreach ($methods as $method) {
                $this->add($method, $pattern, $handler);
            }
        }
    }

    /** 分发请求；返回 true 表示已匹配处理，false 表示未匹配 */
    public function dispatch(string $method, string $path): bool
    {
        foreach ($this->routes as [$m, $regex, $handler]) {
            if ($m === $method && preg_match($regex, $path, $matches)) {
                $handler(array_filter($matches, 'is_string', ARRAY_FILTER_USE_KEY));
                return true;
            }
        }
        return false;
    }
}

// ---------------------------------------------------------------------------
// Auth — 访问令牌与权限
// ---------------------------------------------------------------------------
final class Auth
{
    private const TOKEN_TTL_DAYS = 30;

    public static function createToken(int $userId, ?string $clientToken = null): array
    {
        Util::maybeGc();
        $accessToken = bin2hex(random_bytes(32));
        $clientToken = $clientToken ?: bin2hex(random_bytes(16));
        Db::exec(
            'INSERT INTO access_tokens (user_id, access_token, client_token, issued_at, expires_at)
             VALUES (?, ?, ?, NOW(), DATE_ADD(NOW(), INTERVAL ? DAY))',
            [$userId, $accessToken, $clientToken, self::TOKEN_TTL_DAYS]
        );
        return ['accessToken' => $accessToken, 'clientToken' => $clientToken];
    }

    public static function userByToken(string $token): ?array
    {
        return Db::one(
            'SELECT u.* FROM access_tokens t JOIN users u ON u.id = t.user_id
             WHERE t.access_token = ? AND t.expires_at > NOW()',
            [$token]
        );
    }

    /** 要求登录，返回用户；失败直接输出响应 */
    public static function requireUser(): array
    {
        $token = Util::bearerToken();
        $user = $token ? self::userByToken($token) : null;
        if (!$user) {
            Response::error('Unauthorized', 401);
        }
        if ((int) $user['is_disabled'] === 1) {
            Response::error('Forbidden', 403);
        }
        if (Config::requireEmailVerification() && (int) $user['email_verified'] === 0) {
            Response::error('Email not verified', 403);
        }
        return $user;
    }

    public static function requireAdmin(): array
    {
        $user = self::requireUser();
        if ($user['role'] !== 'admin') {
            Response::error('Forbidden', 403);
        }
        return $user;
    }
}

// ---------------------------------------------------------------------------
// RateLimiter — 基于数据库的简单防爆破
// ---------------------------------------------------------------------------
final class RateLimiter
{
    public static function check(string $type, string $key, int $max = 5, int $window = 600, int $block = 900): void
    {
        $now = time();
        $row = Db::one('SELECT id, attempts, last_attempt, blocked_until FROM auth_attempts WHERE `type` = ? AND `key` = ?', [$type, $key]);

        if ($row && !empty($row['blocked_until']) && strtotime($row['blocked_until']) > $now) {
            Response::error('Too many attempts', 429, ['retry_after' => strtotime($row['blocked_until']) - $now]);
        }

        if (!$row) {
            Db::exec('INSERT INTO auth_attempts (`type`, `key`, attempts, last_attempt) VALUES (?, ?, 1, NOW())', [$type, $key]);
            return;
        }

        $last = strtotime((string) $row['last_attempt']);
        $attempts = ($last === false || $last < $now - $window) ? 1 : (int) $row['attempts'] + 1;

        if ($attempts > $max) {
            Db::exec('UPDATE auth_attempts SET attempts = ?, last_attempt = NOW(), blocked_until = DATE_ADD(NOW(), INTERVAL ? SECOND) WHERE id = ?', [$attempts, $block, (int) $row['id']]);
            Response::error('Too many attempts', 429, ['retry_after' => $block]);
        }
        Db::exec('UPDATE auth_attempts SET attempts = ?, last_attempt = NOW(), blocked_until = NULL WHERE id = ?', [$attempts, (int) $row['id']]);
    }

    public static function reset(string $type, string $key): void
    {
        Db::exec('DELETE FROM auth_attempts WHERE `type` = ? AND `key` = ?', [$type, $key]);
    }
}

// ---------------------------------------------------------------------------
// Mailer — SMTP / mail() 邮件发送
// ---------------------------------------------------------------------------
final class Mailer
{
    private static function sanitizeHeader(string $value): string
    {
        return trim(str_replace(["\r", "\n"], '', $value));
    }

    public static function send(string $to, string $subject, string $body): void
    {
        $to = self::sanitizeHeader($to);
        $subject = self::sanitizeHeader($subject);
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return;
        }
        $encodedSubject = function_exists('mb_encode_mimeheader')
            ? mb_encode_mimeheader($subject, 'UTF-8', 'B')
            : $subject;

        $smtp = Config::smtp();
        if ($smtp['host'] !== '') {
            self::sendSmtp($smtp, $to, $encodedSubject, $body);
            return;
        }
        $headers = ['Content-Type: text/plain; charset=UTF-8'];
        if ($from = Config::mailFrom()) {
            $headers[] = 'From: ' . self::sanitizeHeader($from);
        }
        @mail($to, $encodedSubject, $body, implode("\r\n", $headers));
    }

    private static function sendSmtp(array $cfg, string $to, string $subject, string $body): void
    {
        $user = $cfg['user'];
        $from = self::sanitizeHeader(Config::mailFrom() ?: $user);
        $secure = $cfg['secure'] === 'starttls' ? 'tls' : $cfg['secure'];
        $target = $secure === 'ssl' ? "ssl://{$cfg['host']}:{$cfg['port']}" : "{$cfg['host']}:{$cfg['port']}";

        $fp = @stream_socket_client($target, $errno, $errstr, 10);
        if (!$fp) {
            error_log("SMTP connect failed: $errstr");
            return;
        }
        stream_set_timeout($fp, 10);

        $read = static function () use ($fp): int {
            $code = 0;
            while (($line = fgets($fp, 512)) !== false) {
                $code = (int) substr($line, 0, 3);
                if (strlen($line) < 4 || $line[3] === ' ') {
                    break;
                }
            }
            return $code;
        };
        $cmd = static function (string $line, array $expect) use ($fp, $read): bool {
            fwrite($fp, $line . "\r\n");
            $code = $read();
            if (!in_array($code, $expect, true)) {
                error_log("SMTP unexpected response ($code) for: " . strtok($line, ' '));
                return false;
            }
            return true;
        };

        if ($read() !== 220 || !$cmd('EHLO localhost', [250])) {
            fclose($fp);
            return;
        }
        if ($secure === 'tls') {
            if (!$cmd('STARTTLS', [220])
                || !@stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)
                || !$cmd('EHLO localhost', [250])) {
                error_log('SMTP STARTTLS failed');
                fclose($fp);
                return;
            }
        }
        if ($user !== '') {
            if (!$cmd('AUTH LOGIN', [334])
                || !$cmd(base64_encode($user), [334])
                || !$cmd(base64_encode($cfg['pass']), [235])) {
                fclose($fp);
                return;
            }
        }
        if (!$cmd("MAIL FROM:<{$from}>", [250])
            || !$cmd("RCPT TO:<{$to}>", [250, 251])
            || !$cmd('DATA', [354])) {
            fclose($fp);
            return;
        }

        $name = 'MCSOG Skin Server';
        $encoded = function_exists('mb_encode_mimeheader')
            ? mb_encode_mimeheader($name, 'UTF-8', 'B')
            : $name;

        $safeBody = preg_replace('/(?m)^\./', '..', str_replace(["\r\n", "\r"], "\n", $body));
        $safeBody = str_replace("\n", "\r\n", (string) $safeBody);
        $headers = ["From: {$encoded} <{$from}>", "To: <{$to}>", "Subject: {$subject}", 'Content-Type: text/plain; charset=UTF-8'];
        $cmd(implode("\r\n", $headers) . "\r\n\r\n" . $safeBody . "\r\n.", [250]);
        fwrite($fp, "QUIT\r\n");
        fclose($fp);
    }
}
