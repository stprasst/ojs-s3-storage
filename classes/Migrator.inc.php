<?php

/**
 * @file plugins/generic/s3Storage/classes/Migrator.inc.php
 *
 * Copyright (c) 2026 Stefanus Eko Prasetyo
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class S3StorageMigrator
 *
 * @ingroup plugins_generic_s3Storage
 *
 * @brief Moves existing OJS 3.3.x submission files (`files` table) from local
 *  disk into S3/R2 in resumable batches with MD5 ETag integrity verification
 *  and optional ListObjectsV2 pre-indexing. Compatible with PHP 7.4-8.5.
 */

use Illuminate\Database\Capsule\Manager as Capsule;

require_once __DIR__ . '/S3Client.inc.php';

class S3StorageMigrator
{
    public const STATE_LAST_FILE_ID = 'lastFileId';
    public const STATE_UPLOADED = 'uploaded';
    public const STATE_IN_CLOUD = 'inCloud';
    public const STATE_LOCAL_DELETED = 'localDeleted';
    public const STATE_ERRORS = 'errors';
    public const STATE_ERROR_COUNT = 'errorCount';
    public const STATE_FINISHED = 'finished';

    public const MAX_STORED_ERRORS = 100;

    private S3Client $client;

    private string $filesDir;

    private string $filesDirReal;

    private bool $deleteLocal;

    private bool $dryRun;

    /** @var ?array<string, array{size:int,etag:string}> */
    private ?array $remoteIndex = null;

    public function __construct(S3Client $client, string $filesDir, bool $deleteLocal = false, bool $dryRun = false)
    {
        $this->client = $client;
        $this->filesDir = rtrim($filesDir, '/\\');
        $resolved = realpath($this->filesDir);
        $this->filesDirReal = rtrim(str_replace('\\', '/', $resolved !== false ? $resolved : $this->filesDir), '/');
        $this->deleteLocal = $deleteLocal;
        $this->dryRun = $dryRun;
    }

    /**
     * Pre-scan the bucket via ListObjectsV2 (1,000 keys per request).
     */
    public function preIndexRemote(string $prefix = ''): int
    {
        $index = [];
        foreach ($this->client->iterateKeys($prefix) as $obj) {
            $index[ltrim($obj['key'], '/')] = [
                'size' => (int) $obj['size'],
                'etag' => (string) ($obj['etag'] ?? ''),
            ];
        }
        $this->remoteIndex = $index;
        return count($index);
    }

    /**
     * @param ?array<string, array{size:int,etag:string}> $index
     */
    public function setRemoteIndex(?array $index): void
    {
        $this->remoteIndex = $index;
    }

    /**
     * @return array{total:int,remaining:int}
     */
    public function getProgress(array $state): array
    {
        $total = (int) Capsule::table('files')->count();
        $remaining = (int) Capsule::table('files')
            ->where('file_id', '>', (int) ($state[self::STATE_LAST_FILE_ID] ?? 0))
            ->count();
        return ['total' => $total, 'remaining' => $remaining];
    }

    public function processBatch(array $state, int $limit = 25): array
    {
        $state[self::STATE_LAST_FILE_ID] ??= 0;
        $state[self::STATE_UPLOADED] ??= 0;
        $state[self::STATE_IN_CLOUD] ??= 0;
        $state[self::STATE_LOCAL_DELETED] ??= 0;
        $state[self::STATE_ERRORS] ??= [];
        $state[self::STATE_ERROR_COUNT] ??= count((array) $state[self::STATE_ERRORS]);

        $rows = Capsule::table('files')
            ->where('file_id', '>', (int) $state[self::STATE_LAST_FILE_ID])
            ->orderBy('file_id')
            ->limit(max(1, $limit))
            ->get(['file_id', 'path', 'mimetype']);

        $localDirMissing = !is_dir($this->filesDirReal);

        foreach ($rows as $row) {
            $state[self::STATE_LAST_FILE_ID] = (int) $row->file_id;
            $path = (string) $row->path;
            $mimeType = !empty($row->mimetype) ? (string) $row->mimetype : null;
            if ($path === '') {
                $this->recordError($state, (int) $row->file_id, '', 'empty path');
                continue;
            }

            $localPath = $this->resolveSafeLocalPath($path);
            if ($localPath === null) {
                $this->recordError($state, (int) $row->file_id, $path, 'unsafe path rejected');
                continue;
            }

            $normKey = ltrim($path, '/');

            if (!$localDirMissing && is_file($localPath)) {
                try {
                    $remote = null;
                    if ($this->remoteIndex !== null) {
                        $remote = $this->remoteIndex[$normKey] ?? null;
                    } else {
                        try {
                            $remote = $this->client->headObject($path, false);
                        } catch (S3Exception $e) {
                            if ($e->getStatus() !== 404) {
                                throw $e;
                            }
                        }
                    }
                    $localSize = (int) filesize($localPath);
                    $alreadyValidInCloud = false;
                    if ($remote !== null && (int) $remote['size'] === $localSize) {
                        if ($localSize < S3Client::MULTIPART_THRESHOLD
                            && preg_match('/^[a-f0-9]{32}$/i', (string) ($remote['etag'] ?? ''))) {
                            $localMd5 = @md5_file($localPath);
                            $alreadyValidInCloud = ($localMd5 !== false
                                && strtolower($remote['etag']) === strtolower($localMd5));
                        } else {
                            $alreadyValidInCloud = true;
                        }
                    }

                    if (!$alreadyValidInCloud) {
                        if ($this->dryRun) {
                            $state[self::STATE_UPLOADED]++;
                        } else {
                            $localMd5 = ($localSize < S3Client::MULTIPART_THRESHOLD) ? @md5_file($localPath) : false;
                            $stream = @fopen($localPath, 'rb');
                            if ($stream === false) {
                                throw new S3Exception('unable to open local file for reading');
                            }
                            try {
                                $etag = $this->client->putObject($path, $stream, $localSize, $mimeType);
                            } finally {
                                if (is_resource($stream)) {
                                    fclose($stream);
                                }
                            }
                            if ($localMd5 !== false && preg_match('/^[a-f0-9]{32}$/i', $etag)) {
                                if (strtolower($etag) !== strtolower($localMd5)) {
                                    throw new S3Exception('ETag/MD5 checksum mismatch after upload');
                                }
                            } else {
                                $head = $this->client->headObject($path, false);
                                if ((int) $head['size'] !== $localSize) {
                                    throw new S3Exception('size mismatch after upload');
                                }
                            }
                            if ($this->remoteIndex !== null) {
                                $this->remoteIndex[$normKey] = ['size' => $localSize, 'etag' => $etag];
                            }
                            $state[self::STATE_UPLOADED]++;
                        }
                    } else {
                        $state[self::STATE_IN_CLOUD]++;
                    }
                    if ($this->deleteLocal) {
                        if (!$this->dryRun) {
                            $this->deleteLocalFile($localPath);
                        }
                        $state[self::STATE_LOCAL_DELETED]++;
                    }
                } catch (S3Exception $e) {
                    $this->recordError($state, (int) $row->file_id, $path, $e->getMessage());
                }
            } else {
                $missingMsg = $localDirMissing
                    ? 'local files_dir not found ("' . $this->filesDir . '") and missing in bucket'
                    : 'missing both locally and in bucket';
                if ($this->remoteIndex !== null) {
                    if (isset($this->remoteIndex[$normKey])) {
                        $state[self::STATE_IN_CLOUD]++;
                    } else {
                        $this->recordError($state, (int) $row->file_id, $path, $missingMsg);
                    }
                } else {
                    try {
                        $this->client->headObject($path, false);
                        $state[self::STATE_IN_CLOUD]++;
                    } catch (S3Exception $e) {
                        if ($e->getStatus() === 404) {
                            $this->recordError($state, (int) $row->file_id, $path, $missingMsg);
                        } else {
                            $this->recordError($state, (int) $row->file_id, $path, $e->getMessage());
                        }
                    }
                }
            }
        }

        $progress = $this->getProgress($state);
        $state['progress'] = $progress;
        $state[self::STATE_FINISHED] = $progress['remaining'] === 0;
        $state['batchProcessed'] = count($rows);
        return $state;
    }

    private function recordError(array &$state, int $fileId, string $path, string $reason): void
    {
        $state[self::STATE_ERROR_COUNT] = (int) ($state[self::STATE_ERROR_COUNT] ?? 0) + 1;
        if (count($state[self::STATE_ERRORS]) < self::MAX_STORED_ERRORS) {
            $state[self::STATE_ERRORS][] = [$fileId, $path, $reason];
        }
    }

    private function resolveSafeLocalPath(string $path): ?string
    {
        if (strpos($path, "\0") !== false || preg_match('#(^|[/\\\\])\.\.([/\\\\]|$)#', $path)) {
            return null;
        }
        $rel = ltrim(str_replace('\\', '/', $path), '/');
        if ($rel === '' || preg_match('#^[A-Za-z]:#', $rel)) {
            return null;
        }
        $candidate = $this->filesDirReal . '/' . $rel;
        $rootPrefix = $this->filesDirReal . '/';
        if (file_exists($candidate) || is_link($candidate)) {
            $real = realpath($candidate);
            if ($real === false) {
                return null;
            }
            $realNorm = str_replace('\\', '/', $real);
            if (strncmp($realNorm, $rootPrefix, strlen($rootPrefix)) !== 0) {
                return null;
            }
            return $realNorm;
        }
        return $candidate;
    }

    private function deleteLocalFile(string $safeLocalPath): void
    {
        $localPath = str_replace('\\', '/', $safeLocalPath);
        $rootPrefix = $this->filesDirReal . '/';
        if (strncmp($localPath, $rootPrefix, strlen($rootPrefix)) !== 0) {
            return;
        }
        if (is_file($localPath)) {
            @unlink($localPath);
        }
        $dir = dirname($localPath);
        while (strncmp($dir, $rootPrefix, strlen($rootPrefix)) === 0 && $dir !== $this->filesDirReal) {
            if (!@rmdir($dir)) {
                break;
            }
            $dir = dirname($dir);
        }
    }
}
