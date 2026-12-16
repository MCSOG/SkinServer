# MCSOG Skin Server — Yggdrasil 皮肤站

一个轻量、自托管的 Minecraft **Yggdrasil** 皮肤站与外置登录服务端（完整兼容 `authlib-injector`），后端基于原生 PHP 8.0+ 与 MySQL/MariaDB，前端采用 Vue 3 + Element Plus 单页应用，零构建依赖，开箱即用。

---

## 核心特性

- **完整 Yggdrasil 协议支持**：覆盖认证服务器、会话服务器、角色查询、纹理上传/下发、RSA 公钥签名与 `minecraftservices` 扩展接口，同时提供无前缀与 `/yggdrasil` 前缀别名。
- **开箱即用的 Web 安装向导**：自动执行运行环境与目录权限预检、数据库连接测试、`.env` 生成、表结构导入、管理员创建与安装锁写入。
- **多存储后端**：支持本地内容寻址存储（SHA-256 去重）、**S3 兼容对象存储**（AWS S3 / Cloudflare R2 / MinIO / 阿里云 OSS 等，内置 AWS Signature V4 零依赖签名）以及 Cloudreve / OneDrive WebDAV 存储。
- **账号与身份集成**：
  - 邮箱验证与 SMTP 发信（含限流防轰炸）。
  - 第三方 OAuth 登录与账号绑定（内置适配 GitHub、Google、Discord、Microsoft 及自定义 OAuth2 提供商）。
  - 微软正版账号验证，一键同步官方角色名、UUID、皮肤与披风。
- **可视化管理后台**：用户管理、OAuth 提供商管理、系统配置（支持 `.env` 与数据库 `settings` 分层持久化，敏感密钥不回显）。
- **纵深安全防护**：全量预处理语句、`password_hash`、`RateLimiter` 防爆破、SSRF 防护（IPv4/IPv6 + 禁止重定向跟随）、PNG 真实性与尺寸校验、同源 CORS 限制、过期会话/令牌自动清理。

---

## 目录结构

```text
yggdrasil/
├── db/
│   └── schema.sql          # 数据库表结构（安装向导自动导入）
├── src/
│   ├── bootstrap.php       # 启动引导：错误处理、环境加载、Authorization 透传、CORS
│   ├── Core.php            # 基础设施：Config / Db / Response / Util / Router / Auth / RateLimiter / Mailer
│   ├── Storage.php         # 纹理存储：Local / Cloudreve WebDAV / OneDrive WebDAV
│   ├── Yggdrasil.php       # Yggdrasil 协议实现：认证、会话、角色、纹理、RSA 密钥与签名
│   ├── Account.php         # 用户账户：注册、登录、角色管理、皮肤/披风上传、邮箱验证
│   ├── External.php        # 第三方集成：OAuth 登录与绑定、微软正版验证与同步
│   ├── Admin.php           # 管理后台：用户管理、OAuth 配置、系统配置
│   └── Install.php         # 安装向导：环境预检、数据库测试、初始化安装
├── public/                 # Web 站点根目录（DocumentRoot 必须指向此目录）
│   ├── index.php           # 前端控制器 + 路由表 + SPA HTML 外壳
│   ├── .htaccess           # Apache 重写与 Authorization 透传规则
│   ├── app.js              # Vue 3 + Element Plus 单页应用
│   ├── style.css           # 全局样式
│   ├── assets/             # 前端离线依赖（Vue / Vue Router / Element Plus / Axios）
│   └── textures/           # [数据目录] 本地纹理存储（.gitignore 已忽略内容）
├── keys/                   # [数据目录] 服务端 RSA 密钥对与 app_secret（.gitignore 已忽略内容）
├── logs/                   # [数据目录] PHP 错误日志（.gitignore 已忽略内容）
├── .env.example            # 环境变量模板
├── .gitignore              # 忽略 .env、install.lock 及运行时数据目录
└── README.md               # 项目文档
```

> **安全提示**：Web 服务器的站点根目录（`DocumentRoot` / `root`）**必须**指向 `public/`，切勿将项目根目录暴露到公网，以防止 `.env`、`keys/`、`logs/`、`db/` 被直接访问。

---

## 环境要求

| 组件 | 要求 | 说明 |
| --- | --- | --- |
| PHP | **8.0+** | 推荐 PHP 8.1 / 8.2 / 8.3 |
| PHP 必需扩展 | `mysqli`、`openssl`、`curl` | 数据库、RSA 签名、OAuth/WebDAV/正版验证 |
| PHP 可选扩展 | `gd`、`mbstring` | PNG 二次解码校验、邮件头 UTF-8 编码 |
| 数据库 | MySQL 5.7+ / 8.0+ 或 MariaDB 10.3+ | 需使用 `utf8mb4` 字符集 |
| Web 服务器 | Apache 2.4+（启用 `mod_rewrite`）或 Nginx + PHP-FPM | 本地开发可直接使用 PHP 内置服务器 |

---

## 快速入门

### 方式一：本地开发快速体验

1. **获取代码并创建空数据库**：

   ```bash
   git clone <仓库地址> yggdrasil
   cd yggdrasil
   ```

   在 MySQL 中创建一个空数据库（例如 `yggdrasil`）：

   ```sql
   CREATE DATABASE yggdrasil CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   ```

2. **启动 PHP 内置服务器**（指向 `public/` 并使用 `public/index.php` 作为路由脚本）：

   ```bash
   php -S localhost:8000 -t public public/index.php
   ```

3. **完成 Web 安装向导**：
   浏览器打开 `http://localhost:8000`，系统会自动检测未安装并跳转至 `/install`：
   - 确认顶部「环境检查」所有必需项均显示**通过**。
   - 填写管理员账号（用户名 3-16 位字母/数字/下划线、有效邮箱、至少 6 位密码）、站点地址（如 `http://localhost:8000`）和数据库连接信息。
   - 点击 **测试连接** 确认数据库连通后，点击 **开始安装**。
   - 安装成功后自动写入 `.env`、建表、创建管理员并生成 `install.lock`，随后跳转登录页。

---

### 方式二：生产服务器部署（Linux）

#### 1. 拉取代码并设置目录权限

```bash
git clone <仓库地址> /var/www/yggdrasil
cd /var/www/yggdrasil

# 将项目目录属主设为 Web 服务运行用户（如 www-data / nginx / apache）
chown -R www-data:www-data /var/www/yggdrasil
chmod -R 755 /var/www/yggdrasil
chmod -R 775 /var/www/yggdrasil/keys /var/www/yggdrasil/logs /var/www/yggdrasil/public/textures
```

> 安装阶段 Web 进程需要在项目根目录写入 `.env` 与 `install.lock`，请确保安装期间项目根目录对 Web 运行用户可写。安装完成后若无需在后台修改 `BASE_URL`/`DB_*`，可将 `.env` 设为只读（`chmod 640 .env`）。

#### 2. 创建数据库与专用用户

```sql
CREATE DATABASE yggdrasil CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'yggdrasil'@'127.0.0.1' IDENTIFIED BY '请替换为强密码';
GRANT ALL PRIVILEGES ON yggdrasil.* TO 'yggdrasil'@'127.0.0.1';
FLUSH PRIVILEGES;
```

#### 3. 配置 Web 服务器

##### Nginx + PHP-FPM 示例

```nginx
server {
    listen 80;
    listen 443 ssl http2;
    server_name skin.example.com;

    root /var/www/yggdrasil/public;
    index index.php;

    # 允许最大 6MB 上传（皮肤/披风单文件上限 5MB）
    client_max_body_size 6m;

    # 静态文件优先命中，其余统一交由前端控制器处理
    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_param HTTP_AUTHORIZATION $http_authorization;
        fastcgi_pass unix:/run/php/php8.2-fpm.sock;
    }

    # 禁止访问隐藏文件（如 .htaccess）
    location ~ /\. {
        deny all;
    }
}
```

##### Apache 示例

确保启用 `mod_rewrite`，并将虚拟主机 `DocumentRoot` 指向 `/var/www/yggdrasil/public`（项目自带 [public/.htaccess](public/.htaccess) 已包含重写与 `Authorization` 头透传规则）：

```apache
<VirtualHost *:80>
    ServerName skin.example.com
    DocumentRoot /var/www/yggdrasil/public

    <Directory /var/www/yggdrasil/public>
        Options -Indexes +FollowSymLinks
        AllowOverride All
        Require all granted
    </Directory>
</VirtualHost>
```

#### 4. 运行安装向导

访问 `https://skin.example.com`，自动跳转 `/install` 完成环境预检与安装配置。安装完成后系统即刻可用。

---

## 配置说明

### 配置存储与优先级

系统采用 **`.env` + 数据库 `settings` 表** 分层配置：

1. **基础连接与站点项（仅存 `.env`）**：`BASE_URL`、`APP_SECRET`、`DB_HOST`、`DB_PORT`、`DB_NAME`、`DB_USER`、`DB_PASS`、`DB_CONNECT_TIMEOUT`。在管理后台修改这些项会自动写回 `.env`。
2. **业务与集成项（存数据库 `settings` 表，优先于 `.env`）**：存储驱动、WebDAV、SMTP、邮箱验证开关、微软正版验证参数、`BLOCKED_SERVERS`。在管理后台修改后会立即生效。
3. **敏感密钥保护**：`DB_PASS`、`SMTP_PASS`、`MS_CLIENT_SECRET`、`CLOUDREVE_WEBDAV_PASS`、`ONEDRIVE_WEBDAV_PASS` 与 OAuth `client_secret` 不会明文回显到前端，留空保存将保留原值。

所有可用配置项参见 [.env.example](.env.example)。

### 存储驱动配置

- **`local`（默认）**：文件以 `<sha256>.png` 保存在 `LOCAL_STORAGE_PATH`（默认为 `public/textures`），通过 `/texture/{hash}` 统一对外提供服务并附带强缓存与 ETag。
- **`s3`**：兼容 AWS S3、Cloudflare R2、MinIO、阿里云 OSS（S3 兼容协议）等对象存储，内置 AWS Signature V4 签名（零外部依赖）。在管理后台「系统配置」中设置 `STORAGE_DRIVER=s3` 并填写 `S3_ENDPOINT`、`S3_REGION`、`S3_BUCKET`、`S3_ACCESS_KEY`、`S3_SECRET_KEY`、`S3_PREFIX`（默认 `textures`）、`S3_PATH_STYLE`（MinIO / R2 建议开启 `1`，AWS S3 虚拟主机风格设为 `0`）。所有纹理仍通过 `/texture/{hash}` 统一读取下发，私有桶同样可用。
- **`cloudreve` / `onedrive`**：通过 WebDAV 上传与读取纹理，在管理后台「系统配置」中设置 `STORAGE_DRIVER` 及对应的 `*_WEBDAV_URL`、`*_WEBDAV_USER`、`*_WEBDAV_PASS`。

### 第三方 OAuth 配置

1. 在管理后台 → **OAuth 配置** 中新增提供商（支持 `github`、`google`、`discord`、`microsoft` 或其他标准 OAuth2 提供商）。
2. 在第三方平台填写回调地址：`https://你的域名/oauth/{provider_key}/callback`。
3. 仅当第三方返回的邮箱已通过验证时才允许自动关联本地同名邮箱账号；未匹配时用户可在绑定页选择注册新账号或绑定已有账号。

### 微软正版验证配置

1. 在 Azure Portal（Microsoft Entra ID）注册应用，添加 Web 重定向 URI：`https://你的域名/ms-callback`。
2. 在管理后台 → **系统配置** 中填写 `MS_CLIENT_ID`、`MS_CLIENT_SECRET`、`MS_REDIRECT_URI`（默认 `BASE_URL/ms-callback`）、`MS_TENANT`（个人微软账号使用 `consumers`）。
3. 登录后前往 **正版验证** 页面即可同步官方角色名、UUID、皮肤与披风。

### 启动器接入（HMCL / PCL2）

登录后进入 **启动器接入** 页面，将「拖拽添加第三方登录」按钮直接拖入启动器，或手动添加认证服务器地址：

```text
https://你的域名/yggdrasil
```

---

## 接口总览

### Yggdrasil 协议接口

> 以下接口均同时注册**无前缀**与 **`/yggdrasil` 前缀**别名。

| 分组 | 方法与路径 | 说明 |
| --- | --- | --- |
| 元数据 | `GET /`（非 HTML）、`GET /yggdrasil`、`GET /.well-known/yggdrasil`、`GET /authserver` | API 元数据与 `signaturePublickey` |
| 认证 | `POST /authserver/authenticate`、`/refresh`、`/validate`、`/invalidate`、`/signout` | 登录、刷新、校验、吊销、登出 |
| 证书/公钥 | `GET /authserver/publickeys`、`POST /authserver/player/certificates` | 公钥与玩家聊天签名证书 |
| 会话 | `POST /sessionserver/session/minecraft/join`、`GET /sessionserver/session/minecraft/hasJoined`、`GET /sessionserver/session/minecraft/profile/{uuid}`、`GET /sessionserver/blockedservers` | 进服校验、角色属性、屏蔽列表 |
| 角色查询 | `GET /users/profiles/minecraft/{username}`、`GET /api/users/profiles/minecraft/{username}`、`GET /api/profiles/minecraft/{username}`、`POST /profiles/minecraft`、`POST /api/profiles/minecraft`、`GET /user/profiles/{uuid}/names` | 单/批量查角色（单次最多 100）与历史名 |
| 纹理 | `PUT/DELETE /api/user/profile/{uuid}/{textureType}`、`GET /texture/{hash}`、`GET /texture/{type}/{id}`、`GET /MinecraftSkins/{name}.png` | 纹理上传/删除/读取/兼容 |
| MinecraftServices | `GET /minecraftservices/publickeys`、`/player/attributes`、`/privileges`、`/privacy/blocklist`、`/rollout/v1/msamigration`、`/minecraft/profile`、`/minecraft/profile/namechange`、`/minecraft/profile/name/{username}/available`、`/minecraft/profile/lookup/name/{username}`；`POST /minecraftservices/player/certificates`、`/events`、`/player/report`、`/player/report/abuse`、`/minecraft/profile/lookup/bulk/byname`、`/minecraft/profile/skins`；`DELETE /minecraftservices/minecraft/profile/skins/active`、`/minecraft/profile/capes/active` | Minecraft 1.19–1.21+ 客户端扩展接口 |

### 控制台与后台 REST API

| 模块 | 方法与路径 | 说明 |
| --- | --- | --- |
| 安装向导 | `GET /api/install/status`、`POST /api/install/test-db`、`POST /api/install` | 状态/环境预检、测试数据库、执行安装 |
| 用户账户 | `POST /api/register`、`/api/login`、`/api/logout`、`GET /api/me`、`POST /api/verify-email`、`/api/resend-verification` | 注册、登录、注销、个人信息、邮箱验证 |
| 角色纹理 | `GET/POST /api/profiles`、`PUT/DELETE /api/profiles/{uuid}`、`POST/DELETE /api/profiles/{uuid}/skin`、`/cape` | 角色 CRUD 与皮肤/披风管理 |
| 第三方 OAuth | `GET /oauth/providers`、`/oauth/listProviders`、`/oauth/{provider}/redirect`、`/oauth/{provider}/callback`、`POST /oauth/{provider}/bind-url`、`/oauth/exchange`、`/oauth/confirm`、`/oauth/{provider}/unbind` | OAuth 登录、安全绑定与解绑 |
| 正版认证 | `GET /api/official/ms/auth-url`、`POST /api/official/ms/exchange`、`POST /api/official/verify`、`GET /api/official/health` | 微软正版授权同步与连通性检查 |
| 管理后台 | `GET /api/admin/users`、`PUT/DELETE /api/admin/users/{id}`、`POST /api/admin/users/{id}/{disable,enable,promote,demote}`、`PUT /api/admin/users/{id}/verify-email`、`GET/POST/PUT/DELETE /api/admin/oauth-providers`、`GET/PUT /api/admin/settings` | 管理员专属接口 |

---

## 安全机制说明

- **数据库安全**：全量采用 `mysqli` 预处理语句，杜绝 SQL 注入。
- **凭证与会话**：密码使用 `password_hash()`；令牌 30 天过期；禁用用户立即吊销全部令牌；`hasJoined` 限 60 秒有效且一次性消费；OAuth 回调使用一次性短期登录码换取令牌，不在 URL 中暴露 `accessToken`。
- **防爆破与限流**：登录、注册、Yggdrasil `authenticate`/`signout`、重发验证邮件、OAuth 绑定登录、证书签发均受 `RateLimiter` 限制。
- **防 SSRF 与上传校验**：`Util::isFetchableUrl()` 校验 IPv4/IPv6 并拦截内网与保留地址；`/MinecraftSkins/{name}.png` 禁用重定向跟随并限制超时与 5MB 体积；所有上传皮肤/披风均校验 PNG 魔数、标准比例尺寸及 5MB 上限。
- **自动维护**：登录/签发令牌时概率性自动清理 `access_tokens`、`joins`、`oauth_states`、`oauth_pending_states`、`email_verifications`、`auth_attempts` 中的过期记录。

---

## 运维、迁移与故障排查

### 备份与迁移到新服务器

在原服务器备份以下数据：
1. MySQL 数据库（`mysqldump -u yggdrasil -p yggdrasil > yggdrasil.sql`）。
2. `keys/` 目录（**重要**：保留 `private.pem` / `public.pem` 以保证 `signaturePublickey` 不变，避免客户端重新添加认证服务器）。
3. 使用本地存储时的 `public/textures/` 目录。
4. `.env` 与 `install.lock`（迁移到新服务器并恢复数据库与上述文件后即可直接运行，无需重跑安装向导）。

### 常见问题

- **登录后一直提示 `Unauthorized`（401）**：检查 Web 服务器是否透传了 `Authorization` 请求头（Apache 需启用 `mod_rewrite` 与 `AllowOverride All`；Nginx 需配置 `fastcgi_param HTTP_AUTHORIZATION $http_authorization;`）。
- **安装向导提示目录不可写**：按「生产服务器部署」步骤检查项目根目录、`keys/`、`logs/`、`public/textures/` 的属主与写入权限。
- **修改 `BASE_URL` 后启动器无法加载皮肤**：确认 `BASE_URL` 与实际访问协议/域名一致（生产环境强烈建议启用 HTTPS），且启动器已刷新认证服务器元数据。
- **运行日志位置**：所有 PHP 错误与未捕获异常记录在 `logs/php_error.log`。

