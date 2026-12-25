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
 *  remote S3/R2 bucket to report storage usage, missing active published
 *  galleys (enriched with journal name & article title), full CSV audit
 *  exports, and safe batch cleanup of orphan bucket objects.
 *  Compatible with PHP 7.4 through PHP 8.5.
 */

use Illuminate\Database\Capsule\Manager as Capsule;

require_once __DIR__ . '/S3Client.inc.php';
require_once __DIR__ . '/Migrator.inc.php';

class S3StorageAuditor
{
    public const SAMPLE_LIMIT = 100;

    /** Standard PKP/OJS SubmissionFile stage ID -> human-readable label */
    private const STAGE_LABELS = [
        1 => 'public',
        2 => 'submission',
        3 => 'note',
        4 => 'review_file',
        5 => 'review_attachment',
        6 => 'final',
        9 => 'copyedit',
        10 => 'galley_proof',
        11 => 'production_ready',
        12 => 'attachment',
        13 => 'review_revision',
        15 => 'revision',
        17 => 'dependent',
        18 => 'query',
    ];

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

    public static function stageLabel(int $stage): string
    {
        if ($stage <= 0) {
            return 'unlinked';
        }
        return self::STAGE_LABELS[$stage] ?? ('stage_' . $stage);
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

        $publishedStatus = defined('STATUS_PUBLISHED') ? STATUS_PUBLISHED : 3;
        $activePublishedGalleyFileIds = $this->loadActivePublishedGalleyFileIds($publishedStatus);

        $referencedKeys = [];
        $dbTotalFiles = 0;
        $inBucketCount = 0;
        $inLocalCount = 0;
        $localTotalBytes = 0;
        $bothCount = 0;
        $missingEverywhereCount = 0;
        $missingPublishedCount = 0;
        $missingPublishedGalleyCount = 0;
        $missingFiles = [];
        $missingPublishedGalleys = [];

        $localDirExists = is_dir($this->filesDirReal);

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
                    's.context_id as journal_id',
                    's.current_publication_id',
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
                $stage = $row->file_stage !== null ? (int) $row->file_stage : 0;
                $isActiveGalley = isset($activePublishedGalleyFileIds[$fid]);
                $isMissing = (!$inBucket && !$inLocal);
                $missingIdx = null;
                if ($isMissing) {
                    $missingEverywhereCount++;
                    if ($isPublished) {
                        $missingPublishedCount++;
                    }
                    $entry = [
                        'file_id' => $fid,
                        'journal_id' => $row->journal_id !== null ? (int) $row->journal_id : 0,
                        'journal_path' => '',
                        'journal_name' => '',
                        'submission_id' => $row->submission_id !== null ? (int) $row->submission_id : 0,
                        'current_publication_id' => $row->current_publication_id !== null ? (int) $row->current_publication_id : 0,
                        'article_title' => '',
                        'file_stage' => $stage,
                        'file_stage_name' => self::stageLabel($stage),
                        'submission_status' => $isPublished
                            ? 'published'
                            : ($row->submission_id !== null ? 'unpublished' : 'unlinked'),
                        'is_active_published_galley' => $isActiveGalley,
                        'path' => $path,
                        'reason' => $localDirExists
                            ? 'missing both locally and in bucket'
                            : 'local files_dir not found and missing in bucket',
                    ];
                    if ($isActiveGalley) {
                        $missingPublishedGalleyCount++;
                        if ($includeAllLists || count($missingPublishedGalleys) < self::SAMPLE_LIMIT) {
                            $missingPublishedGalleys[] = $entry;
                        }
                    }
                    if ($includeAllLists || count($missingFiles) < self::SAMPLE_LIMIT) {
                        $missingIdx = count($missingFiles);
                        $missingFiles[] = $entry;
                    }
                }

                $seenInChunk[$fid] = [
                    'published' => $isPublished,
                    'missing' => $isMissing,
                    'missingIdx' => $missingIdx,
                ];
            }
        }

        $missingFiles = $this->enrichWithJournalAndTitle($missingFiles);
        $missingPublishedGalleys = $this->enrichWithJournalAndTitle($missingPublishedGalleys);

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
            'missingPublishedGalleyCount' => $missingPublishedGalleyCount,
            'missingPublishedGalleys' => $missingPublishedGalleys,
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
            $publishedStatus = defined('STATUS_PUBLISHED') ? STATUS_PUBLISHED : 3;
            $activeGalleyIds = $this->loadActivePublishedGalleyFileIds($publishedStatus);
            $metaById = [];
            if (!empty($ids)) {
                foreach (array_chunk(array_unique($ids), 500) as $chunk) {
                    $rows = Capsule::table('submission_files as sf')
                        ->leftJoin('submissions as s', 's.submission_id', '=', 'sf.submission_id')
                        ->whereIn('sf.file_id', $chunk)
                        ->get([
                            'sf.file_id',
                            'sf.submission_id',
                            'sf.file_stage',
                            's.context_id as journal_id',
                            's.current_publication_id',
                            's.status as submission_status',
                        ]);
                    foreach ($rows as $r) {
                        $fid = (int) $r->file_id;
                        $isPub = ((int) ($r->submission_status ?? 0) === $publishedStatus);
                        $stage = $r->file_stage !== null ? (int) $r->file_stage : 0;
                        if (!isset($metaById[$fid]) || $isPub) {
                            $metaById[$fid] = [
                                'journal_id' => $r->journal_id !== null ? (int) $r->journal_id : 0,
                                'submission_id' => $r->submission_id !== null ? (int) $r->submission_id : 0,
                                'current_publication_id' => $r->current_publication_id !== null ? (int) $r->current_publication_id : 0,
                                'file_stage' => $stage,
                                'file_stage_name' => self::stageLabel($stage),
                                'submission_status' => $isPub
                                    ? 'published'
                                    : ($r->submission_id !== null ? 'unpublished' : 'unlinked'),
                                'is_active_published_galley' => isset($activeGalleyIds[$fid]),
                            ];
                        }
                    }
                }
            }

            $extraRows = [];
            foreach ($storedErrors as $err) {
                if (!is_array($err)) {
                    continue;
                }
                $fid = (int) ($err[0] ?? 0);
                $path = (string) ($err[1] ?? '');
                $reason = (string) ($err[2] ?? 'unknown error');
                if (isset($byFileId[$fid])) {
                    $byFileId[$fid]['reason'] = $reason;
                    continue;
                }
                $meta = $metaById[$fid] ?? [
                    'journal_id' => 0,
                    'submission_id' => 0,
                    'current_publication_id' => 0,
                    'file_stage' => 0,
                    'file_stage_name' => 'unlinked',
                    'submission_status' => 'unlinked',
                    'is_active_published_galley' => false,
                ];
                $extraRows[] = [
                    'file_id' => $fid,
                    'journal_id' => $meta['journal_id'],
                    'journal_path' => '',
                    'journal_name' => '',
                    'submission_id' => $meta['submission_id'],
                    'current_publication_id' => $meta['current_publication_id'],
                    'article_title' => '',
                    'file_stage' => $meta['file_stage'],
                    'file_stage_name' => $meta['file_stage_name'],
                    'submission_status' => $meta['submission_status'],
                    'is_active_published_galley' => $meta['is_active_published_galley'],
                    'path' => $path,
                    'reason' => $reason,
                ];
            }
            foreach ($this->enrichWithJournalAndTitle($extraRows) as $row) {
                $byFileId[(int) $row['file_id']] = $row;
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

    /**
     * @return array<int, true>
     */
    private function loadActivePublishedGalleyFileIds(int $publishedStatus): array
    {
        $map = [];
        $direct = Capsule::table('publication_galleys as pg')
            ->join('publications as p', 'p.publication_id', '=', 'pg.publication_id')
            ->join('submissions as s', 's.submission_id', '=', 'p.submission_id')
            ->join('submission_files as sf', 'sf.submission_file_id', '=', 'pg.submission_file_id')
            ->where('p.status', $publishedStatus)
            ->where('s.status', $publishedStatus)
            ->pluck('sf.file_id');
        foreach ($direct as $fid) {
            $map[(int) $fid] = true;
        }
        return $map;
    }

    private function enrichWithJournalAndTitle(array $items): array
    {
        if (empty($items)) {
            return $items;
        }

        $journalIds = [];
        $pubIds = [];
        $subIdsWithoutPub = [];
        foreach ($items as $it) {
            if (!empty($it['journal_id'])) {
                $journalIds[(int) $it['journal_id']] = true;
            }
            if (!empty($it['current_publication_id'])) {
                $pubIds[(int) $it['current_publication_id']] = true;
            } elseif (!empty($it['submission_id'])) {
                $subIdsWithoutPub[(int) $it['submission_id']] = true;
            }
        }

        $fallbackPubBySub = [];
        if (!empty($subIdsWithoutPub)) {
            foreach (array_chunk(array_keys($subIdsWithoutPub), 500) as $chunk) {
                $rows = Capsule::table('publications')
                    ->whereIn('submission_id', $chunk)
                    ->orderBy('publication_id', 'desc')
                    ->get(['submission_id', 'publication_id']);
                foreach ($rows as $r) {
                    $sid = (int) $r->submission_id;
                    if (!isset($fallbackPubBySub[$sid])) {
                        $fallbackPubBySub[$sid] = (int) $r->publication_id;
                        $pubIds[(int) $r->publication_id] = true;
                    }
                }
            }
        }

        $journalPaths = [];
        $journalPrimaryLocale = [];
        $journalNames = [];
        if (!empty($journalIds)) {
            $jids = array_keys($journalIds);
            foreach (array_chunk($jids, 500) as $chunk) {
                $jRows = Capsule::table('journals')
                    ->whereIn('journal_id', $chunk)
                    ->get(['journal_id', 'path', 'primary_locale']);
                foreach ($jRows as $jr) {
                    $jid = (int) $jr->journal_id;
                    $journalPaths[$jid] = (string) ($jr->path ?? '');
                    $journalPrimaryLocale[$jid] = (string) ($jr->primary_locale ?? '');
                }

                $jsRows = Capsule::table('journal_settings')
                    ->whereIn('journal_id', $chunk)
                    ->where('setting_name', 'name')
                    ->get(['journal_id', 'locale', 'setting_value']);
                foreach ($jsRows as $jsr) {
                    $jid = (int) $jsr->journal_id;
                    $val = trim((string) ($jsr->setting_value ?? ''));
                    if ($val === '') {
                        continue;
                    }
                    $loc = (string) ($jsr->locale ?? '');
                    if (!isset($journalNames[$jid]) || $loc === ($journalPrimaryLocale[$jid] ?? '')) {
                        $journalNames[$jid] = $val;
                    }
                }
            }
        }

        $titlesByPub = [];
        if (!empty($pubIds)) {
            foreach (array_chunk(array_keys($pubIds), 500) as $chunk) {
                $psRows = Capsule::table('publication_settings')
                    ->whereIn('publication_id', $chunk)
                    ->where('setting_name', 'title')
                    ->get(['publication_id', 'locale', 'setting_value']);
                foreach ($psRows as $psr) {
                    $pid = (int) $psr->publication_id;
                    $val = trim(strip_tags((string) ($psr->setting_value ?? '')));
                    if ($val === '') {
                        continue;
                    }
                    if (!isset($titlesByPub[$pid])) {
                        $titlesByPub[$pid] = $val;
                    }
                }
            }
        }

        foreach ($items as &$it) {
            $jid = (int) ($it['journal_id'] ?? 0);
            if ($jid > 0) {
                $it['journal_path'] = $journalPaths[$jid] ?? '';
                $it['journal_name'] = $journalNames[$jid] ?? ($journalPaths[$jid] ?? '');
            }
            $pid = (int) ($it['current_publication_id'] ?? 0);
            if ($pid <= 0 && !empty($it['submission_id'])) {
                $pid = (int) ($fallbackPubBySub[(int) $it['submission_id']] ?? 0);
            }
            if ($pid > 0 && isset($titlesByPub[$pid])) {
                $it['article_title'] = $titlesByPub[$pid];
            }
            unset($it['current_publication_id']);
        }
        unset($it);

        return $items;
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
