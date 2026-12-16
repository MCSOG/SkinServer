<?php

declare(strict_types=1);

/**
 * Storage.php — 纹理存储
 * 支持 local / s3（兼容 AWS S3、R2、MinIO 等）/ cloudreve / onedrive（后两者走 WebDAV）。
 */
final class Storage
{
    /** 按内容哈希保存纹理（sha256.png） */
    public static function putTexture(string $hash, string $tmpFile, string $mime, bool $isUpload = true): void
    {
        $filename = $hash . '.png';
        match (Config::storageDriver()) {
            's3' => self::putS3($filename, $tmpFile, $mime, Config::s3()),
            'cloudreve' => self::putWebdav($filename, $tmpFile, $mime, Config::webdav('cloudreve')),
            'onedrive' => self::putWebdav($filename, $tmpFile, $mime, Config::webdav('onedrive')),
            default => self::putLocal($filename, $tmpFile, $isUpload),
        };
    }

    /** 读取纹理内容；返回 null 表示不存在 */
    public static function readTexture(string $hash): ?string
    {
        return match (Config::storageDriver()) {
            's3' => self::readS3($hash . '.png', Config::s3()),
            'cloudreve' => self::readWebdav($hash . '.png', Config::webdav('cloudreve')),
            'onedrive' => self::readWebdav($hash . '.png', Config::webdav('onedrive')),
            default => self::readLocal($hash . '.png'),
        };
    }

    private static function putLocal(string $name, string $tmpFile, bool $isUpload): void
    {
        $target = self::localPath($name);
        if (!is_dir(dirname($target))) {
            mkdir(dirname($target), 0775, true);
        }
        // 内容寻址：相同 sha256 文件已存在时无需重复覆盖
        if (is_file($target)) {
            if (!$isUpload) {
                @unlink($tmpFile);
            }
            return;
        }
        $ok = $isUpload ? move_uploaded_file($tmpFile, $target) : @rename($tmpFile, $target);
        if (!$ok) {
            Response::error('Upload failed', 500);
        }
    }

    private static function readLocal(string $name): ?string
    {
        $path = self::localPath($name);
        return is_file($path) ? (string) file_get_contents($path) : null;
    }

    private static function localPath(string $name): string
    {
        return rtrim(Config::localStoragePath(), '/\\') . '/' . $name;
    }

    private static function putWebdav(string $name, string $tmpFile, string $mime, array $cfg): void
    {
        [$url, $user, $pass] = [$cfg['url'], $cfg['user'], $cfg['pass']];
        if ($url === '' || $user === '' || $pass === '') {
            Response::error('Storage not configured', 500);
        }
        $fh = fopen($tmpFile, 'rb');
        $ch = curl_init($url . '/' . $name);
        curl_setopt_array($ch, [
            CURLOPT_PUT => true,
            CURLOPT_INFILE => $fh,
            CURLOPT_INFILESIZE => filesize($tmpFile),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_USERPWD => $user . ':' . $pass,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => ['Content-Type: ' . $mime],
        ]);
        $ok = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        fclose($fh);
        if ($ok === false || $code < 200 || $code >= 300) {
            Response::error('Upload failed', 500, ['status' => $code]);
        }
    }

    private static function readWebdav(string $name, array $cfg): ?string
    {
        if ($cfg['url'] === '' || $cfg['user'] === '') {
            return null;
        }
        $ch = curl_init($cfg['url'] . '/' . $name);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_USERPWD => $cfg['user'] . ':' . $cfg['pass'],
            CURLOPT_TIMEOUT => 20,
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ($body !== false && $code === 200) ? (string) $body : null;
    }

    // ------------------------------------------------------------------
    // S3 兼容对象存储（AWS Signature V4，零外部依赖）
    // ------------------------------------------------------------------

    private static function putS3(string $name, string $tmpFile, string $mime, array $cfg): void
    {
        if ($cfg['endpoint'] === '' || $cfg['bucket'] === '' || $cfg['access_key'] === '' || $cfg['secret_key'] === '') {
            Response::error('S3 storage not configured', 500);
        }
        $payloadHash = (string) hash_file('sha256', $tmpFile);
        [$code] = self::s3Request('PUT', $name, $cfg, $payloadHash, $tmpFile, $mime);
        if ($code < 200 || $code >= 300) {
            Response::error('S3 upload failed', 500, ['status' => $code]);
        }
    }

    private static function readS3(string $name, array $cfg): ?string
    {
        if ($cfg['endpoint'] === '' || $cfg['bucket'] === '' || $cfg['access_key'] === '' || $cfg['secret_key'] === '') {
            return null;
        }
        [$code, $body] = self::s3Request('GET', $name, $cfg, hash('sha256', ''));
        return ($code === 200 && $body !== null) ? $body : null;
    }

    /**
     * 发送经 AWS SigV4 签名的 S3 请求，返回 [httpCode, responseBody]。
     * 同时支持路径风格（MinIO/R2）与虚拟主机风格（AWS S3/OSS）。
     */
    private static function s3Request(
        string $method,
        string $name,
        array $cfg,
        string $payloadHash,
        ?string $uploadFile = null,
        ?string $contentType = null
    ): array {
        $parts = parse_url($cfg['endpoint']);
        if (!$parts || empty($parts['scheme']) || empty($parts['host'])) {
            return [0, null];
        }

        $scheme = strtolower((string) $parts['scheme']);
        $baseHost = (string) $parts['host'];
        $port = isset($parts['port']) ? (int) $parts['port'] : null;
        $isDefaultPort = $port === null || ($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443);
        $portSuffix = $isDefaultPort ? '' : (':' . $port);

        $objectKey = ($cfg['prefix'] !== '' ? $cfg['prefix'] . '/' : '') . $name;
        $encodedKey = implode('/', array_map('rawurlencode', explode('/', ltrim($objectKey, '/'))));
        $basePath = rtrim((string) ($parts['path'] ?? ''), '/');

        if ($cfg['path_style']) {
            $hostHeader = $baseHost . $portSuffix;
            $canonicalUri = $basePath . '/' . rawurlencode($cfg['bucket']) . '/' . $encodedKey;
        } else {
            $hostHeader = $cfg['bucket'] . '.' . $baseHost . $portSuffix;
            $canonicalUri = $basePath . '/' . $encodedKey;
        }
        if ($canonicalUri === '' || $canonicalUri[0] !== '/') {
            $canonicalUri = '/' . $canonicalUri;
        }

        $amzDate = gmdate('Ymd\THis\Z');
        $dateStamp = gmdate('Ymd');
        $region = $cfg['region'];
        $scope = "{$dateStamp}/{$region}/s3/aws4_request";

        $signedHeaders = 'host;x-amz-content-sha256;x-amz-date';
        $canonicalHeaders = "host:{$hostHeader}\nx-amz-content-sha256:{$payloadHash}\nx-amz-date:{$amzDate}\n";
        $canonicalRequest = "{$method}\n{$canonicalUri}\n\n{$canonicalHeaders}\n{$signedHeaders}\n{$payloadHash}";
        $stringToSign = "AWS4-HMAC-SHA256\n{$amzDate}\n{$scope}\n" . hash('sha256', $canonicalRequest);

        $kDate = hash_hmac('sha256', $dateStamp, 'AWS4' . $cfg['secret_key'], true);
        $kRegion = hash_hmac('sha256', $region, $kDate, true);
        $kService = hash_hmac('sha256', 's3', $kRegion, true);
        $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);
        $signature = hash_hmac('sha256', $stringToSign, $kSigning);

        $headers = [
            "Host: {$hostHeader}",
            "x-amz-content-sha256: {$payloadHash}",
            "x-amz-date: {$amzDate}",
            "Authorization: AWS4-HMAC-SHA256 Credential={$cfg['access_key']}/{$scope}, SignedHeaders={$signedHeaders}, Signature={$signature}",
            'Expect:',
        ];
        if ($contentType !== null) {
            $headers[] = 'Content-Type: ' . $contentType;
        }

        $url = "{$scheme}://{$hostHeader}{$canonicalUri}";
        $ch = curl_init($url);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 30,
        ];

        $fh = null;
        if ($method === 'PUT' && $uploadFile !== null) {
            $fh = fopen($uploadFile, 'rb');
            if ($fh === false) {
                curl_close($ch);
                return [0, null];
            }
            $opts[CURLOPT_UPLOAD] = true;
            $opts[CURLOPT_INFILE] = $fh;
            $opts[CURLOPT_INFILESIZE] = filesize($uploadFile);
        }

        curl_setopt_array($ch, $opts);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($fh !== null) {
            fclose($fh);
        }
        return [$code, $body === false ? null : (string) $body];
    }
}
