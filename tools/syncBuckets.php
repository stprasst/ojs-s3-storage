#!/usr/bin/env php
<?php

/**
 * @file plugins/generic/s3Storage/tools/syncBuckets.php
 *
 * Copyright (c) 2026 Stefanus Eko Prasetyo
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief CLI bucket-to-bucket / prefix-to-prefix S3 migration tool for OJS 3.4+.
 *  - Uses zero-bandwidth server-side CopyObject when source and destination share
 *    the same S3 endpoint (e.g. changing keyPrefix or moving buckets in the same account).
 *  - Streams objects via php://temp (O(1) RAM) when migrating across different
 *    S3 providers (e.g. Wasabi/MinIO/AWS S3 -> Cloudflare R2).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This script must be run from the command line.\n");
}

$ojsRoot = dirname(__DIR__, 4);
if (!is_file($ojsRoot . '/lib/pkp/includes/bootstrap.php')) {
    fwrite(STDERR, "Error: Could not locate OJS root from " . __DIR__ . "\n");
    exit(1);
}

$opts = getopt('', [
    'source::',
    'dest::',
    'src-endpoint::',
    'src-bucket::',
    'src-region::',
    'src-key::',
    'src-secret::',
    'src-prefix::',
    'src-path-style::',
    'src-no-verify-ssl',
    'dst-endpoint::',
    'dst-bucket::',
    'dst-region::',
    'dst-key::',
    'dst-secret::',
    'dst-prefix::',
    'dst-path-style::',
    'dst-no-verify-ssl',
    'prefix::',
    'db-only',
    'verify-only',
    'dry-run',
    'help',
]);

if (isset($opts['help'])) {
    echo <<<'HELP'
OJS S3 Object Storage — Bucket-to-Bucket S3 Migration CLI

Usage:
  php plugins/generic/s3Storage/tools/syncBuckets.php --source=current \
    --dst-endpoint=https://<ACCOUNT_ID>.r2.cloudflarestorage.com \
    --dst-bucket=new-bucket --dst-region=auto --dst-key=AKIA...

  Tip: Pass secrets via environment variables S3_SRC_SECRET / S3_DST_SECRET
       to keep them out of shell history and process listings.

Options:
  --source=current       Use the currently configured OJS s3Storage bucket as source
  --dest=current         Use the currently configured OJS s3Storage bucket as destination

  Source overrides (when not using --source=current):
    --src-endpoint=URL   Source S3 endpoint
    --src-bucket=NAME    Source bucket name
    --src-region=REG     Source region (default: auto)
    --src-key=KEY        Source Access Key ID (or env S3_SRC_KEY)
    --src-secret=SECRET  Source Secret Access Key (or env S3_SRC_SECRET)
    --src-prefix=PREF    Optional source key prefix
    --src-path-style=0|1 Path-style addressing (default: 1)
    --src-no-verify-ssl  Disable TLS verification for source (local MinIO only)

  Destination overrides (when not using --dest=current):
    --dst-endpoint=URL   Destination S3 endpoint
    --dst-bucket=NAME    Destination bucket name
    --dst-region=REG     Destination region (default: auto)
    --dst-key=KEY        Destination Access Key ID (or env S3_DST_KEY)
    --dst-secret=SECRET  Destination Secret Access Key (or env S3_DST_SECRET)
    --dst-prefix=PREF    Optional destination key prefix
    --dst-path-style=0|1 Path-style addressing (default: 1)
    --dst-no-verify-ssl  Disable TLS verification for destination (local MinIO only)

  Sync behavior:
    --prefix=SUBPATH     Only sync keys under this relative subpath (e.g. journals/1/)
    --db-only            Only sync keys referenced by OJS's `files` table
    --verify-only        Only check whether destination matches source (no writes)
    --dry-run            Preview what would be copied without modifying destination
    --help               Show this help message

HELP;
    exit(0);
}

chdir($ojsRoot);
define('INDEX_FILE_LOCATION', $ojsRoot . '/index.php');
require_once $ojsRoot . '/lib/pkp/includes/bootstrap.php';

use APP\plugins\generic\s3Storage\classes\S3Client;
use APP\plugins\generic\s3Storage\classes\S3Exception;
use APP\plugins\generic\s3Storage\classes\StorageAuditor;
use APP\plugins\generic\s3Storage\S3StoragePlugin;
use Illuminate\Support\Facades\DB;

$plugin = new S3StoragePlugin();

$buildSide = function (string $side, string $prefixOpt, string $envPrefix) use ($opts, $plugin): S3Client {
    $useCurrent = (($opts[$side] ?? '') === 'current');
    $base = $useCurrent ? $plugin->loadSettings() : [];

    $cfg = [
        'endpoint' => (string) ($opts["{$prefixOpt}-endpoint"] ?? ($base['endpoint'] ?? '')),
        'region' => (string) ($opts["{$prefixOpt}-region"] ?? ($base['region'] ?? 'auto')),
        'bucket' => (string) ($opts["{$prefixOpt}-bucket"] ?? ($base['bucket'] ?? '')),
        'accessKeyId' => (string) ($opts["{$prefixOpt}-key"] ?? getenv("{$envPrefix}_KEY") ?: ($base['accessKeyId'] ?? '')),
        'secretAccessKey' => (string) ($opts["{$prefixOpt}-secret"] ?? getenv("{$envPrefix}_SECRET") ?: ($base['secretAccessKey'] ?? '')),
        'keyPrefix' => (string) ($opts["{$prefixOpt}-prefix"] ?? ($base['keyPrefix'] ?? '')),
        'usePathStyle' => isset($opts["{$prefixOpt}-path-style"])
            ? (bool) (int) $opts["{$prefixOpt}-path-style"]
            : (bool) ($base['usePathStyle'] ?? true),
        'verifySsl' => isset($opts["{$prefixOpt}-no-verify-ssl"])
            ? false
            : (bool) ($base['verifySsl'] ?? true),
    ];

    return new S3Client($cfg);
};

try {
    $src = $buildSide('source', 'src', 'S3_SRC');
    $dst = $buildSide('dest', 'dst', 'S3_DST');
} catch (S3Exception $e) {
    fwrite(STDERR, "Configuration error: " . $e->getMessage() . "\nRun with --help for usage.\n");
    exit(1);
}

if ($src->getEndpoint() === $dst->getEndpoint()
    && $src->getBucket() === $dst->getBucket()
    && $src->getKeyPrefix() === $dst->getKeyPrefix()) {
    fwrite(STDERR, "Error: Source and destination point to the exact same endpoint, bucket, and prefix.\n");
    exit(1);
}

$dryRun = isset($opts['dry-run']) || isset($opts['verify-only']);
$verifyOnly = isset($opts['verify-only']);
$dbOnly = isset($opts['db-only']);
$subPrefix = ltrim((string) ($opts['prefix'] ?? ''), '/');

$sameEndpoint = (strtolower($src->getEndpoint()) === strtolower($dst->getEndpoint()));

echo "Testing source and destination connections...\n";
try {
    $src->testConnection();
    $dst->testConnection();
} catch (S3Exception $e) {
    fwrite(STDERR, "Connection failed: " . $e->getMessage() . "\n");
    exit(1);
}

$dbFilter = null;
if ($dbOnly) {
    $dbFilter = [];
    $lastId = 0;
    while (true) {
        $rows = DB::table('files')
            ->where('file_id', '>', $lastId)
            ->orderBy('file_id')
            ->limit(2000)
            ->get(['file_id', 'path']);
        if ($rows->isEmpty()) {
            break;
        }
        foreach ($rows as $row) {
            $lastId = max($lastId, (int) $row->file_id);
            $k = ltrim((string) $row->path, '/');
            if ($k !== '') {
                $dbFilter[$k] = true;
            }
        }
    }
    echo sprintf("Loaded %d file path(s) from OJS `files` table (--db-only).\n", count($dbFilter));
}

echo "Pre-indexing destination bucket via ListObjectsV2... ";
$t0 = microtime(true);
$dstIndex = [];
foreach ($dst->iterateKeys($subPrefix) as $obj) {
    $dstIndex[ltrim((string) $obj['key'], '/')] = [
        'size' => (int) $obj['size'],
        'etag' => strtolower((string) ($obj['etag'] ?? '')),
    ];
}
echo sprintf("%d object(s) indexed in %.2fs.\n", count($dstIndex), microtime(true) - $t0);

$modeLabel = $verifyOnly ? 'VERIFY ONLY' : ($dryRun ? 'DRY RUN' : ($sameEndpoint ? 'SERVER-SIDE COPY' : 'STREAM COPY'));
echo sprintf(
    "[%s] %s/%s (prefix=\"%s\") -> %s/%s (prefix=\"%s\")\n",
    $modeLabel,
    $src->getEndpoint(),
    $src->getBucket(),
    $src->getKeyPrefix(),
    $dst->getEndpoint(),
    $dst->getBucket(),
    $dst->getKeyPrefix()
);

$copied = 0;
$skipped = 0;
$errors = 0;
$bytesCopied = 0;
$started = microtime(true);

foreach ($src->iterateKeys($subPrefix) as $obj) {
    $key = ltrim((string) $obj['key'], '/');
    if ($key === '') {
        continue;
    }
    if ($dbFilter !== null && !isset($dbFilter[$key])) {
        continue;
    }

    $size = (int) $obj['size'];
    $srcEtag = strtolower((string) ($obj['etag'] ?? ''));

    if (isset($dstIndex[$key])) {
        $d = $dstIndex[$key];
        $match = ($d['size'] === $size);
        if ($match && $size < S3Client::MULTIPART_THRESHOLD
            && preg_match('/^[a-f0-9]{32}$/', $srcEtag)
            && preg_match('/^[a-f0-9]{32}$/', $d['etag'])) {
            $match = ($d['etag'] === $srcEtag);
        }
        if ($match) {
            $skipped++;
            continue;
        }
    }

    if ($dryRun) {
        $copied++;
        $bytesCopied += $size;
        if ($verifyOnly) {
            echo "  [MISSING/MISMATCH] {$key} ({$size} B)\n";
        }
        continue;
    }

    try {
        if ($sameEndpoint && $size < 5 * 1024 * 1024 * 1024) {
            $dst->copyObjectFromRawSource($src->getBucket(), $src->getObjectKey($key), $key);
        } else {
            $head = $src->headObject($key, false);
            $contentType = $head['contentType'] ?: 'application/octet-stream';
            $stream = fopen('php://temp/maxmemory:8388608', 'w+b');
            try {
                $src->getObject($key, $stream);
                rewind($stream);
                $dstEtag = strtolower($dst->putObject($key, $stream, $size, $contentType));
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
            if ($size < S3Client::MULTIPART_THRESHOLD
                && preg_match('/^[a-f0-9]{32}$/', $srcEtag)
                && preg_match('/^[a-f0-9]{32}$/', $dstEtag)
                && $dstEtag !== $srcEtag) {
                throw new S3Exception("ETag mismatch after copy (src={$srcEtag}, dst={$dstEtag})");
            }
        }
        $copied++;
        $bytesCopied += $size;
        echo sprintf("\r  copied: %d (%s) | skipped: %d | errors: %d   ", $copied, StorageAuditor::formatBytes($bytesCopied), $skipped, $errors);
    } catch (S3Exception $e) {
        $errors++;
        fwrite(STDERR, "\n  [ERROR] {$key}: {$e->getMessage()}\n");
    }
}

$elapsed = round(microtime(true) - $started, 2);
echo sprintf(
    "\n[%s] Done in %.2fs | %s: %d (%s) | up-to-date: %d | errors: %d\n",
    $modeLabel,
    $elapsed,
    $verifyOnly ? 'missing/mismatched' : 'copied',
    $copied,
    StorageAuditor::formatBytes($bytesCopied),
    $skipped,
    $errors
);
exit($errors > 0 || ($verifyOnly && $copied > 0) ? 1 : 0);
