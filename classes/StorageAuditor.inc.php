<?php

/**
 * @file plugins/generic/s3Storage/classes/StorageAuditor.inc.php
 *
 * Copyright (c) 2026 Stefanus Eko Prasetyo
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class S3StorageAuditor
 *
 * @ingroup plugins_generic_s3Storage
 *
 * @brief Compares OJS 3.3's `files` table against local `files_dir` and the
 *  remote S3/R2 bucket to report storage usage, published missing files, full
 *  CSV error exports, and safe batch cleanup of orphan bucket objects.
 *  Compatible with PHP 7.4 through PHP 8.5.
 */

use Illuminate\Database\Capsule\Manager as Capsule;

require_once __DIR__ . '/S3Client.inc.php';
require_once __DIR__ . '/Migrator.inc.php';

class S3StorageAuditor
{
    public const SAMPLE_LIMIT = 100;

    private S3Client $client;

    private string $filesDir;

    private string $filesDirReal;

    public function __construct(S3Client $client, string $filesDir)
    {
        $this->client = $client;
        $this->filesDir = rtrim($filesDir, '/\\');
        $resolved = realpath($this->filesDir);
        $this->filesDirReal = rtrim(str_replace('\\', '/', $resolved !== false ? $resolved : $this->filesDir), '/');
    }

    /**
     * Run a full comparison between the remote bucket, local files_dir, and
     * OJS 3.3's `files` table.
     */
    public function audit(bool $includeAllLists = false): array
    {
        $remoteSizes = [];
        $bucketObjectCount = 0;
        $bucketTotalBytes = 0;
        foreach ($this->client->iterateKeys('') as $obj) {
            $key = ltrim((string) $obj['key'], '/');
            if ($key === '') {
                continue;
            }
            $size = (int) $obj['size'];
            $remoteSizes[$key] = $size;
            $bucketObjectCount++;
            $bucketTotalBytes += $size;
        }

        $referencedKeys = [];
        $dbTotalFiles = 0;
        $inBucketCount = 0;
        $inLocalCount = 0;
        $localTotalBytes = 0;
        $bothCount = 0;
        $missingEverywhereCount = 0;
        $missingPublishedCount = 0;
        $missingFiles = [];

        $localDirExists = is_dir($this->filesDirReal);
        $publishedStatus = defined('STATUS_PUBLISHED') ? STATUS_PUBLISHED : 3;

        $lastId = 0;
        while (true) {
            $rows = Capsule::table('files as f')
                ->leftJoin('submission_files as sf', 'sf.file_id', '=', 'f.file_id')
                ->leftJoin('submissions as s', 's.submission_id', '=', 'sf.submission_id')
                ->where('f.file_id', '>', $lastId)
                ->orderBy('f.file_id')
                ->limit(1000)
                ->get([
                    'f.file_id',
                    'f.path',
                    'sf.submission_id',
                    'sf.file_stage',
                    's.status as submission_status',
                ]);

            if ($rows->isEmpty()) {
                break;
            }

            $seenInChunk = [];
            foreach ($rows as $row) {
                $fid = (int) $row->file_id;
                $lastId = max($lastId, $fid);
                if (isset($seenInChunk[$fid])) {
                    if ((int) ($row->submission_status ?? 0) === $publishedStatus
                        && $seenInChunk[$fid]['published'] === false) {
                        $seenInChunk[$fid]['published'] = true;
                        if ($seenInChunk[$fid]['missing']) {
                            $missingPublishedCount++;
                            if (isset($seenInChunk[$fid]['missingIdx']) && isset($missingFiles[$seenInChunk[$fid]['missingIdx']])) {
                                $missingFiles[$seenInChunk[$fid]['missingIdx']]['submission_status'] = 'published';
                            }
                        }
                    }
                    continue;
                }

                $dbTotalFiles++;
                $path = ltrim((string) $row->path, '/');
                $inBucket = ($path !== '' && isset($remoteSizes[$path]));
                if ($inBucket) {
                    $referencedKeys[$path] = true;
                    $inBucketCount++;
                }

                $inLocal = false;
                if ($localDirExists && $path !== '') {
                    $localPath = $this->resolveSafeLocalPath($path);
                    if ($localPath !== null && is_file($localPath)) {
                        $inLocal = true;
                        $inLocalCount++;
                        $localTotalBytes += (int) @filesize($localPath);
                    }
                }

                if ($inBucket && $inLocal) {
                    $bothCount++;
                }

                $isPublished = ((int) ($row->submission_status ?? 0) === $publishedStatus);
                $isMissing = (!$inBucket && !$inLocal);
                $missingIdx = null;
                if ($isMissing) {
                    $missingEverywhereCount++;
                    if ($isPublished) {
                        $missingPublishedCount++;
                    }
                    if ($includeAllLists || count($missingFiles) < self::SAMPLE_LIMIT) {
                        $missingIdx = count($missingFiles);
                        $missingFiles[] = [
                            'file_id' => $fid,
                            'submission_id' => $row->submission_id !== null ? (int) $row->submission_id : 0,
                            'file_stage' => $row->file_stage !== null ? (int) $row->file_stage : 0,
                            'submission_status' => $isPublished
                                ? 'published'
                                : ($row->submission_id !== null ? 'unpublished' : 'unlinked'),
                            'path' => $path,
                            'reason' => $localDirExists
                                ? 'missing both locally and in bucket'
                                : 'local files_dir not found and missing in bucket',
                        ];
                    }
                }

                $seenInChunk[$fid] = [
                    'published' => $isPublished,
                    'missing' => $isMissing,
                    'missingIdx' => $missingIdx,
                ];
            }
        }

        $orphanCount = 0;
        $orphanBytes = 0;
        $orphanKeys = [];
        foreach ($remoteSizes as $key => $size) {
            if (preg_match('/^\.s3storage-cors-probe-[a-f0-9]{16}\.txt$/', $key)) {
                continue;
            }
            if (!isset($referencedKeys[$key])) {
                $orphanCount++;
                $orphanBytes += $size;
                if ($includeAllLists || count($orphanKeys) < self::SAMPLE_LIMIT) {
                    $orphanKeys[] = [
                        'key' => $key,
                        'size' => $size,
                    ];
                }
            }
        }

        return [
            'dbTotalFiles' => $dbTotalFiles,
            'bucketObjectCount' => $bucketObjectCount,
            'bucketTotalBytes' => $bucketTotalBytes,
            'bucketTotalFormatted' => self::formatBytes($bucketTotalBytes),
            'inBucketCount' => $inBucketCount,
            'inLocalCount' => $inLocalCount,
            'localTotalBytes' => $localTotalBytes,
            'localTotalFormatted' => self::formatBytes($localTotalBytes),
            'bothCount' => $bothCount,
            'missingEverywhereCount' => $missingEverywhereCount,
            'missingPublishedCount' => $missingPublishedCount,
            'missingFiles' => $missingFiles,
            'orphanCount' => $orphanCount,
            'orphanBytes' => $orphanBytes,
            'orphanFormatted' => self::formatBytes($orphanBytes),
            'orphanKeys' => $orphanKeys,
        ];
    }

    /**
     * Build a complete, enriched list of error/missing file rows for CSV export.
     */
    public function buildErrorReportRows(array $migrationState = []): array
    {
        $storedErrors = (array) ($migrationState[S3StorageMigrator::STATE_ERRORS] ?? []);
        $storedErrorCount = (int) ($migrationState[S3StorageMigrator::STATE_ERROR_COUNT] ?? count($storedErrors));

        $byFileId = [];
        if ($storedErrorCount > count($storedErrors) || empty($storedErrors)) {
            $audit = $this->audit(true);
            foreach ($audit['missingFiles'] as $m) {
                $byFileId[(int) $m['file_id']] = $m;
            }
        }

        if (!empty($storedErrors)) {
            $ids = [];
            foreach ($storedErrors as $err) {
                if (is_array($err) && isset($err[0])) {
                    $ids[] = (int) $err[0];
                }
            }
            $metaById = [];
            $publishedStatus = defined('STATUS_PUBLISHED') ? STATUS_PUBLISHED : 3;
            if (!empty($ids)) {
                foreach (array_chunk(array_unique($ids), 500) as $chunk) {
                    $rows = Capsule::table('submission_files as sf')
                        ->leftJoin('submissions as s', 's.submission_id', '=', 'sf.submission_id')
                        ->whereIn('sf.file_id', $chunk)
                        ->get(['sf.file_id', 'sf.submission_id', 'sf.file_stage', 's.status as submission_status']);
                    foreach ($rows as $r) {
                        $fid = (int) $r->file_id;
                        $isPub = ((int) ($r->submission_status ?? 0) === $publishedStatus);
                        if (!isset($metaById[$fid]) || $isPub) {
                            $metaById[$fid] = [
                                'submission_id' => $r->submission_id !== null ? (int) $r->submission_id : 0,
                                'file_stage' => $r->file_stage !== null ? (int) $r->file_stage : 0,
                                'submission_status' => $isPub
                                    ? 'published'
                                    : ($r->submission_id !== null ? 'unpublished' : 'unlinked'),
                            ];
                        }
                    }
                }
            }

            foreach ($storedErrors as $err) {
                if (!is_array($err)) {
                    continue;
                }
                $fid = (int) ($err[0] ?? 0);
                $path = (string) ($err[1] ?? '');
                $reason = (string) ($err[2] ?? 'unknown error');
                $meta = $metaById[$fid] ?? [
                    'submission_id' => 0,
                    'file_stage' => 0,
                    'submission_status' => 'unlinked',
                ];
                $byFileId[$fid] = [
                    'file_id' => $fid,
                    'submission_id' => $meta['submission_id'],
                    'file_stage' => $meta['file_stage'],
                    'submission_status' => $meta['submission_status'],
                    'path' => $path,
                    'reason' => $reason,
                ];
            }
        }

        ksort($byFileId);
        return array_values($byFileId);
    }

    /**
     * Safely batch-delete orphan objects in the bucket.
     */
    public function deleteOrphans(bool $dryRun = false): array
    {
        $audit = $this->audit(true);
        if ((int) $audit['dbTotalFiles'] === 0) {
            throw new S3Exception('Refusing to delete orphan objects because the OJS files table is empty.');
        }

        $keys = [];
        $bytes = 0;
        foreach ($audit['orphanKeys'] as $item) {
            $k = ltrim((string) $item['key'], '/');
            if ($k !== '') {
                $keys[] = $k;
                $bytes += (int) $item['size'];
            }
        }

        $deleted = 0;
        if (!empty($keys)) {
            $deleted = $dryRun ? count($keys) : $this->client->deleteObjects($keys);
        }

        return [
            'deleted' => $deleted,
            'reclaimedBytes' => $bytes,
            'reclaimedFormatted' => self::formatBytes($bytes),
            'dryRun' => $dryRun,
        ];
    }

    public static function formatBytes(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes . ' B';
        }
        $units = ['KB', 'MB', 'GB', 'TB'];
        $value = (float) $bytes;
        foreach ($units as $unit) {
            $value /= 1024.0;
            if ($value < 1024.0 || $unit === 'TB') {
                return number_format($value, 2) . ' ' . $unit;
            }
        }
        return $bytes . ' B';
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
        if (file_exists($candidate) || is_link($candidate)) {
            $real = realpath($candidate);
            if ($real === false) {
                return null;
            }
            $realNorm = str_replace('\\', '/', $real);
            $rootPrefix = $this->filesDirReal . '/';
            if (strncmp($realNorm, $rootPrefix, strlen($rootPrefix)) !== 0) {
                return null;
            }
            return $realNorm;
        }
        return $candidate;
    }
}
