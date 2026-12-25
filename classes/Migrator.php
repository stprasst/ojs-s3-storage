<?php

/**
 * @file plugins/generic/s3Storage/classes/Migrator.php
 *
 * Copyright (c) 2026 Stefanus Eko Prasetyo
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class Migrator
 *
 * @ingroup plugins_generic_s3Storage
 *
 * @brief Moves existing OJS submission files (the `files` table) from the
 *  local files directory into the S3/R2 bucket, in resumable batches, and
 *  optionally removes the local copies once they are verified remotely.
 */

namespace APP\plugins\generic\s3Storage\classes;

use Illuminate\Support\Facades\DB;

class Migrator
{
    /** state: cursor of the last processed files.file_id */
    public const STATE_LAST_FILE_ID = 'lastFileId';
    /** state: number of files uploaded during this run */
    public const STATE_UPLOADED = 'uploaded';
    /** state: number of files found already present in the bucket */
    public const STATE_IN_CLOUD = 'inCloud';
    /** state: number of local copies deleted */
    public const STATE_LOCAL_DELETED = 'localDeleted';
    /** state: number of files downloaded during a reverse restore run */
    public const STATE_DOWNLOADED = 'downloaded';
    /** state: number of files already present locally during restore */
    public const STATE_ALREADY_LOCAL = 'alreadyLocal';
    /** state: number of local files skipped (not verified in bucket) during cleanup */
    public const STATE_SKIPPED = 'skipped';
    /** state: list of [fileId, path, reason] problems (capped at MAX_STORED_ERRORS) */
    public const STATE_ERRORS = 'errors';
    /** state: total number of errors encountered during this run */
    public const STATE_ERROR_COUNT = 'errorCount';
    /** state: true once every row in the files table was processed */
    public const STATE_FINISHED = 'finished';

    /** cap stored error tuples so plugin_settings never grows unbounded */
    public const MAX_STORED_ERRORS = 100;

    private S3Client $client;

    private string $filesDir;

    /** @var string canonicalized filesDir for path-traversal checks */
    private string $filesDirReal;

    /** @var bool remove local files after a verified upload */
    private bool $deleteLocal;

    /** @var bool simulate migration without writing to S3 or deleting local files */
    private bool $dryRun;

    /** @var ?array<string, array{size:int,etag:string}> optional ListObjectsV2 pre-index */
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
     * Pre-scan the bucket via ListObjectsV2 (1,000 keys per HTTP request) so
     * processBatch() can check existence, size, and ETag in memory with zero
     * per-file HEAD requests. Ideal for CLI runs, resumes, and delete passes.
     *
     * @return int number of remote objects indexed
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
     * Supply or clear a pre-built remote object index.
     *
     * @param ?array<string, array{size:int,etag:string}> $index
     */
    public function setRemoteIndex(?array $index): void
    {
        $this->remoteIndex = $index;
    }

    /**
     * Total rows in the files table and how many are still unprocessed.
     *
     * @return array{total:int,remaining:int}
     */
    public function getProgress(array $state): array
    {
        $total = (int) DB::table('files')->count();
        $remaining = (int) DB::table('files')
            ->where('file_id', '>', (int) ($state[self::STATE_LAST_FILE_ID] ?? 0))
            ->count();
        return ['total' => $total, 'remaining' => $remaining];
    }

    /**
     * Process the next batch of files.
     *
     * @param array $state mutable state persisted by the caller between batches
     * @param int $limit rows per batch
     *
     * @return array updated state plus batch summary keys
     */
    public function processBatch(array $state, int $limit = 25): array
    {
        $state[self::STATE_LAST_FILE_ID] ??= 0;
        $state[self::STATE_UPLOADED] ??= 0;
        $state[self::STATE_IN_CLOUD] ??= 0;
        $state[self::STATE_LOCAL_DELETED] ??= 0;
        $state[self::STATE_ERRORS] ??= [];
        $state[self::STATE_ERROR_COUNT] ??= count((array) $state[self::STATE_ERRORS]);

        $rows = DB::table('files')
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
                        // For single-part objects with a standard 32-hex MD5 ETag,
                        // double-check the checksum before skipping upload / deleting local.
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
                            // Verify integrity: prefer MD5 ETag check for single-part
                            // uploads (saves a redundant HEAD round-trip + checks content),
                            // fall back to HEAD size check for multipart or SSE-KMS objects.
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
                // No local copy: fine when it already lives in the bucket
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

    /**
     * Verify local copies against objects already stored in the bucket
     * (size + MD5 ETag) and delete ONLY verified local duplicates.
     * Never uploads files and never deletes unverified local files.
     *
     * @param array $state mutable cleanup checkpoint state
     * @param int $limit rows per batch
     *
     * @return array updated state plus progress
     */
    public function cleanLocalBatch(array $state, int $limit = 25): array
    {
        $state[self::STATE_LAST_FILE_ID] ??= 0;
        $state[self::STATE_LOCAL_DELETED] ??= 0;
        $state[self::STATE_SKIPPED] ??= 0;
        $state[self::STATE_IN_CLOUD] ??= 0;
        $state[self::STATE_ERRORS] ??= [];
        $state[self::STATE_ERROR_COUNT] ??= count((array) $state[self::STATE_ERRORS]);

        $rows = DB::table('files')
            ->where('file_id', '>', (int) $state[self::STATE_LAST_FILE_ID])
            ->orderBy('file_id')
            ->limit(max(1, $limit))
            ->get(['file_id', 'path']);

        $localDirMissing = !is_dir($this->filesDirReal);

        foreach ($rows as $row) {
            $state[self::STATE_LAST_FILE_ID] = (int) $row->file_id;
            $path = (string) $row->path;
            if ($path === '') {
                $state[self::STATE_SKIPPED]++;
                continue;
            }
            $localPath = $this->resolveSafeLocalPath($path);
            if ($localPath === null) {
                $this->recordError($state, (int) $row->file_id, $path, 'unsafe path rejected');
                continue;
            }
            if ($localDirMissing || !is_file($localPath)) {
                $state[self::STATE_IN_CLOUD]++;
                continue;
            }

            $normKey = ltrim($path, '/');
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
                if ($remote === null) {
                    $state[self::STATE_SKIPPED]++;
                    continue;
                }
                $localSize = (int) filesize($localPath);
                if ((int) $remote['size'] !== $localSize) {
                    $state[self::STATE_SKIPPED]++;
                    continue;
                }
                if ($localSize < S3Client::MULTIPART_THRESHOLD
                    && preg_match('/^[a-f0-9]{32}$/i', (string) ($remote['etag'] ?? ''))) {
                    $localMd5 = @md5_file($localPath);
                    if ($localMd5 === false || strtolower($remote['etag']) !== strtolower($localMd5)) {
                        $state[self::STATE_SKIPPED]++;
                        continue;
                    }
                }
                if (!$this->dryRun) {
                    $this->deleteLocalFile($localPath);
                }
                $state[self::STATE_LOCAL_DELETED]++;
            } catch (S3Exception $e) {
                $this->recordError($state, (int) $row->file_id, $path, $e->getMessage());
            }
        }

        $progress = $this->getProgress($state);
        $state['progress'] = $progress;
        $state[self::STATE_FINISHED] = $progress['remaining'] === 0;
        $state['batchProcessed'] = count($rows);
        return $state;
    }

    /**
     * Reverse migration (Restore): download files from the S3/R2 bucket back
     * into OJS's local files_dir in resumable batches with atomic temp writes
     * and size/MD5 ETag integrity verification.
     *
     * @param array $state mutable restore checkpoint state
     * @param int $limit rows per batch
     *
     * @return array updated state plus progress
     */
    public function restoreBatch(array $state, int $limit = 25): array
    {
        $state[self::STATE_LAST_FILE_ID] ??= 0;
        $state[self::STATE_DOWNLOADED] ??= 0;
        $state[self::STATE_ALREADY_LOCAL] ??= 0;
        $state[self::STATE_ERRORS] ??= [];
        $state[self::STATE_ERROR_COUNT] ??= count((array) $state[self::STATE_ERRORS]);

        if (!is_dir($this->filesDirReal) && !$this->dryRun) {
            @mkdir($this->filesDirReal, 0775, true);
        }

        $rows = DB::table('files')
            ->where('file_id', '>', (int) $state[self::STATE_LAST_FILE_ID])
            ->orderBy('file_id')
            ->limit(max(1, $limit))
            ->get(['file_id', 'path']);

        foreach ($rows as $row) {
            $state[self::STATE_LAST_FILE_ID] = (int) $row->file_id;
            $path = (string) $row->path;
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

                if (is_file($localPath)) {
                    if ($remote === null) {
                        $state[self::STATE_ALREADY_LOCAL]++;
                        continue;
                    }
                    $localSize = (int) filesize($localPath);
                    $matches = ((int) $remote['size'] === $localSize);
                    if ($matches && $localSize < S3Client::MULTIPART_THRESHOLD
                        && preg_match('/^[a-f0-9]{32}$/i', (string) ($remote['etag'] ?? ''))) {
                        $localMd5 = @md5_file($localPath);
                        $matches = ($localMd5 !== false
                            && strtolower($remote['etag']) === strtolower($localMd5));
                    }
                    if ($matches) {
                        $state[self::STATE_ALREADY_LOCAL]++;
                        continue;
                    }
                }

                if ($remote === null) {
                    $this->recordError($state, (int) $row->file_id, $path, 'missing both locally and in bucket');
                    continue;
                }

                if ($this->dryRun) {
                    $state[self::STATE_DOWNLOADED]++;
                    continue;
                }

                $dir = dirname($localPath);
                if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                    $this->recordError($state, (int) $row->file_id, $path, 'unable to create local directory');
                    continue;
                }

                $tmpPath = $localPath . '.s3restore.' . bin2hex(random_bytes(6));
                $fp = @fopen($tmpPath, 'wb');
                if ($fp === false) {
                    $this->recordError($state, (int) $row->file_id, $path, 'unable to open temp file for writing');
                    continue;
                }

                try {
                    $this->client->getObject($path, $fp);
                } catch (S3Exception $e) {
                    if (is_resource($fp)) {
                        fclose($fp);
                    }
                    @unlink($tmpPath);
                    throw $e;
                }
                if (is_resource($fp)) {
                    fclose($fp);
                }

                $downloadedSize = (int) @filesize($tmpPath);
                if ($downloadedSize !== (int) $remote['size']) {
                    @unlink($tmpPath);
                    $this->recordError($state, (int) $row->file_id, $path, 'size mismatch after download');
                    continue;
                }
                if ($downloadedSize < S3Client::MULTIPART_THRESHOLD
                    && preg_match('/^[a-f0-9]{32}$/i', (string) ($remote['etag'] ?? ''))) {
                    $dlMd5 = @md5_file($tmpPath);
                    if ($dlMd5 === false || strtolower($dlMd5) !== strtolower($remote['etag'])) {
                        @unlink($tmpPath);
                        $this->recordError($state, (int) $row->file_id, $path, 'ETag/MD5 checksum mismatch after download');
                        continue;
                    }
                }

                if (!@rename($tmpPath, $localPath)) {
                    @unlink($tmpPath);
                    $this->recordError($state, (int) $row->file_id, $path, 'unable to move restored file into place');
                    continue;
                }
                $state[self::STATE_DOWNLOADED]++;
            } catch (S3Exception $e) {
                $this->recordError($state, (int) $row->file_id, $path, $e->getMessage());
            }
        }

        $progress = $this->getProgress($state);
        $state['progress'] = $progress;
        $state[self::STATE_FINISHED] = $progress['remaining'] === 0;
        $state['batchProcessed'] = count($rows);
        return $state;
    }

    /**
     * Neutralize spreadsheet formula injection (OWASP CSV Injection) by
     * prefixing cells beginning with =, +, -, @, tab, or CR with a quote.
     */
    public static function sanitizeCsvCell(string $value): string
    {
        if ($value !== '' && preg_match('/^[=+\-@\t\r]/', $value)) {
            return "'" . $value;
        }
        return $value;
    }

    /**
     * Record a migration error while capping the persisted list size.
     */
    private function recordError(array &$state, int $fileId, string $path, string $reason): void
    {
        $state[self::STATE_ERROR_COUNT] = (int) ($state[self::STATE_ERROR_COUNT] ?? 0) + 1;
        if (count($state[self::STATE_ERRORS]) < self::MAX_STORED_ERRORS) {
            $state[self::STATE_ERRORS][] = [$fileId, $path, $reason];
        }
    }

    /**
     * Resolve a relative DB file path inside files_dir, rejecting path
     * traversal (".."), null bytes, absolute paths, and escaping symlinks.
     */
    private function resolveSafeLocalPath(string $path): ?string
    {
        if (str_contains($path, "\0") || preg_match('#(^|[/\\\\])\.\.([/\\\\]|$)#', $path)) {
            return null;
        }
        $rel = ltrim(str_replace('\\', '/', $path), '/');
        if ($rel === '' || preg_match('#^[A-Za-z]:#', $rel)) {
            return null;
        }
        $candidate = $this->filesDirReal . '/' . $rel;
        if (file_exists($candidate) || is_link($candidate)) {
            $real = realpath($candidate);
            if ($real === false) {
                return null;
            }
            $realNorm = str_replace('\\', '/', $real);
            if (!str_starts_with($realNorm, $this->filesDirReal . '/')) {
                return null;
            }
            return $realNorm;
        }
        return $candidate;
    }

    /**
     * Remove a verified safe local file and prune now-empty parent directories
     * up to the files root so the local tree shrinks as data moves to the bucket.
     */
    private function deleteLocalFile(string $safeLocalPath): void
    {
        $localPath = str_replace('\\', '/', $safeLocalPath);
        if (!str_starts_with($localPath, $this->filesDirReal . '/')) {
            return;
        }
        if (is_file($localPath)) {
            @unlink($localPath);
        }
        // prune empty parent directories (best effort)
        $dir = dirname($localPath);
        while (str_starts_with($dir, $this->filesDirReal . '/') && $dir !== $this->filesDirReal) {
            if (!@rmdir($dir)) {
                break; // not empty or not removable
            }
            $dir = dirname($dir);
        }
    }
}
