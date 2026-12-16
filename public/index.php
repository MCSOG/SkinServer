<?php

declare(strict_types=1);

/**
 * index.php — 前端控制器 + 路由表 + 单页应用外壳
 *
 * - `/`：启动器等非 HTML 请求返回 Yggdrasil 元数据 JSON；浏览器返回单页应用外壳
 * - 已注册的 API 路由正常分发
 * - 其余 HTML 请求回退到单页应用（前端路由：/login、/dashboard/* 等）
 * - 旧的 .html 路径自动 302 到对应的无后缀路径
 */

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$path = rtrim(preg_replace('#/+#', '/', $path) ?? $path, '/') ?: '/';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// PHP 内置服务器：存在的静态文件直接由服务器返回（配合路由脚本使用）
if (PHP_SAPI === 'cli-server' && is_file(__DIR__ . $path)) {
    return false;
}

// 旧的 .html 路径 → 无后缀路径（保留查询串）
$legacyPages = [
    '/app.html' => '/',
    '/install.html' => '/install',
    '/verify-email.html' => '/verify-email',
    '/ms-callback.html' => '/ms-callback',
];
if ($method === 'GET' && isset($legacyPages[$path])) {
    $query = $_SERVER['QUERY_STRING'] ?? '';
    header('Location: ' . $legacyPages[$path] . ($query !== '' ? '?' . $query : ''), true, 302);
    exit;
}

/** 输出单页应用外壳（前端为 Vue SPA，路由由前端接管，含 SEO / GEO 元数据） */
function serveApp(string $path = '/'): void
{
    $base = Config::baseUrl();
    $cleanPath = ($path === '/' || $path === '') ? '/' : '/' . ltrim($path, '/');
    $canonical = $cleanPath === '/' ? $base . '/' : $base . $cleanPath;

    $metaMap = [
        '/' => [
            'title' => 'MCSOG Skin Server — Minecraft Yggdrasil 外置登录与皮肤站',
            'desc' => 'MCSOG Skin Server 是兼容 Minecraft Yggdrasil 协议与 authlib-injector 的外置登录皮肤站，支持 HMCL/PCL2 启动器接入、自定义皮肤与披风托管、第三方 OAuth 登录及微软正版角色同步。',
            'robots' => 'index, follow, max-snippet:-1, max-image-preview:large',
        ],
        '/login' => [
            'title' => '登录 — MCSOG Skin Server',
            'desc' => '登录 MCSOG Skin Server 管理您的 Minecraft 外置登录角色、皮肤、披风与第三方账号绑定。',
            'robots' => 'index, follow',
        ],
        '/register' => [
            'title' => '注册账号 — MCSOG Skin Server',
            'desc' => '注册 MCSOG Skin Server 外置登录账号，免费创建 Minecraft 角色并上传高清皮肤与披风。',
            'robots' => 'index, follow',
        ],
    ];
    $pageMeta = $metaMap[$cleanPath] ?? [
        'title' => 'MCSOG Skin Server — Minecraft Yggdrasil 皮肤站',
        'desc' => 'MCSOG Skin Server 控制台 — Minecraft Yggdrasil 外置登录与皮肤管理系统。',
        'robots' => 'noindex, nofollow',
    ];

    $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $title = $e($pageMeta['title']);
    $desc = $e($pageMeta['desc']);
    $robots = $e($pageMeta['robots']);
    $canonicalEsc = $e($canonical);
    $baseEsc = $e($base);
    $apiLocation = $base . '/yggdrasil';
    $apiLocationEsc = $e($apiLocation);

    // Schema.org JSON-LD（SEO + GEO 结构化实体与 FAQ 语义标注）
    $jsonLd = json_encode([
        '@context' => 'https://schema.org',
        '@graph' => [
            [
                '@type' => 'WebSite',
                '@id' => $base . '/#website',
                'url' => $base . '/',
                'name' => 'MCSOG Skin Server',
                'alternateName' => 'MCSOGSkins',
                'inLanguage' => 'zh-CN',
                'description' => $metaMap['/']['desc'],
            ],
            [
                '@type' => 'WebApplication',
                '@id' => $base . '/#app',
                'name' => 'MCSOG Skin Server',
                'url' => $base . '/',
                'applicationCategory' => 'GameApplication',
                'operatingSystem' => 'Web, Windows, macOS, Linux',
                'inLanguage' => 'zh-CN',
                'offers' => ['@type' => 'Offer', 'price' => '0', 'priceCurrency' => 'CNY'],
                'featureList' => [
                    'Minecraft Yggdrasil 外置登录认证与会话服务',
                    '完整兼容 authlib-injector 与 HMCL / PCL2 启动器',
                    '自定义高清皮肤与披风上传（PNG 校验与内容去重）',
                    '微软正版账号验证与官方角色/皮肤一键同步',
                    '第三方 OAuth2 登录与账号绑定',
                ],
                'isPartOf' => ['@id' => $base . '/#website'],
            ],
            [
                '@type' => 'FAQPage',
                '@id' => $base . '/#faq',
                'mainEntity' => [
                    [
                        '@type' => 'Question',
                        'name' => '如何在 HMCL 或 PCL2 启动器接入 MCSOG Skin Server 外置登录？',
                        'acceptedAnswer' => [
                            '@type' => 'Answer',
                            'text' => "在启动器添加外置登录（authlib-injector）认证服务器，填写 API 地址 {$apiLocation}，或在登录后进入控制台「启动器接入」页面直接拖拽按钮至启动器窗口即可。",
                        ],
                    ],
                    [
                        '@type' => 'Question',
                        'name' => 'MCSOG Skin Server 支持哪些皮肤与披风格式？',
                        'acceptedAnswer' => [
                            '@type' => 'Answer',
                            'text' => '支持标准 PNG 格式皮肤（64×64、64×32 及高清等比缩放，最大 2048×2048、单文件不超过 5MB）与标准比例披风。',
                        ],
                    ],
                    [
                        '@type' => 'Question',
                        'name' => '是否支持微软正版 Minecraft 角色同步？',
                        'acceptedAnswer' => [
                            '@type' => 'Answer',
                            'text' => '支持。登录控制台后进入「正版验证」页面使用微软账号授权，即可自动同步官方角色名、UUID、皮肤与披风。',
                        ],
                    ],
                ],
            ],
        ],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    header('Content-Type: text/html; charset=utf-8');
    header('X-Robots-Tag: ' . $pageMeta['robots']);
    echo <<<HTML
<!DOCTYPE html>
<html lang="zh-CN">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>{$title}</title>
  <meta name="description" content="{$desc}" />
  <meta name="keywords" content="Minecraft,Yggdrasil,皮肤站,外置登录,authlib-injector,HMCL,PCL2,MCSOG Skin Server,皮肤托管,披风" />
  <meta name="robots" content="{$robots}" />
  <meta name="theme-color" content="#0f172a" />
  <link rel="canonical" href="{$canonicalEsc}" />
  <link rel="alternate" hreflang="zh-CN" href="{$canonicalEsc}" />
  <link rel="alternate" hreflang="x-default" href="{$canonicalEsc}" />
  <link rel="icon" href="/favicon.ico" sizes="any" />
  <link rel="shortcut icon" href="/favicon.ico" />
  <meta property="og:type" content="website" />
  <meta property="og:locale" content="zh_CN" />
  <meta property="og:site_name" content="MCSOG Skin Server" />
  <meta property="og:title" content="{$title}" />
  <meta property="og:description" content="{$desc}" />
  <meta property="og:url" content="{$canonicalEsc}" />
  <meta property="og:image" content="{$baseEsc}/favicon.ico" />
  <meta name="twitter:card" content="summary" />
  <meta name="twitter:title" content="{$title}" />
  <meta name="twitter:description" content="{$desc}" />
  <meta name="twitter:image" content="{$baseEsc}/favicon.ico" />
  <link rel="dns-prefetch" href="https://jsd.onmicrosoft.cn" />
  <link rel="preconnect" href="https://jsd.onmicrosoft.cn" crossorigin />
  <script type="application/ld+json">{$jsonLd}</script>
  <link rel="stylesheet" href="https://jsd.onmicrosoft.cn/npm/element-plus@2.13.2/dist/index.css" />
  <link rel="stylesheet" href="/style.css" />
</head>
<body>
  <div id="app">
    <noscript>
      <main style="max-width:760px;margin:40px auto;padding:0 16px;color:#e2e8f0;font-family:system-ui,sans-serif;line-height:1.7;">
        <h1>MCSOG Skin Server — Minecraft Yggdrasil 外置登录与皮肤站</h1>
        <p>{$desc}</p>
        <h2>启动器接入（authlib-injector / HMCL / PCL2）</h2>
        <p>认证服务器 API 地址：<code>{$apiLocationEsc}</code></p>
        <ul>
          <li><a href="{$baseEsc}/login" style="color:#60a5fa;">登录控制台</a></li>
          <li><a href="{$baseEsc}/register" style="color:#60a5fa;">注册账号</a></li>
          <li><a href="{$baseEsc}/llms.txt" style="color:#60a5fa;">AI / 站点说明文档 (llms.txt)</a></li>
        </ul>
      </main>
    </noscript>
  </div>
  <script src="https://jsd.onmicrosoft.cn/npm/vue@3.5.27/dist/vue.global.prod.js"></script>
  <script src="https://jsd.onmicrosoft.cn/npm/vue-router@4.6.4/dist/vue-router.global.prod.js"></script>
  <script src="https://jsd.onmicrosoft.cn/npm/axios@1.13.4/dist/axios.min.js"></script>
  <script src="https://jsd.onmicrosoft.cn/npm/element-plus@2.13.2/dist/index.full.min.js"></script>
  <script src="/app.js"></script>
</body>
</html>
HTML;
    exit;
}

/** 输出动态 robots.txt（SEO + AI 爬虫规则） */
function serveRobots(): void
{
    $base = Config::baseUrl();
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: public, max-age=3600');
    echo <<<TXT
User-agent: *
Allow: /
Allow: /login
Allow: /register
Allow: /llms.txt
Disallow: /api/
Disallow: /authserver/
Disallow: /sessionserver/
Disallow: /minecraftservices/
Disallow: /oauth/
Disallow: /dashboard/
Disallow: /install
Disallow: /verify-email
Disallow: /ms-callback
Disallow: /oauth-bind
Disallow: /auth-callback

Sitemap: {$base}/sitemap.xml
TXT;
    exit;
}

/** 输出动态 sitemap.xml */
function serveSitemap(): void
{
    $base = htmlspecialchars(Config::baseUrl(), ENT_XML1 | ENT_QUOTES, 'UTF-8');
    $today = gmdate('Y-m-d');
    header('Content-Type: application/xml; charset=utf-8');
    header('Cache-Control: public, max-age=3600');
    echo <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
  <url>
    <loc>{$base}/</loc>
    <lastmod>{$today}</lastmod>
    <changefreq>weekly</changefreq>
    <priority>1.0</priority>
  </url>
  <url>
    <loc>{$base}/login</loc>
    <lastmod>{$today}</lastmod>
    <changefreq>monthly</changefreq>
    <priority>0.8</priority>
  </url>
  <url>
    <loc>{$base}/register</loc>
    <lastmod>{$today}</lastmod>
    <changefreq>monthly</changefreq>
    <priority>0.8</priority>
  </url>
</urlset>
XML;
    exit;
}

/** 输出 llms.txt（GEO：面向生成式搜索引擎与 AI 助手的结构化站点说明） */
function serveLlmsTxt(): void
{
    $base = Config::baseUrl();
    $api = $base . '/yggdrasil';
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: public, max-age=3600');
    echo <<<MD
# MCSOG Skin Server

> 兼容 Minecraft Yggdrasil 协议与 authlib-injector 的外置登录皮肤站，提供角色管理、皮肤与披风托管、第三方 OAuth 登录及微软正版角色同步服务。

## 关键入口
- 站点首页: {$base}/
- 用户登录: {$base}/login
- 用户注册: {$base}/register
- Yggdrasil API 地址（authlib-injector）: {$api}
- Yggdrasil 元数据: {$base}/yggdrasil

## 核心能力
- 完整支持 Minecraft Yggdrasil 认证服务器、会话服务器与 MinecraftServices 扩展协议（兼容 1.7 至 1.21+）。
- 支持 HMCL、PCL2 等主流启动器通过 `authlib-injector:yggdrasil-server:` 协议一键接入。
- 支持标准及高清 PNG 皮肤与披风上传（最大 2048×2048、单文件不超过 5MB），按 SHA-256 内容寻址。
- 支持微软正版账号授权验证，自动同步官方角色名、UUID、皮肤与披风。
- 支持 GitHub、Google、Discord、Microsoft 等第三方 OAuth2 账号登录与绑定。

## 启动器接入方法
1. 在 {$base}/register 注册账号并创建 Minecraft 角色。
2. 在 HMCL / PCL2 启动器中选择「添加外置登录（authlib-injector）」。
3. 填入认证服务器地址 `{$api}`，使用注册的邮箱/用户名与密码登录即可。
MD;
    exit;
}

/** 是否为 API 路径（此类路径不参与 SPA 回退，未匹配即 404） */
function isApiPath(string $path): bool
{
    static $prefixes = [
        '/api/', '/authserver/', '/sessionserver/', '/yggdrasil/', '/oauth/',
        '/minecraftservices/', '/users/', '/user/', '/profiles/', '/texture/',
        '/textures/', '/MinecraftSkins/',
    ];
    foreach ($prefixes as $prefix) {
        if (str_starts_with($path, $prefix)) {
            return true;
        }
    }
    return false;
}

if ($method === 'GET' && in_array($path, ['/robots.txt', '/sitemap.xml', '/llms.txt'], true)) {
    require_once __DIR__ . '/../src/Core.php';
    Config::loadEnv(__DIR__ . '/../.env');
    match ($path) {
        '/robots.txt' => serveRobots(),
        '/sitemap.xml' => serveSitemap(),
        '/llms.txt' => serveLlmsTxt(),
    };
}

if ($method === 'GET' && $path === '/') {
    if (!str_contains(strtolower($_SERVER['HTTP_ACCEPT'] ?? ''), 'text/html')) {
        require_once __DIR__ . '/../src/bootstrap.php';
        Yggdrasil::meta();
    }

    require_once __DIR__ . '/../src/Core.php';
    Config::loadEnv(__DIR__ . '/../.env');
    header('X-Authlib-Injector-API-Location: ' . Config::baseUrl() . '/yggdrasil');

    // 浏览器访问：返回单页应用外壳（安装状态由前端判断）
    serveApp('/');
}

require_once __DIR__ . '/../src/bootstrap.php';

$router = new Router();

// ---------------------------------------------------------------------------
// Yggdrasil 协议：同时注册无前缀与 /yggdrasil 前缀别名
// ---------------------------------------------------------------------------
$yggdrasil = [
    ['GET', '/authserver/publickeys', 'publicKeys'],
    ['POST', '/authserver/authenticate', 'authenticate'],
    ['POST', '/authserver/refresh', 'refresh'],
    ['POST', '/authserver/validate', 'validate'],
    ['POST', '/authserver/invalidate', 'invalidate'],
    ['POST', '/authserver/signout', 'signout'],
    ['POST', '/authserver/player/certificates', 'playerCertificates'],
    ['GET', '/authserver/player/attributes', 'playerAttributes'],
    ['GET', '/authserver/privacy/blocklist', 'privacyBlocklist'],
    ['GET', '/minecraftservices/publickeys', 'publicKeys'],
    ['GET', '/minecraftservices/player/attributes', 'playerAttributes'],
    ['GET', '/minecraftservices/privileges', 'privileges'],
    ['GET', '/minecraftservices/privacy/blocklist', 'privacyBlocklist'],
    ['POST', '/minecraftservices/player/certificates', 'playerCertificates'],
    ['POST', '/minecraftservices/events', 'events'],
    ['POST', '/minecraftservices/player/report', 'mcReport'],
    ['POST', '/minecraftservices/player/report/abuse', 'mcReport'],
    ['GET', '/minecraftservices/rollout/v1/msamigration', 'mcRolloutMsaMigration'],
    ['GET', '/minecraftservices/minecraft/profile', 'mcProfile'],
    ['GET', '/minecraftservices/minecraft/profile/namechange', 'mcNameChange'],
    ['GET', '/minecraftservices/minecraft/profile/name/{username}/available', 'mcNameAvailable'],
    ['GET', '/minecraftservices/minecraft/profile/lookup/name/{username}', 'profileByName'],
    ['POST', '/minecraftservices/minecraft/profile/lookup/bulk/byname', 'profilesByNames'],
    ['POST', '/minecraftservices/minecraft/profile/skins', 'mcUploadSkin'],
    ['DELETE', '/minecraftservices/minecraft/profile/skins/active', 'mcDeleteActiveSkin'],
    ['DELETE', '/minecraftservices/minecraft/profile/capes/active', 'mcDeleteActiveCape'],
    ['POST', '/sessionserver/session/minecraft/join', 'join'],
    ['GET', '/sessionserver/session/minecraft/hasJoined', 'hasJoined'],
    ['GET', '/sessionserver/session/minecraft/profile/{uuid}', 'profile'],
    ['GET', '/sessionserver/blockedservers', 'blockedServers'],
    ['GET', '/users/profiles/minecraft/{username}', 'profileByName'],
    ['GET', '/api/profiles/minecraft/{username}', 'profileByName'],
    ['POST', '/profiles/minecraft', 'profilesByNames'],
    ['POST', '/api/profiles/minecraft', 'profilesByNames'],
    ['GET', '/user/profiles/{uuid}/names', 'nameHistory'],
    ['PUT', '/api/user/profile/{uuid}/{textureType}', 'uploadTexture'],
    ['DELETE', '/api/user/profile/{uuid}/{textureType}', 'deleteTexture'],
];
foreach ($yggdrasil as [$m, $p, $handler]) {
    $router->add($m, $p, [Yggdrasil::class, $handler]);
    $router->add($m, '/yggdrasil' . $p, [Yggdrasil::class, $handler]);
}

// authlib-injector 会以 API 根（/api）拼接用户查询路径
$router->addMany(['GET'], ['/api/users/profiles/minecraft/{username}', '/yggdrasil/api/users/profiles/minecraft/{username}'], [Yggdrasil::class, 'profileByName']);

// 元数据
$router->addMany(['GET'], ['/yggdrasil', '/.well-known/yggdrasil', '/authserver', '/yggdrasil/authserver'], [Yggdrasil::class, 'meta']);

// 纹理
$router->addMany(['GET'], ['/texture/{hash}', '/textures/{hash}', '/yggdrasil/texture/{hash}', '/yggdrasil/textures/{hash}'], [Yggdrasil::class, 'texture']);
$router->addMany(['GET'], ['/texture/{type}/{id}', '/textures/{type}/{id}', '/yggdrasil/texture/{type}/{id}', '/yggdrasil/textures/{type}/{id}'], [Yggdrasil::class, 'textureRedirect']);
$router->add('GET', '/MinecraftSkins/{name}.png', [Yggdrasil::class, 'legacySkin']);

// ---------------------------------------------------------------------------
// 账户
// ---------------------------------------------------------------------------
$router->add('POST', '/api/register', [Account::class, 'register']);
$router->add('POST', '/api/login', [Account::class, 'login']);
$router->add('POST', '/api/logout', [Account::class, 'logout']);
$router->add('GET', '/api/me', [Account::class, 'me']);
$router->add('POST', '/api/verify-email', [Account::class, 'verifyEmail']);
$router->add('POST', '/api/resend-verification', [Account::class, 'resendVerification']);
$router->add('GET', '/api/profiles', [Account::class, 'listProfiles']);
$router->add('POST', '/api/profiles', [Account::class, 'createProfile']);
$router->add('PUT', '/api/profiles/{uuid}', [Account::class, 'updateProfile']);
$router->add('DELETE', '/api/profiles/{uuid}', [Account::class, 'deleteProfile']);
$router->add('POST', '/api/profiles/{uuid}/skin', [Account::class, 'uploadSkin']);
$router->add('POST', '/api/profiles/{uuid}/cape', [Account::class, 'uploadCape']);
$router->add('DELETE', '/api/profiles/{uuid}/skin', [Account::class, 'deleteSkin']);
$router->add('DELETE', '/api/profiles/{uuid}/cape', [Account::class, 'deleteCape']);

// ---------------------------------------------------------------------------
// 第三方集成
// ---------------------------------------------------------------------------
$router->add('GET', '/oauth/providers', [OAuth::class, 'providers']);
$router->add('GET', '/oauth/listProviders', [OAuth::class, 'listProviders']);
$router->add('GET', '/oauth/{provider}/redirect', [OAuth::class, 'redirect']);
$router->add('POST', '/oauth/{provider}/bind-url', [OAuth::class, 'bindUrl']);
$router->add('GET', '/oauth/{provider}/callback', [OAuth::class, 'callback']);
$router->add('POST', '/oauth/exchange', [OAuth::class, 'exchange']);
$router->add('POST', '/oauth/confirm', [OAuth::class, 'confirm']);
$router->add('POST', '/oauth/{provider}/unbind', [OAuth::class, 'unbind']);

$router->add('GET', '/api/official/ms/auth-url', [Official::class, 'msAuthUrl']);
$router->add('POST', '/api/official/ms/exchange', [Official::class, 'msExchange']);
$router->add('POST', '/api/official/verify', [Official::class, 'verifyAndSync']);
$router->add('GET', '/api/official/health', [Official::class, 'health']);

// ---------------------------------------------------------------------------
// 管理后台
// ---------------------------------------------------------------------------
$router->add('GET', '/api/admin/users', [Admin::class, 'users']);
$router->add('PUT', '/api/admin/users/{id}', [Admin::class, 'updateUser']);
$router->add('DELETE', '/api/admin/users/{id}', [Admin::class, 'deleteUser']);
$router->add('POST', '/api/admin/users/{id}/disable', [Admin::class, 'disableUser']);
$router->add('POST', '/api/admin/users/{id}/enable', [Admin::class, 'enableUser']);
$router->add('POST', '/api/admin/users/{id}/promote', [Admin::class, 'promoteUser']);
$router->add('POST', '/api/admin/users/{id}/demote', [Admin::class, 'demoteUser']);
$router->add('PUT', '/api/admin/users/{id}/verify-email', [Admin::class, 'updateEmailVerification']);
$router->add('GET', '/api/admin/oauth-providers', [Admin::class, 'oauthProviders']);
$router->add('POST', '/api/admin/oauth-providers', [Admin::class, 'createOAuthProvider']);
$router->add('PUT', '/api/admin/oauth-providers/{id}', [Admin::class, 'updateOAuthProvider']);
$router->add('DELETE', '/api/admin/oauth-providers/{id}', [Admin::class, 'deleteOAuthProvider']);
$router->add('GET', '/api/admin/settings', [Admin::class, 'getSettings']);
$router->add('PUT', '/api/admin/settings', [Admin::class, 'updateSettings']);

// --------------$path-------------------------------------------------------------
// 安装
// ---------------------------------------------------------------------------
$router->add('GET', '/api/install/status', [Install::class, 'status']);
$router->add('POST', '/api/install/test-db', [Install::class, 'testDb']);
$router->add('POST', '/api/install', [Install::class, 'install']);

// 分发；未匹配的 HTML 请求回退到单页应用（前端路由）
if (!$router->dispatch($method, $path)) {
    if ($method === 'GET' && !isApiPath($path) && str_contains(strtolower($_SERVER['HTTP_ACCEPT'] ?? ''), 'text/html')) {
        serveApp();
    }
    Response::error('Not Found', 404);
}
