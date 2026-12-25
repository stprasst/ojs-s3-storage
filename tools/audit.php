#!/usr/bin/env php
<?php

/**
 * @file plugins/generic/s3Storage/tools/audit.php
 *
 * Copyright (c) 2026 Stefanus Eko Prasetyo
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief CLI Storage Health Audit & Orphan Cleaner for OJS 3.4+.
 *
 * Usage:
 *   php plugins/generic/s3Storage/tools/audit.php [options]
 *
 * Options:
 *   --export-csv=PATH   Write full missing-file & orphan audit report to CSV
 *   --delete-orphans    Batch-delete orphan objects in bucket (not referenced in OJS DB)
 *   --dry-run           Simulate --delete-orphans without deleting any objects
 *   --yes               Skip interactive confirmation for --delete-orphans
 *   --help              Show this help message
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
    'export-csv::',
    'delete-orphans',
    'dry-run',
    'yes',
    'help',
]);

if (isset($opts['help'])) {
    echo <<<'HELP'
OJS S3 Object Storage — CLI Storage Health Audit & Orphan Cleaner

Usage:
  php plugins/generic/s3Storage/tools/audit.php [options]

Options:
  --export-csv=PATH   Export all missing files and orphan bucket objects to a CSV file
  --delete-orphans    Delete orphan objects from the bucket (objects absent from OJS `files` table)
  --dry-run           Preview orphan deletion without deleting anything
  --yes               Skip confirmation prompt for --delete-orphans
  --help              Show this help message

HELP;
    exit(0);
}

chdir($ojsRoot);
define('INDEX_FILE_LOCATION', $ojsRoot . '/index.php');
require_once $ojsRoot . '/lib/pkp/includes/bootstrap.php';

use APP\plugins\generic\s3Storage\classes\Migrator;
use APP\plugins\generic\s3Storage\classes\StorageAuditor;
use APP\plugins\generic\s3Storage\S3StoragePlugin;
use PKP\config\Config;

$plugin = new S3StoragePlugin();

$client = $plugin->getClient();
if ($client === null) {
    fwrite(STDERR, "Error: S3 storage bucket is not configured yet.\n");
    exit(1);
}

$filesDir = (string) Config::getVar('files', 'files_dir');
$auditor = new StorageAuditor($client, $filesDir);

$needFull = isset($opts['export-csv']) || isset($opts['delete-orphans']);
$t0 = microtime(true);
echo "Auditing OJS files table vs local files_dir vs bucket...\n";
$report = $auditor->audit($needFull);
$elapsed = round(microtime(true) - $t0, 2);

echo "\n=== Storage Health Summary ({$elapsed}s) ===\n";
echo sprintf("  DB files total:            %d\n", $report['dbTotalFiles']);
echo sprintf("  Bucket objects total:      %d (%s)\n", $report['bucketObjectCount'], $report['bucketTotalFormatted']);
echo sprintf("  DB files in bucket:        %d\n", $report['inBucketCount']);
echo sprintf("  DB files on local disk:    %d (%s)\n", $report['inLocalCount'], $report['localTotalFormatted']);
echo sprintf("  Duplicated (local+bucket): %d\n", $report['bothCount']);
echo sprintf("  Missing everywhere:        %d (Published: %d | Active Published Galleys: %d)\n", $report['missingEverywhereCount'], $report['missingPublishedCount'], $report['missingPublishedGalleyCount']);
echo sprintf("  Orphan objects in bucket:  %d (%s)\n", $report['orphanCount'], $report['orphanFormatted']);

if (!empty($report['missingPublishedGalleys'])) {
    echo "\nCRITICAL — Missing active published galley file(s):\n";
    foreach (array_slice($report['missingPublishedGalleys'], 0, 20) as $g) {
        echo sprintf(
            "  ! [%s] submission #%d — %s — %s\n",
            $g['journal_name'] ?: ('journal#' . $g['journal_id']),
            $g['submission_id'],
            $g['article_title'] ?: '(untitled)',
            $g['path']
        );
    }
}

if (!empty($report['missingFiles'])) {
    echo "\nFirst " . min(10, count($report['missingFiles'])) . " missing DB file(s):\n";
    foreach (array_slice($report['missingFiles'], 0, 10) as $m) {
        echo sprintf(
            "  - file_id=%d [%s] submission=%d (%s, %s) %s — %s\n",
            $m['file_id'],
            $m['journal_path'] ?: ('journal#' . $m['journal_id']),
            $m['submission_id'],
            $m['submission_status'],
            $m['file_stage_name'],
            $m['path'],
            $m['article_title']
        );
    }
}

if (!empty($report['orphanKeys'])) {
    echo "\nFirst " . min(10, count($report['orphanKeys'])) . " orphan bucket object(s):\n";
    foreach (array_slice($report['orphanKeys'], 0, 10) as $o) {
        echo sprintf("  - %s (%s)\n", $o['key'], StorageAuditor::formatBytes((int) $o['size']));
    }
}

if (isset($opts['export-csv']) && is_string($opts['export-csv']) && $opts['export-csv'] !== '') {
    $csvPath = $opts['export-csv'];
    $fp = @fopen($csvPath, 'wb');
    if ($fp === false) {
        fwrite(STDERR, "Error: Unable to write CSV to \"{$csvPath}\".\n");
        exit(1);
    }
    fwrite($fp, "\xEF\xBB\xBF");
    fputcsv($fp, [
        'type',
        'file_id',
        'journal_id',
        'journal_path',
        'journal_name',
        'submission_id',
        'article_title',
        'file_stage',
        'file_stage_name',
        'submission_status',
        'is_active_published_galley',
        'path_or_key',
        'size_bytes',
        'reason',
    ]);
    foreach ($report['missingFiles'] as $m) {
        fputcsv($fp, [
            'missing_file',
            (int) $m['file_id'],
            (int) ($m['journal_id'] ?? 0),
            Migrator::sanitizeCsvCell((string) ($m['journal_path'] ?? '')),
            Migrator::sanitizeCsvCell((string) ($m['journal_name'] ?? '')),
            (int) $m['submission_id'],
            Migrator::sanitizeCsvCell((string) ($m['article_title'] ?? '')),
            (int) $m['file_stage'],
            Migrator::sanitizeCsvCell((string) ($m['file_stage_name'] ?? '')),
            Migrator::sanitizeCsvCell((string) $m['submission_status']),
            !empty($m['is_active_published_galley']) ? 'yes' : 'no',
            Migrator::sanitizeCsvCell((string) $m['path']),
            0,
            Migrator::sanitizeCsvCell((string) $m['reason']),
        ]);
    }
    foreach ($report['orphanKeys'] as $o) {
        fputcsv($fp, [
            'orphan_object',
            0,
            0,
            '',
            '',
            0,
            '',
            0,
            '',
            '',
            'no',
            Migrator::sanitizeCsvCell((string) $o['key']),
            (int) $o['size'],
            'present in bucket but not referenced in OJS files table',
        ]);
    }
    fclose($fp);
    echo "\nExported full audit report to: {$csvPath}\n";
}

if (isset($opts['delete-orphans'])) {
    $dryRun = isset($opts['dry-run']);
    if ((int) $report['orphanCount'] === 0) {
        echo "\nNo orphan objects to delete.\n";
        exit(0);
    }
    if (!$dryRun && !isset($opts['yes'])) {
        echo sprintf(
            "\nWARNING: %d orphan object(s) (%s) WILL BE PERMANENTLY DELETED from the bucket.\n",
            $report['orphanCount'],
            $report['orphanFormatted']
        );
        echo 'Type "yes" to proceed, or anything else to cancel: ';
        $answer = trim((string) fgets(STDIN));
        if (strtolower($answer) !== 'yes') {
            echo "Aborted.\n";
            exit(0);
        }
    }
    $result = $auditor->deleteOrphans($dryRun);
    echo ($dryRun ? '[DRY RUN] ' : '')
        . sprintf("Deleted %d orphan object(s), reclaiming %s.\n", $result['deleted'], $result['reclaimedFormatted']);
}
