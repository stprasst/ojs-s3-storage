#!/usr/bin/env php
<?php

/**
 * @file plugins/generic/s3Storage/tests/run.php
 *
 * Copyright (c) 2026 Stefanus Eko Prasetyo
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Standalone, zero-dependency unit test suite runnable in CI (PHP 8.0–8.4)
 *  without a full OJS installation.
 */

declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '1');

$root = dirname(__DIR__);
require_once $root . '/classes/S3Exception.php';
require_once $root . '/classes/S3Client.php';
require_once $root . '/classes/Migrator.php';
require_once $root . '/classes/StorageAuditor.php';

use APP\plugins\generic\s3Storage\classes\Migrator;
use APP\plugins\generic\s3Storage\classes\S3Client;
use APP\plugins\generic\s3Storage\classes\S3Exception;
use APP\plugins\generic\s3Storage\classes\StorageAuditor;

$passed = 0;
$failed = 0;

function test(string $name, callable $fn): void
{
    global $passed, $failed;
    try {
        $fn();
        $passed++;
        echo "  [PASS] {$name}\n";
    } catch (Throwable $e) {
        $failed++;
        echo "  [FAIL] {$name}: {$e->getMessage()}\n";
    }
}

function expect(bool $cond, string $msg): void
{
    if (!$cond) {
        throw new RuntimeException($msg);
    }
}

echo "Running s3Storage standalone unit test suite (PHP " . PHP_VERSION . ")...\n\n";

test('version.xml is valid XML with required OJS fields', function () use ($root) {
    $xml = simplexml_load_file($root . '/version.xml');
    expect($xml !== false, 'Failed to parse version.xml');
    expect((string) $xml->application === 's3Storage', 'application must be s3Storage');
    expect((string) $xml->type === 'plugins.generic', 'type must be plugins.generic');
    expect((string) $xml->class === 'S3StoragePlugin', 'class must be S3StoragePlugin');
    expect((string) $xml->{'lazy-load'} === '1', 'lazy-load must be 1');
    expect((string) $xml->sitewide === '1', 'sitewide must be 1');
    expect((bool) preg_match('/^\d+\.\d+\.\d+\.\d+$/', (string) $xml->release), 'release must be 4-part version');
});

test('en and id locale files have identical msgid keys', function () use ($root) {
    $extractKeys = function (string $file): array {
        $content = (string) file_get_contents($file);
        preg_match_all('/^msgid\s+"([^"]+)"/m', $content, $m);
        $keys = array_values(array_filter($m[1], fn (string $k) => $k !== ''));
        sort($keys);
        return $keys;
    };
    $en = $extractKeys($root . '/locale/en/locale.po');
    $id = $extractKeys($root . '/locale/id/locale.po');
    expect(count($en) >= 40, 'Expected at least 40 locale keys');
    expect($en === $id, 'Locale key mismatch between en and id');
});

test('S3Client keyPrefix normalization and getObjectKey()', function () {
    $client = new S3Client([
        'endpoint' => 'https://acc123.r2.cloudflarestorage.com/',
        'region' => 'auto',
        'bucket' => 'ojs-bucket',
        'accessKeyId' => 'AKIA_TEST',
        'secretAccessKey' => 'SECRET_TEST',
        'usePathStyle' => true,
        'keyPrefix' => ' /ojs/ ',
    ]);
    expect($client->getObjectKey('journals/1/a.pdf') === 'ojs/journals/1/a.pdf', 'prefix prepended');
    expect($client->getObjectKey('/journals/1/a.pdf') === 'ojs/journals/1/a.pdf', 'leading slash stripped');
    expect($client->getObjectKey('') === '', 'empty key stays empty');
});

test('S3Client presignedGetUrl() signs extraQuery and respects path-style/virtual-hosted', function () {
    $pathClient = new S3Client([
        'endpoint' => 'https://acc123.r2.cloudflarestorage.com',
        'region' => 'auto',
        'bucket' => 'my-bucket',
        'accessKeyId' => 'AKIA_TEST',
        'secretAccessKey' => 'SECRET_TEST',
        'usePathStyle' => true,
        'keyPrefix' => 'ojs',
    ]);
    $url = $pathClient->presignedGetUrl('journals/1/paper 1.pdf', 120, [
        'response-content-disposition' => 'inline; filename="paper.pdf"',
        'response-content-type' => 'application/pdf',
    ]);
    expect(str_starts_with($url, 'https://acc123.r2.cloudflarestorage.com/my-bucket/ojs/journals/1/paper%201.pdf?'), 'path-style URL & RFC3986 encoding');
    expect(str_contains($url, 'X-Amz-Algorithm=AWS4-HMAC-SHA256'), 'SigV4 algorithm');
    expect(str_contains($url, 'X-Amz-Expires=120'), 'expiry');
    expect(str_contains($url, 'response-content-type=application%2Fpdf'), 'signed response-content-type');
    expect((bool) preg_match('/X-Amz-Signature=[a-f0-9]{64}/', $url), '64-hex SHA256 signature');

    $vhClient = new S3Client([
        'endpoint' => 'https://s3.ap-southeast-1.amazonaws.com',
        'region' => 'ap-southeast-1',
        'bucket' => 'my-bucket',
        'accessKeyId' => 'AKIA_TEST',
        'secretAccessKey' => 'SECRET_TEST',
        'usePathStyle' => false,
    ]);
    $vhUrl = $vhClient->presignedGetUrl('journals/1/a.pdf', 60);
    expect(str_starts_with($vhUrl, 'https://my-bucket.s3.ap-southeast-1.amazonaws.com/journals/1/a.pdf?'), 'virtual-hosted URL');
});

test('S3Client SSRF, cloud IMDS, CRLF, bucket & region validation', function () {
    $badEndpoints = [
        'file:///etc/passwd',
        'gopher://127.0.0.1:6379',
        'https://user:pass@evil.com',
        'https://evil.com/path?x=1',
        "https://evil.com\r\nX-Injected: 1",
        'http://169.254.169.254',
        'http://169.254.170.2',
        'http://169.254.12.34',
        'http://100.100.100.200',
        'http://metadata.google.internal',
        'http://[fd00:ec2::254]',
        'http://[::ffff:169.254.169.254]',
    ];
    foreach ($badEndpoints as $ep) {
        $threw = false;
        try {
            new S3Client(['endpoint' => $ep, 'bucket' => 'ok', 'accessKeyId' => 'k', 'secretAccessKey' => 's']);
        } catch (S3Exception $e) {
            $threw = true;
        }
        expect($threw, "Bad endpoint should be rejected: {$ep}");
    }

    // Valid endpoints including self-hosted MinIO on localhost/LAN
    new S3Client(['endpoint' => 'http://127.0.0.1:9000', 'bucket' => 'ojs', 'accessKeyId' => 'k', 'secretAccessKey' => 's']);
    new S3Client(['endpoint' => 'http://192.168.1.10:9000', 'bucket' => 'ojs', 'accessKeyId' => 'k', 'secretAccessKey' => 's']);

    // Invalid bucket & region
    $badBucket = false;
    try {
        new S3Client(['endpoint' => 'https://s3.amazonaws.com', 'bucket' => '../bad', 'accessKeyId' => 'k', 'secretAccessKey' => 's']);
    } catch (S3Exception $e) {
        $badBucket = true;
    }
    expect($badBucket, 'Traversal bucket rejected');

    $badRegion = false;
    try {
        new S3Client(['endpoint' => 'https://s3.amazonaws.com', 'bucket' => 'ok', 'region' => 'us east 1', 'accessKeyId' => 'k', 'secretAccessKey' => 's']);
    } catch (S3Exception $e) {
        $badRegion = true;
    }
    expect($badRegion, 'Invalid region rejected');
});

test('S3Client retryable error classification', function () {
    $client = new S3Client(['endpoint' => 'https://example.com', 'bucket' => 'b', 'accessKeyId' => 'k', 'secretAccessKey' => 's']);
    $ref = new ReflectionMethod($client, 'isRetryableError');
    $ref->setAccessible(true);

    foreach ([429, 500, 502, 503, 504] as $code) {
        expect($ref->invoke($client, new S3Exception('transient', $code)) === true, "HTTP {$code} must be retryable");
    }
    expect($ref->invoke($client, new S3Exception('transport (cURL 28): timeout', 0)) === true, 'cURL 28 retryable');
    foreach ([400, 401, 403, 404, 409] as $code) {
        expect($ref->invoke($client, new S3Exception('client error', $code)) === false, "HTTP {$code} must NOT be retryable");
    }
});

test('S3Client iterateKeys() streams pages as a Generator and extracts ETag', function () {
    $client = new class([
        'endpoint' => 'https://example.com',
        'bucket' => 'b',
        'accessKeyId' => 'k',
        'secretAccessKey' => 's',
        'keyPrefix' => 'ojs',
    ]) extends S3Client {
        public int $pageCalls = 0;
        protected function mockPages(): array
        {
            return [
                '<ListBucketResult><IsTruncated>true</IsTruncated><NextContinuationToken>tok2</NextContinuationToken>'
                    . '<Contents><Key>ojs/journals/1/a.pdf</Key><Size>111</Size><ETag>&quot;d41d8cd98f00b204e9800998ecf8427e&quot;</ETag><LastModified>2026-01-01T00:00:00Z</LastModified></Contents>'
                    . '</ListBucketResult>',
                '<ListBucketResult><IsTruncated>false</IsTruncated>'
                    . '<Contents><Key>ojs/journals/1/b.pdf</Key><Size>222</Size><ETag>"098f6bcd4621d373cade4e832627b4f6"</ETag><LastModified>2026-01-02T00:00:00Z</LastModified></Contents>'
                    . '</ListBucketResult>',
            ];
        }
        public function iterateKeys(string $prefix = '', int $maxKeys = 0): \Generator
        {
            $pages = $this->mockPages();
            $refStrip = new ReflectionMethod(S3Client::class, 'stripPrefix');
            $refStrip->setAccessible(true);
            $refXml = new ReflectionMethod(S3Client::class, 'xmlValue');
            $refXml->setAccessible(true);
            $yielded = 0;
            foreach ($pages as $xml) {
                $this->pageCalls++;
                if (preg_match_all('#<Contents>(.*?)</Contents>#s', $xml, $blocks)) {
                    foreach ($blocks[1] as $block) {
                        $key = $refStrip->invoke($this, $refXml->invoke($this, $block, 'Key'));
                        yield [
                            'key' => $key,
                            'size' => (int) $refXml->invoke($this, $block, 'Size'),
                            'etag' => trim($refXml->invoke($this, $block, 'ETag'), '"'),
                            'lastModified' => $refXml->invoke($this, $block, 'LastModified'),
                        ];
                        $yielded++;
                        if ($maxKeys > 0 && $yielded >= $maxKeys) {
                            return;
                        }
                    }
                }
            }
        }
    };

    // Calling iterateKeys with maxKeys=1 stops after page 1 (lazy generator!)
    $first = $client->listKeys('', 1);
    expect(count($first) === 1, 'maxKeys=1 yields 1 item');
    expect($client->pageCalls === 1, 'lazy generator fetched only 1 page');
    expect($first[0]['key'] === 'journals/1/a.pdf', 'prefix stripped');
    expect($first[0]['etag'] === 'd41d8cd98f00b204e9800998ecf8427e', 'ETag decoded & unquoted');

    // Full iteration streams both pages
    $client->pageCalls = 0;
    $all = $client->listKeys('');
    expect(count($all) === 2 && $client->pageCalls === 2, 'full iteration fetched both pages');
    expect($all[1]['key'] === 'journals/1/b.pdf', 'page 2 key');
    expect($all[1]['etag'] === '098f6bcd4621d373cade4e832627b4f6', 'page 2 ETag extracted');
});

test('S3Client rejects empty object keys on object-level operations & copy source validation', function () {
    $client = new S3Client([
        'endpoint' => 'https://acc123.r2.cloudflarestorage.com',
        'region' => 'auto',
        'bucket' => 'ojs-bucket',
        'accessKeyId' => 'AKIA_TEST',
        'secretAccessKey' => 'SECRET_TEST',
        'keyPrefix' => 'ojs',
    ]);
    expect($client->getEndpoint() === 'https://acc123.r2.cloudflarestorage.com', 'getEndpoint()');
    expect($client->getBucket() === 'ojs-bucket', 'getBucket()');
    expect($client->getKeyPrefix() === 'ojs', 'getKeyPrefix()');
    expect($client->objectExists('') === false, 'objectExists("") returns false');
    expect($client->objectExists('///') === false, 'objectExists("///") returns false');

    foreach (['', '/'] as $emptyKey) {
        foreach ([
            'presignedGetUrl' => fn () => $client->presignedGetUrl($emptyKey, 120),
            'headObject' => fn () => $client->headObject($emptyKey),
            'deleteObject' => fn () => $client->deleteObject($emptyKey),
            'passthroughObject' => fn () => $client->passthroughObject($emptyKey),
            'copyObjectFromRawSource' => fn () => $client->copyObjectFromRawSource('src', $emptyKey, 'dst.pdf'),
        ] as $method => $call) {
            $threw = false;
            try {
                $call();
            } catch (S3Exception $e) {
                $threw = true;
            }
            expect($threw, "{$method}('{$emptyKey}') must throw S3Exception");
        }
    }
});

test('Migrator::sanitizeCsvCell() neutralizes OWASP CSV formula injection', function () {
    expect(Migrator::sanitizeCsvCell('=cmd|"/c calc"!A0') === "'=cmd|\"/c calc\"!A0", 'leading = neutralized');
    expect(Migrator::sanitizeCsvCell('+1+2') === "'+1+2", 'leading + neutralized');
    expect(Migrator::sanitizeCsvCell('-2+3') === "'-2+3", 'leading - neutralized');
    expect(Migrator::sanitizeCsvCell('@SUM(A1:A2)') === "'@SUM(A1:A2)", 'leading @ neutralized');
    expect(Migrator::sanitizeCsvCell("\tformula") === "'\tformula", 'leading tab neutralized');
    expect(Migrator::sanitizeCsvCell('journals/1/articles/5/paper.pdf') === 'journals/1/articles/5/paper.pdf', 'normal path untouched');
});

test('StorageAuditor::formatBytes() and CLI tools exist', function () use ($root) {
    expect(StorageAuditor::formatBytes(0) === '0 B', '0 B');
    expect(StorageAuditor::formatBytes(512) === '512 B', '512 B');
    expect(StorageAuditor::formatBytes(2048) === '2.00 KB', '2.00 KB');
    expect(StorageAuditor::formatBytes(1048576) === '1.00 MB', '1.00 MB');
    expect(StorageAuditor::formatBytes(1073741824) === '1.00 GB', '1.00 GB');
    expect(StorageAuditor::stageLabel(10) === 'galley_proof', 'stage 10 -> galley_proof');
    expect(StorageAuditor::stageLabel(2) === 'submission', 'stage 2 -> submission');
    expect(StorageAuditor::stageLabel(0) === 'unlinked', 'stage 0 -> unlinked');
    expect(is_file($root . '/tools/migrate.php'), 'tools/migrate.php exists');
    expect(is_file($root . '/tools/audit.php'), 'tools/audit.php exists');
    expect(is_file($root . '/tools/syncBuckets.php'), 'tools/syncBuckets.php exists');
    expect(is_file($root . '/classes/MirrorAdapter.php'), 'classes/MirrorAdapter.php exists');
    expect(is_file($root . '/classes/tasks/MirrorRetryTask.php'), 'classes/tasks/MirrorRetryTask.php exists');
    expect(is_file($root . '/CHANGELOG.md'), 'CHANGELOG.md exists');
    expect(!is_file($root . '/scheduledTasks.xml'), 'scheduledTasks.xml must not exist on OJS 3.5');
    $pluginSrc = (string) file_get_contents($root . '/S3StoragePlugin.php');
    expect(str_contains($pluginSrc, 'implements HasTaskScheduler'), 'OJS 3.5 plugin implements HasTaskScheduler');
    expect(str_contains($pluginSrc, 'Notification::NOTIFICATION_TYPE_SUCCESS'), 'OJS 3.5 uses PKP\\notification\\Notification');
    expect(!str_contains($pluginSrc, 'PKPNotification'), 'OJS 3.5 must not reference removed PKPNotification');
});

test('S3Client honors configurable timeout and maxRetries bounds', function () {
    $client = new S3Client([
        'endpoint' => 'https://acc123.r2.cloudflarestorage.com',
        'bucket' => 'ojs-bucket',
        'accessKeyId' => 'AKIA_TEST',
        'secretAccessKey' => 'SECRET_TEST',
        'timeout' => 15,
        'maxRetries' => 4,
    ]);
    $refTimeout = new ReflectionProperty(S3Client::class, 'timeout');
    $refTimeout->setAccessible(true);
    $refRetries = new ReflectionProperty(S3Client::class, 'maxRetries');
    $refRetries->setAccessible(true);
    expect($refTimeout->getValue($client) === 15, 'timeout applied');
    expect($refRetries->getValue($client) === 4, 'maxRetries applied');

    $clamped = new S3Client([
        'endpoint' => 'https://acc123.r2.cloudflarestorage.com',
        'bucket' => 'ojs-bucket',
        'accessKeyId' => 'AKIA_TEST',
        'secretAccessKey' => 'SECRET_TEST',
        'maxRetries' => 99,
    ]);
    expect($refRetries->getValue($clamped) === 5, 'maxRetries clamped to 5');
});

echo "\nResults: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
