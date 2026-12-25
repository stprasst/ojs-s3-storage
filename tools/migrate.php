#!/usr/bin/env php
<?php

/**
 * @file plugins/generic/s3Storage/tools/migrate.php
 *
 * Copyright (c) 2026 Stefanus Eko Prasetyo
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief CLI migrator for moving existing OJS submission files into S3/R2
 *  without browser or web-server timeouts. Shares state with the web UI panel.
 *
 * Usage:
 *   php plugins/generic/s3Storage/tools/migrate.php [options]
 *
 * Options:
 *   --batch=N          Files per batch (default: plugin setting or 50, max 500)
 *   --delete-local     Delete verified local copies after upload (prompts for confirmation)
 *   --no-delete-local  Keep local copies even if enabled in plugin settings
 *   --no-preindex      Skip ListObjectsV2 pre-index (use per-file HEAD instead)
 *   --yes              Skip interactive confirmation prompt for --delete-local
 *   --dry-run          Preview what would be uploaded/deleted without modifying anything
 *   --reset            Reset migration cursor to 0 before running
 *   --status           Show current migration progress and exit
 *   --help             Show this help message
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
    'batch::',
    'delete-local',
    'no-delete-local',
    'no-preindex',
    'yes',
    'dry-run',
    'reset',
    'status',
    'help',
]);

if (isset($opts['help'])) {
    echo <<<'HELP'
OJS S3 Object Storage — CLI Migrator

Usage:
  php plugins/generic/s3Storage/tools/migrate.php [options]

Options:
  --batch=N          Files per batch (default: plugin setting or 50, max 500)
  --delete-local     Delete verified local copies after upload (asks confirmation)
  --no-delete-local  Keep local copies even if enabled in plugin settings
  --no-preindex      Skip ListObjectsV2 pre-index (use per-file HEAD instead)
  --yes              Skip confirmation prompt when deleting local files
  --dry-run          Simulate migration without uploading or deleting any files
  --reset            Reset saved migration progress before starting
  --status           Display current progress and exit
  --help             Show this help message

HELP;
    exit(0);
}

chdir($ojsRoot);
define('INDEX_FILE_LOCATION', $ojsRoot . '/index.php');
require_once $ojsRoot . '/lib/pkp/includes/bootstrap.php';

use APP\plugins\generic\s3Storage\classes\form\SettingsForm;
use APP\plugins\generic\s3Storage\classes\Migrator;
use APP\plugins\generic\s3Storage\S3StoragePlugin;
use PKP\config\Config;

$plugin = new S3StoragePlugin();
$plugin->register('generic', 'plugins/generic/s3Storage', S3StoragePlugin::SITE_CONTEXT);

$client = $plugin->getClient();
if ($client === null) {
    fwrite(STDERR, "Error: S3 storage bucket is not configured yet. Configure it in OJS Admin -> Plugins -> S3 Object Storage -> Settings first.\n");
    exit(1);
}

$settings = $plugin->loadSettings();
$filesDir = (string) Config::getVar('files', 'files_dir');
$dryRun = isset($opts['dry-run']);

$deleteLocal = (bool) ($settings['deleteLocalAfterUpload'] ?? false);
if (isset($opts['delete-local'])) {
    $deleteLocal = true;
}
if (isset($opts['no-delete-local'])) {
    $deleteLocal = false;
}

$batchSize = isset($opts['batch'])
    ? max(1, min(SettingsForm::MAX_BATCH_SIZE, (int) $opts['batch']))
    : max(1, min(SettingsForm::MAX_BATCH_SIZE, (int) ($settings['migrateBatchSize'] ?? 50)));

if (isset($opts['reset'])) {
    if (!$dryRun) {
        $plugin->updateSetting(S3StoragePlugin::SITE_CONTEXT, 'migrationState', null, 'object');
    }
    echo "Migration progress reset.\n";
}

$state = $plugin->getSetting(S3StoragePlugin::SITE_CONTEXT, 'migrationState') ?: [];
if (isset($opts['reset']) && $dryRun) {
    $state = [];
}

$migrator = new Migrator($client, $filesDir, $deleteLocal, $dryRun);
$progress = $migrator->getProgress($state);

if (isset($opts['status'])) {
    $done = max(0, $progress['total'] - $progress['remaining']);
    $pct = $progress['total'] > 0 ? round($done * 100 / $progress['total'], 1) : 100.0;
    echo "Progress:      {$done} / {$progress['total']} ({$pct}%)\n";
    echo "Last file_id:  " . (int) ($state[Migrator::STATE_LAST_FILE_ID] ?? 0) . "\n";
    echo "Uploaded:      " . (int) ($state[Migrator::STATE_UPLOADED] ?? 0) . "\n";
    echo "Already cloud: " . (int) ($state[Migrator::STATE_IN_CLOUD] ?? 0) . "\n";
    echo "Local deleted: " . (int) ($state[Migrator::STATE_LOCAL_DELETED] ?? 0) . "\n";
    echo "Errors:        " . (int) ($state[Migrator::STATE_ERROR_COUNT] ?? count((array) ($state[Migrator::STATE_ERRORS] ?? []))) . "\n";
    exit(0);
}

if ($progress['remaining'] === 0) {
    echo "All {$progress['total']} files have already been processed. Use --reset to run again.\n";
    exit(0);
}

if ($deleteLocal && !$dryRun && !isset($opts['yes'])) {
    echo "WARNING: Verified local copies in \"{$filesDir}\" WILL BE PERMANENTLY DELETED.\n";
    echo "Make sure you have a verified backup first.\n";
    echo 'Type "yes" to proceed, or anything else to cancel: ';
    $answer = trim((string) fgets(STDIN));
    if (strtolower($answer) !== 'yes') {
        echo "Aborted.\n";
        exit(0);
    }
}

if (!isset($opts['no-preindex'])) {
    $t0 = microtime(true);
    echo "Pre-indexing remote bucket via ListObjectsV2... ";
    try {
        $indexed = $migrator->preIndexRemote();
        echo sprintf("%d object(s) indexed in %.2fs.\n", $indexed, microtime(true) - $t0);
    } catch (\Throwable $e) {
        echo "skipped (" . $e->getMessage() . "), falling back to per-file HEAD.\n";
    }
}

echo ($dryRun ? '[DRY RUN] ' : '') . "Starting migration (batch={$batchSize}, deleteLocal=" . ($deleteLocal ? 'yes' : 'no') . ", remaining={$progress['remaining']}/{$progress['total']})...\n";

$started = microtime(true);
while (true) {
    $state = $migrator->processBatch($state, $batchSize);
    $p = $state['progress'] ?? $migrator->getProgress($state);
    $done = max(0, $p['total'] - $p['remaining']);
    $pct = $p['total'] > 0 ? round($done * 100 / $p['total'], 1) : 100.0;
    $errCount = (int) ($state[Migrator::STATE_ERROR_COUNT] ?? count((array) ($state[Migrator::STATE_ERRORS] ?? [])));

    unset($state['batchProcessed']);
    if (!$dryRun) {
        $plugin->updateSetting(S3StoragePlugin::SITE_CONTEXT, 'migrationState', $state, 'object');
    }

    echo sprintf(
        "\r  %d / %d (%.1f%%) | uploaded: %d | in-cloud: %d | deleted: %d | errors: %d   ",
        $done,
        $p['total'],
        $pct,
        (int) $state[Migrator::STATE_UPLOADED],
        (int) $state[Migrator::STATE_IN_CLOUD],
        (int) $state[Migrator::STATE_LOCAL_DELETED],
        $errCount
    );

    if (!empty($state[Migrator::STATE_FINISHED]) || $p['remaining'] === 0) {
        break;
    }
}

$elapsed = round(microtime(true) - $started, 2);
echo "\n" . ($dryRun ? '[DRY RUN] ' : '') . "Done in {$elapsed}s.\n";

if (!empty($state[Migrator::STATE_ERRORS])) {
    echo "\nFirst " . min(20, count($state[Migrator::STATE_ERRORS])) . " error(s):\n";
    foreach (array_slice($state[Migrator::STATE_ERRORS], 0, 20) as $err) {
        echo '  - ' . implode(' — ', $err) . "\n";
    }
}
