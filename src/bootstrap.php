<?php

declare(strict_types=1);

/**
 * bootstrap.php — 启动引导
 * 负责错误处理、加载基础设施、读取环境变量与设置响应头。
 */

error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');

$root = dirname(__DIR__);
$logDir = $root . '/logs';
if (!is_dir($logDir)) {
    @mkdir($logDir, 0775, true);
}
ini_set('error_log', $logDir . '/php_error.log');

require_once __DIR__ . '/Core.php';
require_once __DIR__ . '/Storage.php';
require_once __DIR__ . '/Yggdrasil.php';
require_once __DIR__ . '/Account.php';
require_once __DIR__ . '/External.php';
require_once __DIR__ . '/Admin.php';
require_once __DIR__ . '/Install.php';

// 统一异常处理：记录日志，返回标准 JSON 错误，避免泄露堆栈
set_exception_handler(static function (Throwable $e): void {
    error_log('Unhandled exception: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => 'Internal Server Error'], JSON_UNESCAPED_UNICODE);
    }
    exit(1);
});

Config::loadEnv($root . '/.env');

// 兼容未透传 Authorization 头的环境（Apache / CGI）
if (empty($_SERVER['HTTP_AUTHORIZATION'])) {
    $auth = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if ($auth === '' && function_exists('apache_request_headers')) {
        $auth = apache_request_headers()['Authorization'] ?? '';
    }
    if ($auth !== '') {
        $_SERVER['HTTP_AUTHORIZATION'] = $auth;
    }
}

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
$baseOrigin = parse_url(Config::baseUrl(), PHP_URL_SCHEME) . '://' . parse_url(Config::baseUrl(), PHP_URL_HOST)
    . (($p = parse_url(Config::baseUrl(), PHP_URL_PORT)) ? ':' . $p : '');
if ($origin !== '' && strcasecmp($origin, $baseOrigin) === 0) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
}
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('X-Authlib-Injector-API-Location: ' . Config::baseUrl() . '/yggdrasil');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}
