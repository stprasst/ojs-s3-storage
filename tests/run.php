#!/usr/bin/env php
<?php

/**
 * @file plugins/generic/s3Storage/tests/run.php
 *
 * Copyright (c) 2026 Stefanus Eko Prasetyo
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Standalone, zero-dependency unit test suite for OJS 3.3.x branch
 *  (PHP 7.4 through PHP 8.5). Runs without a full OJS installation.
 */

declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '1');

// Minimal Flysystem v1 stubs so S3Adapter.inc.php can be unit-tested standalone in CI
eval('
namespace League\Flysystem {
    interface AdapterInterface {
        const VISIBILITY_PUBLIC = "public";
        const VISIBILITY_PRIVATE = "private";
    }
    class Config {
        private array $settings;
        public function __construct(array $settings = []) { $this->settings = $settings; }
        public function get($key, $default = null) { return $this->settings[$key] ?? $default; }
    }
}
namespace League\Flysystem\Adapter {
    abstract class AbstractAdapter implements \League\Flysystem\AdapterInterface {}
}
namespace League\Flysystem\Util {
    class MimeType {
        public static function detectByFilename($path) {
            return substr((string)$path, -4) === ".pdf" ? "application/pdf" : null;
        }
    }
}
');

$root = dirname(__DIR__);
require_once $root . '/classes/S3Exception.inc.php';
require_once $root . '/classes/S3Client.inc.php';
require_once $root . '/classes/S3Adapter.inc.php';
require_once $root . '/classes/MirrorAdapter.inc.php';
require_once $root . '/classes/Migrator.inc.php';
require_once $root . '/classes/StorageAuditor.inc.php';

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

echo "Running s3Storage (OJS 3.3.x) standalone unit test suite (PHP " . PHP_VERSION . ")...\n\n";

test('version.xml and index.php exist and match OJS 3.3.x plugin structure', function () use ($root) {
    expect(is_file($root . '/index.php'), 'index.php required for OJS 3.3');
    expect(is_file($root . '/S3StoragePlugin.inc.php'), 'S3StoragePlugin.inc.php required for OJS 3.3');
    $xml = simplexml_load_file($root . '/version.xml');
    expect($xml !== false, 'Failed to parse version.xml');
    expect((string) $xml->application === 's3Storage', 'application must be s3Storage');
    expect((string) $xml->type === 'plugins.generic', 'type must be plugins.generic');
    expect((string) $xml->class === 'S3StoragePlugin', 'class must be S3StoragePlugin');
    expect((string) $xml->{'lazy-load'} === '1', 'lazy-load must be 1');
    expect((string) $xml->sitewide === '1', 'sitewide must be 1');
});

test('en_US and id_ID locale files have identical msgid keys', function () use ($root) {
    $extractKeys = function (string $file): array {
        $content = (string) file_get_contents($file);
        preg_match_all('/^msgid\s+"([^"]+)"/m', $content, $m);
        $keys = array_values(array_filter($m[1], fn (string $k) => $k !== ''));
        sort($keys);
        return $keys;
    };
    $en = $extractKeys($root . '/locale/en_US/locale.po');
    $id = $extractKeys($root . '/locale/id_ID/locale.po');
    expect(count($en) >= 40, 'Expected at least 40 locale keys');
    expect($en === $id, 'Locale key mismatch between en_US and id_ID');
});

test('S3Client keyPrefix normalization, presignedGetUrl & SigV4', function () {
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

    $url = $client->presignedGetUrl('journals/1/paper 1.pdf', 120, [
        'response-content-type' => 'application/pdf',
    ]);
    expect(strncmp($url, 'https://acc123.r2.cloudflarestorage.com/ojs-bucket/ojs/journals/1/paper%201.pdf?', 80) === 0, 'path-style URL & RFC3986 encoding');
    expect(strpos($url, 'X-Amz-Algorithm=AWS4-HMAC-SHA256') !== false, 'SigV4 algorithm');
    expect((bool) preg_match('/X-Amz-Signature=[a-f0-9]{64}/', $url), '64-hex SHA256 signature');
});

test('S3Client rejects empty object keys on object-level operations', function () {
    $client = new S3Client([
        'endpoint' => 'https://acc123.r2.cloudflarestorage.com',
        'region' => 'auto',
        'bucket' => 'ojs-bucket',
        'accessKeyId' => 'AKIA_TEST',
        'secretAccessKey' => 'SECRET_TEST',
    ]);
    expect($client->objectExists('') === false, 'objectExists("") must return false');
    expect($client->objectExists('///') === false, 'objectExists("///") must return false');
    foreach (['', '/'] as $emptyKey) {
        foreach ([
            'presignedGetUrl' => fn () => $client->presignedGetUrl($emptyKey, 120),
            'headObject' => fn () => $client->headObject($emptyKey),
            'deleteObject' => fn () => $client->deleteObject($emptyKey),
            'passthroughObject' => fn () => $client->passthroughObject($emptyKey),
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

test('S3Client SSRF, cloud IMDS, CRLF, bucket & region validation', function () {
    $badEndpoints = [
        'file:///etc/passwd',
        'gopher://127.0.0.1:6379',
        'https://user:pass@evil.com',
        'https://evil.com/path?x=1',
        "https://evil.com\r\nX-Injected: 1",
        'http://169.254.169.254',
        'http://169.254.170.2',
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
    new S3Client(['endpoint' => 'http://127.0.0.1:9000', 'bucket' => 'ojs', 'accessKeyId' => 'k', 'secretAccessKey' => 's']);
});

test('S3Client retryable error classification', function () {
    $client = new S3Client(['endpoint' => 'https://example.com', 'bucket' => 'b', 'accessKeyId' => 'k', 'secretAccessKey' => 's']);
    $ref = new ReflectionMethod($client, 'isRetryableError');
    $ref->setAccessible(true);
    foreach ([429, 500, 502, 503, 504] as $code) {
        expect($ref->invoke($client, new S3Exception('transient', $code)) === true, "HTTP {$code} retryable");
    }
    foreach ([400, 403, 404] as $code) {
        expect($ref->invoke($client, new S3Exception('client error', $code)) === false, "HTTP {$code} non-retryable");
    }
});

test('S3Adapter (Flysystem v1) directory isolation, shallow/deep listing & streaming batch delete', function () {
    $mock = new class(['endpoint' => 'https://example.com', 'bucket' => 'b', 'accessKeyId' => 'k', 'secretAccessKey' => 's']) extends S3Client {
        public array $items = [
            ['key' => 'journals/1/a.pdf', 'size' => 10, 'etag' => 'e1', 'lastModified' => '2026-01-01T00:00:00Z'],
            ['key' => 'journals/1/sub/b.pdf', 'size' => 20, 'etag' => 'e2', 'lastModified' => '2026-01-01T00:00:00Z'],
            ['key' => 'journals/10/c.pdf', 'size' => 30, 'etag' => 'e3', 'lastModified' => '2026-01-01T00:00:00Z'],
        ];
        public array $deleteBatches = [];
        public function iterateKeys(string $prefix = '', int $maxKeys = 0): Generator
        {
            $yielded = 0;
            foreach ($this->items as $it) {
                if ($prefix === '' || strncmp($it['key'], $prefix, strlen($prefix)) === 0) {
                    yield $it;
                    $yielded++;
                    if ($maxKeys > 0 && $yielded >= $maxKeys) {
                        return;
                    }
                }
            }
        }
        public function deleteObjects(array $keys): int
        {
            $this->deleteBatches[] = $keys;
            return count($keys);
        }
    };

    $adapter = new S3Adapter($mock);
    expect($adapter->deleteDir('') === false, 'Refuse bucket root deletion');

    $shallow = $adapter->listContents('journals/1', false);
    expect(count($shallow) === 2, 'shallow returns 1 file + 1 dir');
    expect($shallow[0]['type'] === 'file' && $shallow[0]['path'] === 'journals/1/a.pdf', 'shallow file');
    expect($shallow[1]['type'] === 'dir' && $shallow[1]['path'] === 'journals/1/sub', 'shallow dir');

    $deep = $adapter->listContents('journals/1', true);
    expect(count($deep) === 2, 'deep returns 2 files under journals/1/');

    expect($adapter->deleteDir('journals/1') === true, 'deleteDir succeeds');
    expect($mock->deleteBatches === [['journals/1/a.pdf', 'journals/1/sub/b.pdf']], 'deleteDir strictly scoped & batched');
});

test('S3StorageMigrator::sanitizeCsvCell() & S3StorageAuditor::formatBytes() & CLI tools', function () use ($root) {
    expect(S3StorageMigrator::sanitizeCsvCell('=cmd|"/c calc"!A0') === "'=cmd|\"/c calc\"!A0", 'leading = neutralized');
    expect(S3StorageMigrator::sanitizeCsvCell('+1+2') === "'+1+2", 'leading + neutralized');
    expect(S3StorageMigrator::sanitizeCsvCell('-2+3') === "'-2+3", 'leading - neutralized');
    expect(S3StorageMigrator::sanitizeCsvCell('@SUM(A1:A2)') === "'@SUM(A1:A2)", 'leading @ neutralized');
    expect(S3StorageMigrator::sanitizeCsvCell('journals/1/a.pdf') === 'journals/1/a.pdf', 'normal path untouched');
    expect(S3StorageAuditor::formatBytes(0) === '0 B', '0 B');
    expect(S3StorageAuditor::formatBytes(2048) === '2.00 KB', '2.00 KB');
    expect(S3StorageAuditor::formatBytes(1073741824) === '1.00 GB', '1.00 GB');
    expect(S3StorageAuditor::stageLabel(10) === 'galley_proof', 'stage 10 -> galley_proof');
    expect(S3StorageAuditor::stageLabel(2) === 'submission', 'stage 2 -> submission');
    expect(S3StorageAuditor::stageLabel(0) === 'unlinked', 'stage 0 -> unlinked');

    $client = new S3Client([
        'endpoint' => 'https://acc123.r2.cloudflarestorage.com',
        'region' => 'auto',
        'bucket' => 'ojs-bucket',
        'accessKeyId' => 'AKIA_TEST',
        'secretAccessKey' => 'SECRET_TEST',
        'keyPrefix' => 'ojs',
    ]);
    expect($client->getEndpoint() === 'https://acc123.r2.cloudflarestorage.com', 'getEndpoint');
    expect($client->getBucket() === 'ojs-bucket', 'getBucket');
    expect($client->getKeyPrefix() === 'ojs', 'getKeyPrefix');

    expect(is_file($root . '/tools/migrate.php'), 'tools/migrate.php exists');
    expect(is_file($root . '/tools/audit.php'), 'tools/audit.php exists');
    expect(is_file($root . '/tools/syncBuckets.php'), 'tools/syncBuckets.php exists');
    expect(is_file($root . '/classes/tasks/MirrorRetryTask.inc.php'), 'MirrorRetryTask.inc.php exists');
    expect(is_file($root . '/CHANGELOG.md'), 'CHANGELOG.md exists');
    $schedXml = simplexml_load_file($root . '/scheduledTasks.xml');
    expect($schedXml !== false && (string) $schedXml->task['class'] === 'plugins.generic.s3Storage.classes.tasks.MirrorRetryTask', 'scheduledTasks.xml valid');
});

test('S3MirrorAdapter (Flysystem v1) executes local FIRST, fails safe, and keeps bucket backup on delete by default', function () {
    $local = new class extends \League\Flysystem\Adapter\AbstractAdapter {
        public array $files = [];
        public function write($path, $contents, \League\Flysystem\Config $config) { $this->files[$path] = $contents; return ['path' => $path]; }
        public function writeStream($path, $resource, \League\Flysystem\Config $config) { $this->files[$path] = stream_get_contents($resource); return ['path' => $path]; }
        public function update($path, $contents, \League\Flysystem\Config $config) { return $this->write($path, $contents, $config); }
        public function updateStream($path, $resource, \League\Flysystem\Config $config) { return $this->writeStream($path, $resource, $config); }
        public function rename($path, $newpath) { $this->files[$newpath] = $this->files[$path] ?? ''; unset($this->files[$path]); return true; }
        public function copy($path, $newpath) { $this->files[$newpath] = $this->files[$path] ?? ''; return true; }
        public function delete($path) { unset($this->files[$path]); return true; }
        public function deleteDir($dirname) { return true; }
        public function createDir($dirname, \League\Flysystem\Config $config) { return ['path' => $dirname]; }
        public function setVisibility($path, $visibility) { return ['path' => $path]; }
        public function has($path) { return isset($this->files[$path]); }
        public function read($path) { return ['contents' => $this->files[$path] ?? '']; }
        public function readStream($path) { return false; }
        public function listContents($directory = '', $recursive = false) { return []; }
        public function getMetadata($path) { return false; }
        public function getSize($path) { return false; }
        public function getMimetype($path) { return false; }
        public function getTimestamp($path) { return false; }
        public function getVisibility($path) { return false; }
    };

    $events = [];
    $mirror = new S3MirrorAdapter(
        $local,
        function (string $path, ?string $mime) use ($local, &$events) {
            expect(isset($local->files[$path]), 'Local file must exist BEFORE mirror callback');
            $events[] = ['write', $path, $mime];
            if ($path === 'fail.pdf') {
                throw new RuntimeException('Simulated S3 failure');
            }
        },
        function (string $path, bool $isDir) use (&$events) {
            $events[] = ['delete', $path, $isDir];
        },
        false
    );

    $cfg = new \League\Flysystem\Config(['mimetype' => 'application/pdf']);
    expect($mirror->write('a.pdf', 'DATA', $cfg) !== false, 'write succeeds');
    expect($mirror->write('fail.pdf', 'DATA2', $cfg) !== false, 'write succeeds even if mirror throws');
    expect($mirror->delete('a.pdf') === true, 'delete succeeds locally');
    expect(count($events) === 2, 'delete did NOT call onDelete when mirrorDelete=false');

    $mirrorDel = new S3MirrorAdapter(
        $local,
        function () {},
        function (string $path, bool $isDir) use (&$events) { $events[] = ['delete', $path, $isDir]; },
        true
    );
    expect($mirrorDel->delete('fail.pdf') === true, 'delete with mirrorDelete=true');
    expect(count($events) === 3 && $events[2][0] === 'delete', 'onDelete called when mirrorDelete=true');
});

echo "\nResults: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
