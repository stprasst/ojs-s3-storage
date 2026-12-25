<?php

/**
 * @file plugins/generic/s3Storage/classes/S3Client.php
 *
 * Copyright (c) 2026 Stefanus Eko Prasetyo
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class S3Client
 *
 * @ingroup plugins_generic_s3Storage
 *
 * @brief Minimal, dependency-free S3-compatible storage client speaking
 *  AWS Signature Version 4. Targets Cloudflare R2 primarily, works with
 *  any S3-compatible API (AWS S3, Wasabi, DigitalOcean Spaces, MinIO, ...).
 *
 *  Requires only PHP >= 8.0 with ext-curl. No SDK, no compiled extensions.
 */

namespace APP\plugins\generic\s3Storage\classes;

class S3Client
{
    /** sha256 of an empty string, used as payload hash for bodyless requests */
    public const EMPTY_SHA256 = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

    /** payload hash that instructs S3 not to verify the request body hash */
    public const UNSIGNED_PAYLOAD = 'UNSIGNED-PAYLOAD';

    /** files >= this size are uploaded with the multipart API */
    public const MULTIPART_THRESHOLD = 64 * 1024 * 1024;

    /** part size for multipart uploads */
    public const PART_SIZE = 16 * 1024 * 1024;

    /** maximum automatic retries for transient S3 / transport errors */
    public const MAX_RETRIES = 2;

    /** max keys per S3 DeleteObjects batch request */
    public const DELETE_BATCH_SIZE = 1000;

    /** HTTP statuses safe to retry with backoff */
    private const RETRYABLE_HTTP_STATUSES = [429, 500, 502, 503, 504];

    /** cURL error codes considered transient network glitches */
    private const RETRYABLE_CURL_ERRNOS = [6, 7, 18, 28, 35, 52, 55, 56];

    /** @var string endpoint as scheme://host[:port], no trailing slash */
    private string $endpoint;

    /** @var string AWS region or 'auto' for Cloudflare R2 */
    private string $region;

    /** @var string bucket name */
    private string $bucket;

    /** @var string access key id */
    private string $accessKeyId;

    /** @var string secret access key */
    private string $secretAccessKey;

    /** @var bool true (default) uses https://host/bucket/key, false uses bucket.host */
    private bool $usePathStyle;

    /** @var string optional prefix prepended to every object key inside the bucket */
    private string $prefix;

    /** @var int total curl timeout per request; 0 = unlimited (streaming/multipart) */
    private int $timeout;

    /** @var int maximum automatic retries for transient errors */
    private int $maxRetries;

    /** @var bool verify TLS peer and hostname */
    private bool $verifySsl;

    /** @var array<string, array{size:int,etag:string,lastModified:string,contentType:string}> per-request HEAD cache */
    private array $headCache = [];

    /** @var mixed reusable cURL handle for HTTP keep-alive & TLS session reuse */
    private $curlHandle = null;

    /**
     * @param array $config endpoint, region, bucket, accessKeyId,
     *  secretAccessKey, usePathStyle, keyPrefix, timeout, verifySsl
     */
    public function __construct(array $config)
    {
        foreach (['endpoint', 'bucket', 'accessKeyId', 'secretAccessKey'] as $key) {
            if (empty($config[$key])) {
                throw new S3Exception(__CLASS__ . ": missing required config \"{$key}\".");
            }
        }

        $endpoint = rtrim(trim((string) $config['endpoint']), '/');
        if (preg_match('/[\s\x00-\x1f]/', $endpoint)) {
            throw new S3Exception(__CLASS__ . ': invalid characters in endpoint URL.');
        }
        if (!preg_match('#^https?://#i', $endpoint)) {
            $endpoint = 'https://' . $endpoint;
        }
        $parts = parse_url($endpoint);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = (string) ($parts['host'] ?? '');
        if (!in_array($scheme, ['http', 'https'], true)
            || $host === ''
            || self::isBlockedMetadataHost($host)
            || isset($parts['user'], $parts['pass'])
            || isset($parts['user'])
            || isset($parts['query'])
            || isset($parts['fragment'])
            || (!empty($parts['path']) && $parts['path'] !== '/')) {
            throw new S3Exception(__CLASS__ . ': endpoint must be a bare http(s)://host[:port] URL.');
        }
        $port = isset($parts['port']) ? ':' . (int) $parts['port'] : '';
        $this->endpoint = $scheme . '://' . $host . $port;

        $region = trim((string) ($config['region'] ?? '')) ?: 'auto';
        if (!preg_match('/^[a-z0-9-]+$/i', $region)) {
            throw new S3Exception(__CLASS__ . ': invalid region identifier.');
        }
        $this->region = $region;

        $bucket = trim((string) $config['bucket']);
        if ($bucket === '' || preg_match('/[\s\/\\\\\x00-\x1f]/', $bucket)) {
            throw new S3Exception(__CLASS__ . ': invalid bucket name.');
        }
        $this->bucket = $bucket;

        $this->accessKeyId = (string) $config['accessKeyId'];
        $this->secretAccessKey = (string) $config['secretAccessKey'];
        $this->usePathStyle = (bool) ($config['usePathStyle'] ?? true);
        $this->prefix = isset($config['keyPrefix']) ? trim((string) $config['keyPrefix'], "/ \t\n\r") : '';
        $this->timeout = (int) ($config['timeout'] ?? 60);
        $this->maxRetries = max(0, min(5, (int) ($config['maxRetries'] ?? self::MAX_RETRIES)));
        $this->verifySsl = (bool) ($config['verifySsl'] ?? true);
    }

    public function __destruct()
    {
        if ($this->curlHandle !== null) {
            @curl_close($this->curlHandle);
            $this->curlHandle = null;
        }
    }

    /**
     * Block cloud instance metadata endpoints (AWS/GCP/Azure/Alibaba IMDS)
     * to prevent SSRF credential theft while still permitting localhost/LAN
     * endpoints for self-hosted MinIO.
     */
    public static function isBlockedMetadataHost(string $host): bool
    {
        $h = strtolower(trim($host, "[] \t\n\r."));
        if ($h === '') {
            return true;
        }
        $blockedHosts = [
            '169.254.169.254',
            '169.254.170.2',
            '100.100.100.200',
            'fd00:ec2::254',
            'metadata.google.internal',
            'metadata.goog',
            'metadata',
        ];
        if (in_array($h, $blockedHosts, true)) {
            return true;
        }
        // Reject link-local IPv4 (169.254.0.0/16) and IPv4-mapped IPv6 equivalents
        $v4 = str_starts_with($h, '::ffff:') ? substr($h, 7) : $h;
        if (filter_var($v4, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
            && str_starts_with($v4, '169.254.')) {
            return true;
        }
        return false;
    }

    /**
     * Check that the bucket is reachable and credentials are valid.
     */
    public function testConnection(): bool
    {
        // HEAD on the bucket root; a 403 would mean bad credentials,
        // a 404 a missing bucket (or a provider without HeadBucket
        // support, in which case fall back to a shallow list call).
        try {
            $this->send('HEAD', '', []);
            return true;
        } catch (S3Exception $e) {
            if ($e->getS3Code() === 'NoSuchBucket' || $e->getStatus() === 404) {
                throw new S3Exception("Bucket \"{$this->bucket}\" not found.", $e->getStatus(), $e->getS3Code());
            }
        }
        // Fallback: ListObjectsV2 with 1 key proves both auth and access.
        $this->send('GET', '', ['list-type' => '2', 'max-keys' => '1']);
        return true;
    }

    /**
     * Create the configured bucket. Fails with 409 when it already exists.
     * us-east-1 and 'auto' (Cloudflare R2) take no location constraint.
     */
    public function createBucket(): void
    {
        $location = strtolower($this->region);
        if ($location === '' || $location === 'us-east-1' || $location === 'auto') {
            $this->send('PUT', '', []);
        } else {
            $xml = '<CreateBucketConfiguration><LocationConstraint>'
                . htmlspecialchars($this->region, ENT_XML1)
                . '</LocationConstraint></CreateBucketConfiguration>';
            $this->send('PUT', '', [], [
                'body' => $xml,
                'contentType' => 'application/xml',
                'payloadHash' => hash('sha256', $xml),
            ]);
        }
    }

    /**
     * Does an object exist?
     */
    public function objectExists(string $key): bool
    {
        if (ltrim($key, '/') === '') {
            return false;
        }
        try {
            $this->headObject($key);
            return true;
        } catch (S3Exception $e) {
            if ($e->getStatus() === 404) {
                return false;
            }
            throw $e;
        }
    }

    /**
     * HEAD an object (cached per-request to avoid redundant round-trips).
     *
     * @return array{size:int,etag:string,lastModified:string,contentType:string}
     */
    public function headObject(string $key, bool $useCache = true): array
    {
        $this->requireObjectKey($key);
        $cacheKey = $this->applyPrefix($key);
        if ($useCache && isset($this->headCache[$cacheKey])) {
            return $this->headCache[$cacheKey];
        }
        $r = $this->send('HEAD', $key, []);
        $meta = [
            'size' => (int) ($r['headers']['content-length'] ?? 0),
            'etag' => trim($r['headers']['etag'] ?? '', '"'),
            'lastModified' => (string) ($r['headers']['last-modified'] ?? ''),
            'contentType' => (string) ($r['headers']['content-type'] ?? ''),
        ];
        $this->headCache[$cacheKey] = $meta;
        return $meta;
    }

    /**
     * Return the full object key inside the bucket (including any configured prefix).
     */
    public function getObjectKey(string $key): string
    {
        return $this->applyPrefix($key);
    }

    public function getEndpoint(): string
    {
        return $this->endpoint;
    }

    public function getBucket(): string
    {
        return $this->bucket;
    }

    public function getKeyPrefix(): string
    {
        return $this->prefix;
    }

    /**
     * Upload an object from a readable stream. Uses the multipart API
     * for large files. Returns the object's ETag (without quotes).
     */
    public function putObject(string $key, $stream, ?int $size = null, ?string $contentType = null): string
    {
        $this->requireObjectKey($key);
        $cacheKey = $this->applyPrefix($key);
        unset($this->headCache[$cacheKey]);
        $resolvedType = $contentType ?: 'application/octet-stream';
        if ($size === null) {
            $stat = fstat($stream);
            $size = ($stat !== false) ? (int) ($stat['size'] ?? 0) : 0;
        }
        if ($size >= self::MULTIPART_THRESHOLD) {
            return $this->multipartUpload($key, $stream, $resolvedType);
        }
        $r = $this->send('PUT', $key, [], [
            'contentType' => $resolvedType,
            'uploadStream' => $stream,
            'uploadSize' => $size,
        ]);
        $etag = trim($r['headers']['etag'] ?? '', '"');
        // Seed per-request HEAD cache so follow-up mimeType()/fileSize()
        // calls inside PKPFileService::add() avoid a redundant HEAD round-trip.
        $this->headCache[$cacheKey] = [
            'size' => $size,
            'etag' => $etag,
            'lastModified' => gmdate('D, d M Y H:i:s') . ' GMT',
            'contentType' => $resolvedType,
        ];
        return $etag;
    }

    /**
     * Download an object, writing the body to the given stream.
     */
    public function getObject(string $key, $targetStream): void
    {
        $this->requireObjectKey($key);
        $this->send('GET', $key, [], [
            'writeCallback' => function ($ch, string $data) use ($targetStream): int {
                $written = fwrite($targetStream, $data);
                return $written === false ? 0 : $written;
            },
            'noTimeout' => true,
        ]);
    }

    /**
     * Download an object into a seekable temp stream resource.
     *
     * @return resource
     */
    public function readObjectToStream(string $key)
    {
        // 2 MiB kept in memory, larger responses spill to a temp file
        $stream = fopen('php://temp/maxmemory:2097152', 'w+b');
        $this->getObject($key, $stream);
        rewind($stream);
        return $stream;
    }

    /**
     * Stream an object (or byte range) to the client as an HTTP response.
     * Headers must already have been sent by the caller.
     */
    public function passthroughObject(string $key, ?string $rangeHeader = null): void
    {
        $this->requireObjectKey($key);
        $options = [
            'writeCallback' => function ($ch, string $data): int {
                echo $data;
                flush();
                return strlen($data);
            },
            'noTimeout' => true,
        ];
        if ($rangeHeader !== null && $rangeHeader !== '') {
            $options['extraSignedHeaders'] = ['range' => $rangeHeader];
        }
        $this->send('GET', $key, [], $options);
    }

    /**
     * Delete an object. S3 reports success (204) even for missing keys.
     */
    public function deleteObject(string $key): void
    {
        $this->requireObjectKey($key);
        unset($this->headCache[$this->applyPrefix($key)]);
        $this->send('DELETE', $key, []);
    }

    /**
     * Batch-delete multiple objects using S3 DeleteObjects (up to 1,000 keys
     * per HTTP POST). Much faster than deleting one object at a time.
     *
     * @param array<int, string> $keys keys relative to the configured prefix
     *
     * @return int number of keys deleted
     */
    public function deleteObjects(array $keys): int
    {
        $cleanKeys = [];
        foreach ($keys as $key) {
            $k = ltrim((string) $key, '/');
            if ($k !== '') {
                $cleanKeys[] = $k;
            }
        }
        if (empty($cleanKeys)) {
            return 0;
        }

        $deleted = 0;
        foreach (array_chunk($cleanKeys, self::DELETE_BATCH_SIZE) as $chunk) {
            $xml = '<?xml version="1.0" encoding="UTF-8"?><Delete><Quiet>true</Quiet>';
            foreach ($chunk as $k) {
                $fullKey = $this->applyPrefix($k);
                unset($this->headCache[$fullKey]);
                $xml .= '<Object><Key>' . htmlspecialchars($fullKey, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</Key></Object>';
            }
            $xml .= '</Delete>';

            $r = $this->send('POST', '', ['delete' => ''], [
                'body' => $xml,
                'contentType' => 'application/xml',
                'payloadHash' => hash('sha256', $xml),
                'extraSignedHeaders' => [
                    'content-md5' => base64_encode(md5($xml, true)),
                ],
            ]);

            if (preg_match('#<Error>(.*?)</Error>#s', $r['body'], $m)) {
                $errKey = $this->xmlValue($m[1], 'Key');
                $errCode = $this->xmlValue($m[1], 'Code');
                $errMsg = $this->xmlValue($m[1], 'Message');
                throw new S3Exception(
                    "Batch delete failed for \"{$errKey}\" [{$errCode}]: {$errMsg}",
                    (int) $r['status'],
                    $errCode
                );
            }
            $deleted += count($chunk);
        }
        return $deleted;
    }

    /**
     * Server-side copy of an object within the configured bucket.
     */
    public function copyObject(string $fromKey, string $toKey): void
    {
        $this->requireObjectKey($fromKey);
        $this->requireObjectKey($toKey);
        $this->copyObjectFromRawSource($this->bucket, $this->applyPrefix($fromKey), $toKey);
    }

    /**
     * Server-side copy from any bucket + raw object key on the same S3 endpoint
     * into this client's configured bucket/prefix.
     */
    public function copyObjectFromRawSource(string $sourceBucket, string $rawSourceKey, string $toKey): void
    {
        $sourceBucket = trim($sourceBucket);
        $rawSourceKey = ltrim($rawSourceKey, '/');
        if ($sourceBucket === '' || $rawSourceKey === '') {
            throw new S3Exception(__CLASS__ . ': copy source bucket and key must not be empty.');
        }
        $this->requireObjectKey($toKey);
        unset($this->headCache[$this->applyPrefix($toKey)]);
        $source = '/' . rawurlencode($sourceBucket);
        foreach (explode('/', $rawSourceKey) as $segment) {
            $source .= '/' . rawurlencode($segment);
        }
        $this->send('PUT', $toKey, [], [
            'extraSignedHeaders' => ['x-amz-copy-source' => $source],
        ]);
    }

    /**
     * Stream object keys under a prefix as a Generator (O(1) memory across
     * arbitrarily large buckets). Each yielded item includes the object's ETag
     * (without quotes), size, and lastModified timestamp.
     *
     * @return \Generator<int, array{key:string,size:int,etag:string,lastModified:string}>
     */
    public function iterateKeys(string $prefix = '', int $maxKeys = 0): \Generator
    {
        $yielded = 0;
        $continuationToken = '';
        // The bucket-level request path stays at the bucket root; the
        // key prefix scopes the listing through the query parameter.
        // Preserve any trailing slash on $prefix so callers can scope
        // strictly to a directory boundary (e.g. "journals/1/").
        $cleanPrefix = ltrim($prefix, '/');
        if ($this->prefix === '') {
            $effectivePrefix = $cleanPrefix;
        } else {
            $effectivePrefix = $this->prefix . '/' . $cleanPrefix;
        }
        while (true) {
            $remaining = $maxKeys > 0 ? max(1, $maxKeys - $yielded) : 1000;
            $query = ['list-type' => '2', 'max-keys' => (string) min(1000, $remaining)];
            if ($effectivePrefix !== '') {
                $query['prefix'] = $effectivePrefix;
            }
            if ($continuationToken !== '') {
                $query['continuation-token'] = $continuationToken;
            }
            $r = $this->send('GET', '', $query);
            $xml = $r['body'];
            // Parse <Contents> blocks
            if (preg_match_all('#<Contents>(.*?)</Contents>#s', $xml, $blocks)) {
                foreach ($blocks[1] as $block) {
                    $key = $this->stripPrefix($this->xmlValue($block, 'Key'));
                    if ($key !== '') {
                        yield [
                            'key' => $key,
                            'size' => (int) $this->xmlValue($block, 'Size'),
                            'etag' => trim($this->xmlValue($block, 'ETag'), '"'),
                            'lastModified' => $this->xmlValue($block, 'LastModified'),
                        ];
                        $yielded++;
                        if ($maxKeys > 0 && $yielded >= $maxKeys) {
                            return;
                        }
                    }
                }
            }
            $isTruncated = strpos($xml, '<IsTruncated>true</IsTruncated>') !== false;
            $continuationToken = $this->xmlValue($xml, 'NextContinuationToken');
            if (!$isTruncated || $continuationToken === '') {
                break;
            }
        }
    }

    /**
     * List object keys under a prefix as an array.
     * For very large listings, prefer iterateKeys() to keep memory usage O(1).
     *
     * @return array<int, array{key:string,size:int,etag:string,lastModified:string}>
     *  Keys are returned relative to the configured key prefix.
     */
    public function listKeys(string $prefix = '', int $maxKeys = 0): array
    {
        return iterator_to_array($this->iterateKeys($prefix, $maxKeys), false);
    }

    /**
     * Build a presigned GET URL valid for the given number of seconds.
     *
     * @param array<string,string> $extraQuery optional signed query params
     *  (e.g. response-content-disposition, response-content-type)
     */
    public function presignedGetUrl(string $key, int $expires = 300, array $extraQuery = []): string
    {
        $this->requireObjectKey($key);
        $amzDate = gmdate('Ymd\THis\Z');
        $dateShort = substr($amzDate, 0, 8);
        $scope = $dateShort . '/' . $this->region . '/s3/aws4_request';
        $credential = $this->accessKeyId . '/' . $scope;

        $query = array_merge($extraQuery, [
            'X-Amz-Algorithm' => 'AWS4-HMAC-SHA256',
            'X-Amz-Credential' => $credential,
            'X-Amz-Date' => $amzDate,
            'X-Amz-Expires' => (string) max(1, $expires),
            'X-Amz-SignedHeaders' => 'host',
        ]);
        $canonicalQuery = $this->canonicalQueryString($query);

        $canonicalRequest = "GET\n"
            . $this->canonicalPath($key) . "\n"
            . $canonicalQuery . "\n"
            . 'host:' . $this->host() . "\n\n"
            . "host\n"
            . self::UNSIGNED_PAYLOAD;

        // string to sign carries the bare scope, not the credential
        $stringToSign = "AWS4-HMAC-SHA256\n{$amzDate}\n{$scope}\n"
            . hash('sha256', $canonicalRequest);

        $signature = hash_hmac('sha256', $stringToSign, $this->signingKey($dateShort));
        $query['X-Amz-Signature'] = $signature;

        $scheme = strtolower((string) (parse_url($this->endpoint, PHP_URL_SCHEME) ?: 'https'));
        return $scheme . '://' . $this->host() . $this->canonicalPath($key)
            . '?' . $this->canonicalQueryString($query);
    }

    //
    // Internals
    //

    private function requireObjectKey(string $key): void
    {
        if (ltrim($key, '/') === '') {
            throw new S3Exception(__CLASS__ . ': object key must not be empty.');
        }
    }

    private function applyPrefix(string $key): string
    {
        // bucket-level operations (empty key) address the bucket root and
        // never carry the prefix; listing scopes itself through the query
        $key = ltrim($key, '/');
        if ($key === '') {
            return '';
        }
        return $this->prefix === '' ? $key : $this->prefix . '/' . $key;
    }

    private function stripPrefix(string $key): string
    {
        if ($this->prefix === '' || !str_starts_with($key, $this->prefix . '/')) {
            return $key;
        }
        return substr($key, strlen($this->prefix) + 1);
    }

    private function host(): string
    {
        $host = (string) preg_replace('#^[a-z][a-z0-9+.-]*://#i', '', $this->endpoint);
        return $this->usePathStyle ? $host : $this->bucket . '.' . $host;
    }

    /**
     * URI-encoded absolute path of an object, used identically in the
     * canonical request and in the request URL. Each segment is encoded
     * per RFC 3986, slashes are preserved.
     */
    private function canonicalPath(string $key): string
    {
        $path = $this->usePathStyle ? '/' . rawurlencode($this->bucket) : '';
        foreach (explode('/', $this->applyPrefix($key)) as $segment) {
            $path .= '/' . rawurlencode($segment);
        }
        return $path;
    }

    private function canonicalQueryString(array $query): string
    {
        uksort($query, 'strcmp');
        $pairs = [];
        foreach ($query as $name => $value) {
            $pairs[] = rawurlencode((string) $name) . '=' . rawurlencode((string) $value);
        }
        return implode('&', $pairs);
    }

    /**
     * Derive the SigV4 signing key for the short date.
     *
     * @return string binary hmac
     */
    private function signingKey(string $dateShort): string
    {
        $kDate = hash_hmac('sha256', $dateShort, 'AWS4' . $this->secretAccessKey, true);
        $kRegion = hash_hmac('sha256', $this->region, $kDate, true);
        $kService = hash_hmac('sha256', 's3', $kRegion, true);
        return hash_hmac('sha256', 'aws4_request', $kService, true);
    }

    /**
     * Sign and send a request via cURL with automatic exponential backoff
     * retry on transient S3 / network errors.
     *
     * @param array $options contentType, uploadStream, uploadSize, body,
     *  extraSignedHeaders, payloadHash, writeCallback, noTimeout
     *
     * @return array{status:int,headers:array<string,string>,body:string}
     */
    private function send(string $method, string $key, array $query = [], array $options = []): array
    {
        $uploadInitialOffset = null;
        if (isset($options['uploadStream']) && is_resource($options['uploadStream'])) {
            $meta = stream_get_meta_data($options['uploadStream']);
            if (!empty($meta['seekable'])) {
                $pos = ftell($options['uploadStream']);
                $uploadInitialOffset = ($pos !== false) ? $pos : 0;
            }
        }

        $attempt = 0;
        while (true) {
            $bytesStreamed = 0;
            try {
                return $this->sendOnce($method, $key, $query, $options, $bytesStreamed);
            } catch (S3Exception $e) {
                $canRetry = $attempt < $this->maxRetries
                    && $bytesStreamed === 0
                    && $this->isRetryableError($e);

                if ($canRetry && isset($options['uploadStream'])) {
                    if ($uploadInitialOffset === null
                        || !is_resource($options['uploadStream'])
                        || fseek($options['uploadStream'], $uploadInitialOffset) !== 0) {
                        $canRetry = false;
                    }
                }

                if (!$canRetry) {
                    throw $e;
                }

                // Exponential backoff: 250ms, then 750ms
                usleep((int) (250000 * (3 ** $attempt)));
                $attempt++;
            }
        }
    }

    /**
     * Determine whether an S3Exception represents a transient error safe to retry.
     */
    private function isRetryableError(S3Exception $e): bool
    {
        $status = $e->getStatus();
        if (in_array($status, self::RETRYABLE_HTTP_STATUSES, true)) {
            return true;
        }
        if ($status === 0 && preg_match('/\(cURL (\d+)\)/', $e->getMessage(), $m)) {
            return in_array((int) $m[1], self::RETRYABLE_CURL_ERRNOS, true);
        }
        return false;
    }

    /**
     * Perform a single signed HTTP request via cURL.
     *
     * @return array{status:int,headers:array<string,string>,body:string}
     */
    private function sendOnce(string $method, string $key, array $query, array $options, int &$bytesStreamed): array
    {
        $amzDate = gmdate('Ymd\THis\Z');
        $payloadHash = $options['payloadHash']
            ?? (isset($options['uploadStream']) ? self::UNSIGNED_PAYLOAD : self::EMPTY_SHA256);

        // Headers to sign: always host/date/hash, plus content-type and
        // any caller-provided header. Sorted by lowercase name.
        $headers = [
            'host' => $this->host(),
            'x-amz-content-sha256' => $payloadHash,
            'x-amz-date' => $amzDate,
        ];
        if (!empty($options['contentType'])) {
            $headers['content-type'] = (string) $options['contentType'];
        }
        foreach ($options['extraSignedHeaders'] ?? [] as $name => $value) {
            $headers[strtolower((string) $name)] = (string) $value;
        }
        ksort($headers);

        $canonicalUri = $this->canonicalPath($key);
        $canonicalQuery = $this->canonicalQueryString($query);

        $canonicalHeaders = '';
        $headerNames = [];
        foreach ($headers as $name => $value) {
            $canonicalHeaders .= $name . ':' . trim($value) . "\n";
            $headerNames[] = $name;
        }
        $signedHeaders = implode(';', $headerNames);

        $dateShort = substr($amzDate, 0, 8);
        $scope = $dateShort . '/' . $this->region . '/s3/aws4_request';
        $credential = $this->accessKeyId . '/' . $scope;

        $canonicalRequest = $method . "\n"
            . $canonicalUri . "\n"
            . $canonicalQuery . "\n"
            . $canonicalHeaders . "\n"
            . $signedHeaders . "\n"
            . $payloadHash;

        // NB: the string to sign carries the bare scope; the access key
        // appears only in the Authorization header's Credential value.
        $stringToSign = "AWS4-HMAC-SHA256\n{$amzDate}\n{$scope}\n"
            . hash('sha256', $canonicalRequest);

        $signature = hash_hmac('sha256', $stringToSign, $this->signingKey($dateShort));
        $authorization = 'AWS4-HMAC-SHA256 Credential=' . $credential
            . ', SignedHeaders=' . $signedHeaders
            . ', Signature=' . $signature;

        // Build the request URL from the same canonical parts
        $scheme = strtolower((string) (parse_url($this->endpoint, PHP_URL_SCHEME) ?: 'https'));
        $url = $scheme . '://' . $this->host() . $canonicalUri
            . ($canonicalQuery !== '' ? '?' . $canonicalQuery : '');

        $curlHeaders = [
            'Authorization: ' . $authorization,
            'x-amz-date: ' . $amzDate,
            'x-amz-content-sha256: ' . $payloadHash,
        ];
        if (!empty($options['contentType'])) {
            $curlHeaders[] = 'Content-Type: ' . (string) $options['contentType'];
        }
        foreach ($options['extraSignedHeaders'] ?? [] as $name => $value) {
            $curlHeaders[] = $name . ': ' . $value;
        }

        $responseHeaders = [];
        $body = '';
        $headerFn = function ($ch, string $line) use (&$responseHeaders): int {
            $len = strlen($line);
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
                // 100-continue and redirects are overwritten by the
                // final status line, which is what we want.
                $responseHeaders['__status'] = (int) $m[1];
            } elseif (strpos($line, ':') !== false) {
                [$name, $value] = explode(':', $line, 2);
                $responseHeaders[strtolower(trim($name))] = trim($value);
            }
            return $len;
        };
        $writeCallback = $options['writeCallback'] ?? null;
        $bodyFn = function ($ch, string $data) use (&$body, &$responseHeaders, &$bytesStreamed, $writeCallback): int {
            $status = (int) ($responseHeaders['__status'] ?? 0);
            if ($writeCallback !== null && $status >= 200 && $status < 300) {
                $written = $writeCallback($ch, $data);
                $bytesStreamed += $written;
                return $written;
            }
            $body .= $data;
            return strlen($data);
        };

        if ($this->curlHandle === null) {
            $this->curlHandle = curl_init();
        } else {
            curl_reset($this->curlHandle);
        }
        $ch = $this->curlHandle;
        $curlopt = [
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $curlHeaders,
            CURLOPT_HEADERFUNCTION => $headerFn,
            CURLOPT_WRITEFUNCTION => $bodyFn,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => !empty($options['noTimeout']) ? 0 : max(5, $this->timeout),
            CURLOPT_SSL_VERIFYPEER => $this->verifySsl,
            CURLOPT_SSL_VERIFYHOST => $this->verifySsl ? 2 : 0,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HEADER => false,
            // NB: do not set CURLOPT_RETURNTRANSFER => false explicitly:
            // on PHP 8.4 it bypasses CURLOPT_WRITEFUNCTION and spills the
            // response body to stdout. Omitting it keeps the callbacks.
        ];
        // Restrict cURL to HTTP(S) only as defense-in-depth against SSRF protocol smuggling.
        if (defined('CURLOPT_PROTOCOLS_STR')) {
            $curlopt[CURLOPT_PROTOCOLS_STR] = 'http,https';
        } elseif (defined('CURLPROTO_HTTP') && defined('CURLPROTO_HTTPS')) {
            $curlopt[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
        }
        if ($method === 'HEAD') {
            // A HEAD response carries headers only; without this curl
            // waits for a body announced by Content-Length and fails.
            $curlopt[CURLOPT_NOBODY] = true;
        }
        if (isset($options['uploadStream'])) {
            $curlopt[CURLOPT_UPLOAD] = true;
            $curlopt[CURLOPT_INFILE] = $options['uploadStream'];
            $curlopt[CURLOPT_INFILESIZE] = (int) ($options['uploadSize'] ?? 0);
            $curlopt[CURLOPT_TIMEOUT] = 0; // large bodies must not hit the general timeout
        } elseif (isset($options['body'])) {
            $curlopt[CURLOPT_POSTFIELDS] = (string) $options['body'];
        }
        curl_setopt_array($ch, $curlopt);
        curl_exec($ch);

        $errno = curl_errno($ch);
        $error = curl_error($ch);

        if ($errno) {
            // Discard broken transport handle so next call starts fresh.
            @curl_close($this->curlHandle);
            $this->curlHandle = null;
            throw new S3Exception('Storage endpoint transport error (cURL ' . $errno . '): ' . $error);
        }

        $status = (int) ($responseHeaders['__status'] ?? 0);
        if ($status === 0) {
            throw new S3Exception('Storage endpoint returned an empty response.');
        }
        if ($status >= 400) {
            $s3Code = $this->xmlValue($body, 'Code');
            $s3Message = $this->xmlValue($body, 'Message');
            throw new S3Exception(
                'Storage endpoint error [' . ($s3Code ?: 'HTTP ' . $status) . ']: '
                    . ($s3Message !== '' ? $s3Message : substr(trim($body), 0, 200)),
                $status,
                $s3Code
            );
        }

        return ['status' => $status, 'headers' => $responseHeaders, 'body' => $body];
    }

    /**
     * Upload a large object using the S3 multipart API. Reads the source
     * stream sequentially in PART_SIZE chunks; memory use stays constant.
     */
    private function multipartUpload(string $key, $stream, ?string $contentType): string
    {
        $r = $this->send('POST', $key, ['uploads' => ''], [
            'contentType' => $contentType ?: 'application/octet-stream',
        ]);
        $uploadId = $this->xmlValue($r['body'], 'UploadId');
        if ($uploadId === '') {
            throw new S3Exception('Unable to initiate multipart upload.', (int) $r['status']);
        }

        $parts = [];
        $partNumber = 1;
        $totalSize = 0;
        $resolvedType = $contentType ?: 'application/octet-stream';
        try {
            while (!feof($stream)) {
                $chunk = $this->readChunk($stream, self::PART_SIZE);
                if ($chunk === '') {
                    break;
                }
                $totalSize += strlen($chunk);
                $r = $this->send('PUT', $key, ['partNumber' => (string) $partNumber, 'uploadId' => $uploadId], [
                    'body' => $chunk,
                    'payloadHash' => hash('sha256', $chunk),
                ]);
                $etag = trim($r['headers']['etag'] ?? '', '"');
                if ($etag === '') {
                    throw new S3Exception("Multipart upload part {$partNumber} returned no ETag.", (int) $r['status']);
                }
                $parts[] = ['PartNumber' => $partNumber, 'ETag' => $etag];
                $partNumber++;
            }

            $xml = '<CompleteMultipartUpload>';
            foreach ($parts as $part) {
                $safeEtag = htmlspecialchars((string) $part['ETag'], ENT_XML1 | ENT_QUOTES, 'UTF-8');
                $xml .= '<Part><PartNumber>' . (int) $part['PartNumber'] . '</PartNumber><ETag>' . $safeEtag . '</ETag></Part>';
            }
            $xml .= '</CompleteMultipartUpload>';

            $r = $this->send('POST', $key, ['uploadId' => $uploadId], [
                'body' => $xml,
                'contentType' => 'application/xml',
                'payloadHash' => hash('sha256', $xml),
            ]);
            $finalEtag = trim($this->xmlValue($r['body'], 'ETag'), '"');
            $this->headCache[$this->applyPrefix($key)] = [
                'size' => $totalSize,
                'etag' => $finalEtag,
                'lastModified' => gmdate('D, d M Y H:i:s') . ' GMT',
                'contentType' => $resolvedType,
            ];
            return $finalEtag;
        } catch (S3Exception $e) {
            // best-effort abort so no orphaned parts keep billing storage
            try {
                $this->send('DELETE', $key, ['uploadId' => $uploadId]);
            } catch (S3Exception $ignored) {
            }
            throw $e;
        }
    }

    /**
     * Read up to $length bytes from a stream, looping past short reads so
     * multipart upload parts never fall below S3's 5 MiB minimum size.
     */
    private function readChunk($stream, int $length): string
    {
        $buffer = '';
        while (strlen($buffer) < $length && !feof($stream)) {
            $piece = fread($stream, $length - strlen($buffer));
            if ($piece === false || $piece === '') {
                break;
            }
            $buffer .= $piece;
        }
        return $buffer;
    }

    /**
     * Extract a tag's text content from a simple S3 XML response.
     */
    private function xmlValue(string $xml, string $tag): string
    {
        if (preg_match('#<' . preg_quote($tag, '#') . '>(.*?)</' . preg_quote($tag, '#') . '>#s', $xml, $m)) {
            return html_entity_decode(trim($m[1]), ENT_QUOTES | ENT_XML1, 'UTF-8');
        }
        return '';
    }
}
