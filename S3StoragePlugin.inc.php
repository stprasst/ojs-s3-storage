<?php

/**
 * @file plugins/generic/s3Storage/S3StoragePlugin.inc.php
 *
 * Copyright (c) 2026 Stefanus Eko Prasetyo
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class S3StoragePlugin
 *
 * @ingroup plugins_generic_s3Storage
 *
 * @brief Stores OJS 3.3.x submission files in S3-compatible object storage
 *  (Amazon S3, Cloudflare R2, Wasabi, DigitalOcean Spaces, Backblaze B2, MinIO)
 *  and serves them from the bucket, freeing the web host's disk.
 *
 *  Relies on the official File::adapter, File::download, Mail::send, and
 *  ArticleSearchIndex::submissionFileChanged hooks. No core files are modified.
 *  Compatible with PHP 7.4 through PHP 8.5.
 */

use Illuminate\Database\Capsule\Manager as Capsule;

import('lib.pkp.classes.plugins.GenericPlugin');
import('lib.pkp.classes.core.JSONMessage');
require_once __DIR__ . '/classes/S3Exception.inc.php';
require_once __DIR__ . '/classes/S3Client.inc.php';
require_once __DIR__ . '/classes/S3Adapter.inc.php';
require_once __DIR__ . '/classes/MirrorAdapter.inc.php';
require_once __DIR__ . '/classes/Migrator.inc.php';
require_once __DIR__ . '/classes/StorageAuditor.inc.php';
require_once __DIR__ . '/classes/form/SettingsForm.inc.php';

class S3StoragePlugin extends GenericPlugin
{
    /** Site-level (context 0) storage configuration */
    public const SITE_CONTEXT = 0;

    /** Lifetime (seconds) of presigned redirect URLs */
    public const PRESIGNED_URL_TTL = 120;

    /** Maximum file size (bytes) downloaded into temp for optional full-text indexing (50 MiB) */
    public const MAX_FULLTEXT_INDEX_BYTES = 50 * 1024 * 1024;

    /** Maximum failed active-backup paths persisted in plugin_settings */
    public const MAX_FAILED_MIRROR_QUEUE = 500;

    /** Storage modes */
    public const MODE_DISABLED = 'disabled';
    public const MODE_BACKUP = 'backup';
    public const MODE_OFFLOAD = 'offload';

    /** Prefix marking AES-256-GCM encrypted secrets in plugin_settings */
    private const SECRET_PREFIX = 'enc:v1:';

    /** @var ?S3Client cached client for the current request */
    private ?S3Client $client = null;

    /** @var ?array cached site-level settings */
    private ?array $settingsCache = null;

    /** @var array<int, string> local file paths temporarily staged from S3 for email attachments */
    private array $stagedAttachmentFiles = [];

    /** @var bool whether cleanupStagedFiles() has been registered as a shutdown callback */
    private bool $cleanupRegistered = false;

    /** @var array<string, array{op:string,path:string,mimeType:?string,isDir:bool}> pending Active Backup ops */
    private array $pendingMirrorOps = [];

    /** @var bool whether flushMirrorQueue() has been registered on shutdown */
    private bool $mirrorShutdownRegistered = false;

    /**
     * @copydoc LazyLoadPlugin::register()
     */
    public function register($category, $path, $mainContextId = null)
    {
        $success = parent::register($category, $path, $mainContextId);
        if (!$success || !Config::getVar('general', 'installed') || defined('RUNNING_UPGRADE')) {
            return $success;
        }
        if (!$this->getEnabled($mainContextId) && !$this->getEnabled(self::SITE_CONTEXT)) {
            return $success;
        }
        // Register hourly scheduled task with AcronPlugin to auto-retry failed Active Backup items.
        HookRegistry::register('AcronPlugin::parseCronTab', [$this, 'callbackParseCronTab']);
        $mode = $this->getStorageMode();
        if ($mode === self::MODE_OFFLOAD) {
            HookRegistry::register('File::adapter', [$this, 'callbackFileAdapter']);
            HookRegistry::register('File::download', [$this, 'callbackFileDownload']);
            HookRegistry::register('Mail::send', [$this, 'callbackMailSend']);
            HookRegistry::register('ArticleSearchIndex::submissionFileChanged', [$this, 'callbackSearchIndexing']);
        } elseif ($mode === self::MODE_BACKUP) {
            // Active Backup (Mirror): local disk remains primary; only File::adapter is wrapped.
            HookRegistry::register('File::adapter', [$this, 'callbackFileAdapter']);
        }
        return $success;
    }

    /**
     * Resolve active storage mode ('disabled', 'backup', or 'offload'),
     * transparently migrating legacy offloadEnabled settings.
     */
    public function getStorageMode(): string
    {
        $mode = (string) ($this->getSetting(self::SITE_CONTEXT, 'storageMode') ?? '');
        if (in_array($mode, [self::MODE_DISABLED, self::MODE_BACKUP, self::MODE_OFFLOAD], true)) {
            return $mode;
        }
        return $this->getSetting(self::SITE_CONTEXT, 'offloadEnabled') ? self::MODE_OFFLOAD : self::MODE_DISABLED;
    }

    /**
     * @copydoc Plugin::isSitePlugin()
     */
    public function isSitePlugin()
    {
        return true;
    }

    /**
     * @copydoc Plugin::getDisplayName()
     */
    public function getDisplayName()
    {
        return __('plugins.generic.s3Storage.displayName');
    }

    /**
     * @copydoc Plugin::getDescription()
     */
    public function getDescription()
    {
        return __('plugins.generic.s3Storage.description');
    }

    /**
     * @copydoc Plugin::getActions()
     */
    public function getActions($request, $actionArgs)
    {
        $actions = parent::getActions($request, $actionArgs);
        $user = $request->getUser();
        if (!$this->getEnabled() || !$this->isSiteAdmin($user)) {
            return $actions;
        }
        $router = $request->getRouter();
        import('lib.pkp.classes.linkAction.request.AjaxModal');
        array_unshift($actions, new LinkAction(
            'settings',
            new AjaxModal(
                $router->url($request, null, null, 'manage', null, [
                    'verb' => 'settings',
                    'plugin' => $this->getName(),
                    'category' => 'generic',
                ]),
                $this->getDisplayName()
            ),
            __('manager.plugins.settings'),
            null
        ));
        return $actions;
    }

    /**
     * @copydoc Plugin::manage()
     */
    public function manage($args, $request)
    {
        $user = $request->getUser();
        if (!$this->isSiteAdmin($user)) {
            return new JSONMessage(false, __('plugins.generic.s3Storage.error.adminOnly'));
        }

        switch ($request->getUserVar('verb')) {
            case 'settings':
                $templateMgr = TemplateManager::getManager($request);
                $templateMgr->registerPlugin('function', 'plugin_url', [$this, 'smartyPluginUrl']);
                $form = new S3StorageSettingsForm($this);
                if ($request->getUserVar('save')) {
                    $form->readInputData();
                    if ($form->validate()) {
                        $form->execute();
                        import('classes.notification.NotificationManager');
                        $notificationMgr = new NotificationManager();
                        $notificationMgr->createTrivialNotification(
                            $user->getId(),
                            NOTIFICATION_TYPE_SUCCESS,
                            ['contents' => __('common.changesSaved')]
                        );
                        return new JSONMessage(true);
                    }
                } else {
                    $form->initData();
                }
                return new JSONMessage(true, $form->fetch($request));

            case 'test':
                if (!$this->checkManageCsrf($request)) {
                    return new JSONMessage(false, __('plugins.generic.s3Storage.error.csrf'));
                }
                try {
                    $client = $this->buildClientFromRequest($request);
                    $client->testConnection();
                    return new JSONMessage(true, [
                        'ok' => true,
                        'message' => __('plugins.generic.s3Storage.test.ok'),
                    ]);
                } catch (S3Exception $e) {
                    return new JSONMessage(true, [
                        'ok' => false,
                        'message' => __('plugins.generic.s3Storage.test.fail') . ' ' . $e->getMessage(),
                    ]);
                }

            case 'testCors':
                if (!$this->checkManageCsrf($request)) {
                    return new JSONMessage(false, __('plugins.generic.s3Storage.error.csrf'));
                }
                try {
                    $client = $this->buildClientFromRequest($request);
                    $probeKey = null;
                    $targetKey = null;
                    foreach ($client->iterateKeys('', 1) as $obj) {
                        $targetKey = (string) $obj['key'];
                        break;
                    }
                    if ($targetKey === null || $targetKey === '') {
                        $probeKey = '.s3storage-cors-probe-' . bin2hex(random_bytes(8)) . '.txt';
                        $stream = fopen('php://temp', 'r+b');
                        fwrite($stream, 'ping');
                        rewind($stream);
                        try {
                            $client->putObject($probeKey, $stream, 4, 'text/plain');
                        } finally {
                            if (is_resource($stream)) {
                                fclose($stream);
                            }
                        }
                        $targetKey = $probeKey;
                    }
                    $url = $client->presignedGetUrl($targetKey, 60);
                    return new JSONMessage(true, [
                        'ok' => true,
                        'url' => $url,
                        'probeKey' => $probeKey,
                    ]);
                } catch (S3Exception $e) {
                    return new JSONMessage(true, [
                        'ok' => false,
                        'message' => $e->getMessage(),
                    ]);
                }

            case 'cleanupCorsProbe':
                if (!$this->checkManageCsrf($request)) {
                    return new JSONMessage(false, __('plugins.generic.s3Storage.error.csrf'));
                }
                $probeKey = (string) $request->getUserVar('probeKey');
                if (!preg_match('/^\.s3storage-cors-probe-[a-f0-9]{16}\.txt$/', $probeKey)) {
                    return new JSONMessage(false, 'Invalid probe key.');
                }
                try {
                    $client = $this->buildClientFromRequest($request);
                    $client->deleteObject($probeKey);
                } catch (S3Exception $ignored) {
                }
                return new JSONMessage(true, ['deleted' => true]);

            case 'migrateBatch':
                if (!$this->checkManageCsrf($request)) {
                    return new JSONMessage(false, __('plugins.generic.s3Storage.error.csrf'));
                }
                if ($state = $this->runMigrationBatch()) {
                    return new JSONMessage(true, $state);
                }
                return new JSONMessage(false, __('plugins.generic.s3Storage.error.storageNotConfigured'));

            case 'migrateReset':
                if (!$this->checkManageCsrf($request)) {
                    return new JSONMessage(false, __('plugins.generic.s3Storage.error.csrf'));
                }
                $this->updateSetting(self::SITE_CONTEXT, 'migrationState', null, 'object');
                return new JSONMessage(true, ['reset' => true]);

            case 'cleanLocalBatch':
                if (!$this->checkManageCsrf($request)) {
                    return new JSONMessage(false, __('plugins.generic.s3Storage.error.csrf'));
                }
                if ($state = $this->runCleanLocalBatch()) {
                    return new JSONMessage(true, $state);
                }
                return new JSONMessage(false, __('plugins.generic.s3Storage.error.storageNotConfigured'));

            case 'cleanLocalReset':
                if (!$this->checkManageCsrf($request)) {
                    return new JSONMessage(false, __('plugins.generic.s3Storage.error.csrf'));
                }
                $this->updateSetting(self::SITE_CONTEXT, 'cleanLocalState', null, 'object');
                return new JSONMessage(true, ['reset' => true]);

            case 'restoreBatch':
                if (!$this->checkManageCsrf($request)) {
                    return new JSONMessage(false, __('plugins.generic.s3Storage.error.csrf'));
                }
                if ($state = $this->runRestoreBatch()) {
                    return new JSONMessage(true, $state);
                }
                return new JSONMessage(false, __('plugins.generic.s3Storage.error.storageNotConfigured'));

            case 'restoreReset':
                if (!$this->checkManageCsrf($request)) {
                    return new JSONMessage(false, __('plugins.generic.s3Storage.error.csrf'));
                }
                $this->updateSetting(self::SITE_CONTEXT, 'restoreState', null, 'object');
                return new JSONMessage(true, ['reset' => true]);

            case 'exportErrors':
                if (!$this->checkManageCsrf($request)) {
                    http_response_code(403);
                    exit(__('plugins.generic.s3Storage.error.csrf'));
                }
                $client = $this->getClient();
                if ($client === null) {
                    http_response_code(400);
                    exit(__('plugins.generic.s3Storage.error.storageNotConfigured'));
                }
                @set_time_limit(0);
                $auditor = new S3StorageAuditor($client, (string) Config::getVar('files', 'files_dir'));
                $state = $this->getSetting(self::SITE_CONTEXT, 'migrationState') ?: [];
                $rows = $auditor->buildErrorReportRows($state);

                while (ob_get_level() > 0) {
                    ob_end_clean();
                }
                $filename = 's3storage-errors-' . gmdate('Ymd-His') . '.csv';
                header('Content-Type: text/csv; charset=UTF-8');
                header('Content-Disposition: attachment; filename="' . $filename . '"');
                header('X-Content-Type-Options: nosniff');
                header('Cache-Control: private, no-store');

                $out = fopen('php://output', 'wb');
                fwrite($out, "\xEF\xBB\xBF");
                fputcsv($out, [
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
                    'path',
                    'reason',
                ]);
                foreach ($rows as $row) {
                    fputcsv($out, [
                        (int) $row['file_id'],
                        (int) ($row['journal_id'] ?? 0),
                        S3StorageMigrator::sanitizeCsvCell((string) ($row['journal_path'] ?? '')),
                        S3StorageMigrator::sanitizeCsvCell((string) ($row['journal_name'] ?? '')),
                        (int) $row['submission_id'],
                        S3StorageMigrator::sanitizeCsvCell((string) ($row['article_title'] ?? '')),
                        (int) $row['file_stage'],
                        S3StorageMigrator::sanitizeCsvCell((string) ($row['file_stage_name'] ?? S3StorageAuditor::stageLabel((int) $row['file_stage']))),
                        S3StorageMigrator::sanitizeCsvCell((string) $row['submission_status']),
                        !empty($row['is_active_published_galley']) ? 'yes' : 'no',
                        S3StorageMigrator::sanitizeCsvCell((string) $row['path']),
                        S3StorageMigrator::sanitizeCsvCell((string) $row['reason']),
                    ]);
                }
                fclose($out);
                exit;

            case 'storageAudit':
                if (!$this->checkManageCsrf($request)) {
                    return new JSONMessage(false, __('plugins.generic.s3Storage.error.csrf'));
                }
                $client = $this->getClient();
                if ($client === null) {
                    return new JSONMessage(false, __('plugins.generic.s3Storage.error.storageNotConfigured'));
                }
                @set_time_limit(0);
                try {
                    $auditor = new S3StorageAuditor($client, (string) Config::getVar('files', 'files_dir'));
                    return new JSONMessage(true, $auditor->audit(false));
                } catch (S3Exception $e) {
                    return new JSONMessage(false, $e->getMessage());
                }

            case 'deleteOrphans':
                if (!$this->checkManageCsrf($request)) {
                    return new JSONMessage(false, __('plugins.generic.s3Storage.error.csrf'));
                }
                $client = $this->getClient();
                if ($client === null) {
                    return new JSONMessage(false, __('plugins.generic.s3Storage.error.storageNotConfigured'));
                }
                @set_time_limit(0);
                try {
                    $auditor = new S3StorageAuditor($client, (string) Config::getVar('files', 'files_dir'));
                    return new JSONMessage(true, $auditor->deleteOrphans(false));
                } catch (S3Exception $e) {
                    return new JSONMessage(false, $e->getMessage());
                }

            case 'retryMirrorQueue':
                if (!$this->checkManageCsrf($request)) {
                    return new JSONMessage(false, __('plugins.generic.s3Storage.error.csrf'));
                }
                if ($result = $this->retryFailedMirrorQueue()) {
                    return new JSONMessage(true, $result);
                }
                return new JSONMessage(false, __('plugins.generic.s3Storage.error.storageNotConfigured'));

            case 'clearMirrorQueue':
                if (!$this->checkManageCsrf($request)) {
                    return new JSONMessage(false, __('plugins.generic.s3Storage.error.csrf'));
                }
                $this->updateSetting(self::SITE_CONTEXT, 'failedMirrorQueue', [], 'object');
                return new JSONMessage(true, ['cleared' => true]);

            case 'migrateStats':
                if (!$this->checkManageCsrf($request)) {
                    return new JSONMessage(false, __('plugins.generic.s3Storage.error.csrf'));
                }
                $state = $this->getSetting(self::SITE_CONTEXT, 'migrationState') ?: [];
                $total = (int) Capsule::table('files')->count();
                $remaining = (int) Capsule::table('files')
                    ->where('file_id', '>', (int) ($state[S3StorageMigrator::STATE_LAST_FILE_ID] ?? 0))
                    ->count();
                return new JSONMessage(true, [
                    'total' => $total,
                    'remaining' => $remaining,
                    'state' => $state,
                ]);
        }
        return parent::manage($args, $request);
    }

    //
    // Hooks
    //

    /**
     * AcronPlugin::parseCronTab — register scheduledTasks.xml so OJS 3.3's
     * AcronPlugin automatically retries failed Active Backup items once per hour.
     */
    public function callbackParseCronTab($hookName, $args)
    {
        $taskFilesPath =& $args[0];
        $taskFilesPath[] = $this->getPluginPath() . '/scheduledTasks.xml';
        return false;
    }

    /**
     * File::adapter — in 'offload' mode replaces OJS 3.3's Local adapter with
     * S3Adapter; in 'backup' mode wraps it in S3MirrorAdapter so local disk is
     * always written FIRST and new files are backed up to S3/R2 on shutdown.
     */
    public function callbackFileAdapter($hookName, $args)
    {
        $adapter =& $args[0];
        $mode = $this->getStorageMode();

        if ($mode === self::MODE_BACKUP) {
            if (!($adapter instanceof \League\Flysystem\AdapterInterface) || ($adapter instanceof S3MirrorAdapter)) {
                return false;
            }
            if ($this->getMirrorClient() === null) {
                return false;
            }
            $settings = $this->loadSettings();
            $mirrorDelete = (bool) ($settings['mirrorDelete'] ?? false);
            $adapter = new S3MirrorAdapter(
                $adapter,
                [$this, 'enqueueMirrorUpload'],
                $mirrorDelete ? [$this, 'enqueueMirrorDelete'] : null,
                $mirrorDelete
            );
            return true;
        }

        if ($mode !== self::MODE_OFFLOAD) {
            return false;
        }

        $client = $this->getClient();
        if ($client === null) {
            return false;
        }
        $adapter = new S3Adapter($client);
        return true;
    }

    public function enqueueMirrorUpload(string $path, ?string $mimeType = null): void
    {
        $norm = ltrim(str_replace('\\', '/', trim($path)), '/');
        if ($norm === '') {
            return;
        }
        $this->pendingMirrorOps[$norm] = [
            'op' => 'upload',
            'path' => $norm,
            'mimeType' => $mimeType,
            'isDir' => false,
        ];
        $this->registerMirrorShutdown();
    }

    public function enqueueMirrorDelete(string $path, bool $isDir = false): void
    {
        $norm = ltrim(str_replace('\\', '/', trim($path)), '/');
        if ($norm === '') {
            return;
        }
        $this->pendingMirrorOps[$norm] = [
            'op' => 'delete',
            'path' => $norm,
            'mimeType' => null,
            'isDir' => $isDir,
        ];
        $this->registerMirrorShutdown();
    }

    public function flushMirrorQueue(): void
    {
        if (empty($this->pendingMirrorOps)) {
            return;
        }
        $ops = $this->pendingMirrorOps;
        $this->pendingMirrorOps = [];

        if (PHP_SAPI !== 'cli' && function_exists('fastcgi_finish_request')) {
            @fastcgi_finish_request();
        }

        $client = $this->getMirrorClient();
        if ($client === null) {
            return;
        }

        $filesDirReal = realpath((string) Config::getVar('files', 'files_dir'));
        $rootNorm = $filesDirReal !== false ? rtrim(str_replace('\\', '/', $filesDirReal), '/') : '';

        $failedQueue = $this->loadFailedMirrorQueue();
        $queueDirty = false;

        foreach ($ops as $op) {
            $path = (string) $op['path'];
            if ($op['op'] === 'delete') {
                try {
                    if (!empty($op['isDir'])) {
                        $prefix = trim($path, '/') . '/';
                        if ($prefix !== '/') {
                            $batch = [];
                            foreach ($client->iterateKeys($prefix) as $obj) {
                                $batch[] = $obj['key'];
                                if (count($batch) >= S3Client::DELETE_BATCH_SIZE) {
                                    $client->deleteObjects($batch);
                                    $batch = [];
                                }
                            }
                            if (!empty($batch)) {
                                $client->deleteObjects($batch);
                            }
                        }
                    } else {
                        $client->deleteObject($path);
                    }
                    if (isset($failedQueue[$path])) {
                        unset($failedQueue[$path]);
                        $queueDirty = true;
                    }
                } catch (Throwable $e) {
                    error_log('s3Storage: mirror delete failed for "' . $path . '" (' . $e->getMessage() . ')');
                }
                continue;
            }

            if ($rootNorm === '') {
                continue;
            }
            $localPath = $this->resolveSafeFilesDirPath($rootNorm, $path);
            if ($localPath === null || !is_file($localPath)) {
                continue;
            }

            try {
                $this->uploadLocalFileToMirror($client, $path, $localPath, $op['mimeType']);
                if (isset($failedQueue[$path])) {
                    unset($failedQueue[$path]);
                    $queueDirty = true;
                }
            } catch (Throwable $e) {
                $prevAttempts = isset($failedQueue[$path]['attempts']) ? (int) $failedQueue[$path]['attempts'] : 0;
                $failedQueue[$path] = [
                    'path' => $path,
                    'error' => substr($e->getMessage(), 0, 240),
                    'attempts' => $prevAttempts + 1,
                    'lastAttempt' => gmdate('Y-m-d H:i:s') . ' UTC',
                ];
                $queueDirty = true;
                error_log('s3Storage: active backup failed for "' . $path . '" (' . $e->getMessage() . ')');
            }
        }

        if ($queueDirty) {
            $this->saveFailedMirrorQueue($failedQueue);
        }
    }

    public function retryFailedMirrorQueue(int $limit = 50): ?array
    {
        $client = $this->getMirrorClient();
        if ($client === null) {
            return null;
        }
        $filesDirReal = realpath((string) Config::getVar('files', 'files_dir'));
        $rootNorm = $filesDirReal !== false ? rtrim(str_replace('\\', '/', $filesDirReal), '/') : '';

        $failedQueue = $this->loadFailedMirrorQueue();
        $succeeded = 0;
        $failed = 0;
        $missingLocal = 0;
        $processed = 0;

        foreach (array_keys($failedQueue) as $path) {
            if ($processed >= max(1, $limit)) {
                break;
            }
            $processed++;
            $localPath = $rootNorm !== '' ? $this->resolveSafeFilesDirPath($rootNorm, (string) $path) : null;
            if ($localPath === null || !is_file($localPath)) {
                unset($failedQueue[$path]);
                $missingLocal++;
                continue;
            }
            try {
                $this->uploadLocalFileToMirror($client, (string) $path, $localPath, null);
                unset($failedQueue[$path]);
                $succeeded++;
            } catch (Throwable $e) {
                $prevAttempts = (int) ($failedQueue[$path]['attempts'] ?? 0);
                $failedQueue[$path] = [
                    'path' => (string) $path,
                    'error' => substr($e->getMessage(), 0, 240),
                    'attempts' => $prevAttempts + 1,
                    'lastAttempt' => gmdate('Y-m-d H:i:s') . ' UTC',
                ];
                $failed++;
            }
        }

        $this->saveFailedMirrorQueue($failedQueue);

        return [
            'succeeded' => $succeeded,
            'failed' => $failed,
            'missingLocal' => $missingLocal,
            'remaining' => count($failedQueue),
            'items' => array_values($failedQueue),
        ];
    }

    public function loadFailedMirrorQueue(): array
    {
        $raw = $this->getSetting(self::SITE_CONTEXT, 'failedMirrorQueue');
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $item) {
            if (is_array($item) && !empty($item['path'])) {
                $p = (string) $item['path'];
                $out[$p] = [
                    'path' => $p,
                    'error' => (string) ($item['error'] ?? ''),
                    'attempts' => (int) ($item['attempts'] ?? 1),
                    'lastAttempt' => (string) ($item['lastAttempt'] ?? ''),
                ];
            }
        }
        return $out;
    }

    private function saveFailedMirrorQueue(array $queue): void
    {
        if (count($queue) > self::MAX_FAILED_MIRROR_QUEUE) {
            $queue = array_slice($queue, -self::MAX_FAILED_MIRROR_QUEUE, null, true);
        }
        $this->updateSetting(self::SITE_CONTEXT, 'failedMirrorQueue', $queue, 'object');
    }

    private function registerMirrorShutdown(): void
    {
        if (!$this->mirrorShutdownRegistered) {
            $this->mirrorShutdownRegistered = true;
            register_shutdown_function([$this, 'flushMirrorQueue']);
        }
    }

    private function uploadLocalFileToMirror(S3Client $client, string $path, string $localPath, ?string $mimeType): void
    {
        $resolvedMime = $mimeType;
        if ($resolvedMime === null || $resolvedMime === '') {
            $row = Capsule::table('files')->where('path', $path)->first(['mimetype']);
            if ($row && !empty($row->mimetype)) {
                $resolvedMime = (string) $row->mimetype;
            }
        }
        $localSize = (int) filesize($localPath);
        $localMd5 = ($localSize < S3Client::MULTIPART_THRESHOLD) ? @md5_file($localPath) : false;
        $stream = @fopen($localPath, 'rb');
        if ($stream === false) {
            throw new S3Exception('unable to open local file for mirror backup');
        }
        try {
            $etag = $client->putObject($path, $stream, $localSize, $resolvedMime ?: 'application/octet-stream');
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
        if ($localMd5 !== false && preg_match('/^[a-f0-9]{32}$/i', $etag)
            && strtolower($etag) !== strtolower($localMd5)) {
            throw new S3Exception('ETag/MD5 checksum mismatch during mirror backup');
        }
    }

    /**
     * File::download — serve the object from S3/R2 after OJS's access checks:
     *  - presigned: HTTP 302 to a short-lived signed URL on a private bucket
     *  - redirect:  HTTP 302 to publicBaseUrl for published open-access galleys
     *  - proxy:     stream via PHP with 304 Not Modified, smart Cache-Control, & HTTP Range
     */
    public function callbackFileDownload($hookName, $args)
    {
        $firstArg = $args[0] ?? null;
        $filename =& $args[1];
        $inline = (bool) ($args[2] ?? false);
        $client = $this->getClient();
        if ($client === null) {
            return false;
        }

        // OJS 3.3 passes string $path as $args[0] (unlike OJS 3.4 which passes stdClass $file).
        $fileId = 0;
        $path = '';
        $fileMime = '';
        if (is_object($firstArg)) {
            $fileId = (int) ($firstArg->id ?? $firstArg->file_id ?? 0);
            $path = (string) ($firstArg->path ?? '');
            $fileMime = (string) ($firstArg->mimetype ?? '');
        } elseif (is_string($firstArg)) {
            $path = $firstArg;
        }

        $path = ltrim(trim($path), '/');
        if ($path === '') {
            return false;
        }

        if ($fileId <= 0 || $fileMime === '') {
            $row = Capsule::table('files')
                ->where('path', $path)
                ->first(['file_id', 'mimetype']);
            if ($row) {
                if ($fileId <= 0) {
                    $fileId = (int) $row->file_id;
                }
                if ($fileMime === '' && !empty($row->mimetype)) {
                    $fileMime = (string) $row->mimetype;
                }
            }
        }

        try {
            $head = $client->headObject($path);
        } catch (S3Exception $e) {
            error_log('s3Storage: object miss for "' . $path . '" (' . $e->getMessage() . ')');
            return false;
        }

        $settings = $this->loadSettings();
        $serveMode = (string) ($settings['serveMode'] ?: 'proxy');
        $rawMime = $fileMime !== '' ? $fileMime : (string) ($head['contentType'] ?? '');
        $mimeType = preg_replace('/[\r\n\x00-\x1f]/', '', $rawMime) ?: 'application/octet-stream';
        $disposition = $this->buildContentDisposition((string) $filename, $inline);

        if ($serveMode === 'presigned') {
            $url = $client->presignedGetUrl($path, self::PRESIGNED_URL_TTL, [
                'response-content-disposition' => $disposition,
                'response-content-type' => $mimeType,
            ]);
            header('Cache-Control: private, no-store');
            header('Location: ' . $url, true, 302);
            exit;
        }

        if ($serveMode === 'redirect'
            && !empty($settings['publicBaseUrl'])
            && $this->isValidHttpUrl((string) $settings['publicBaseUrl'])
            && $this->isPublishedGalleyFile($fileId)) {
            $baseUrl = preg_replace('/[\r\n\x00-\x1f]/', '', rtrim((string) $settings['publicBaseUrl'], '/'));
            $url = $baseUrl . '/' . $this->encodeKeyPath($client->getObjectKey($path));
            header('Location: ' . $url, true, 302);
            exit;
        }

        $totalSize = (int) $head['size'];
        $etag = preg_replace('/["\r\n\x00-\x1f]/', '', trim((string) ($head['etag'] ?? ''), '"')) ?: '';
        $lastModified = preg_replace('/[\r\n\x00-\x1f]/', '', (string) ($head['lastModified'] ?? ''));
        $isPublicGalley = $this->isPublishedGalleyFile($fileId);
        $cacheControl = $this->buildProxyCacheControl($isPublicGalley);

        if ($etag !== '' && !empty($_SERVER['HTTP_IF_NONE_MATCH'])
            && $this->ifNoneMatchMatches((string) $_SERVER['HTTP_IF_NONE_MATCH'], $etag)) {
            header('HTTP/1.1 304 Not Modified', true, 304);
            header('ETag: "' . $etag . '"');
            if ($lastModified !== '') {
                header('Last-Modified: ' . $lastModified);
            }
            header('Cache-Control: ' . $cacheControl);
            exit;
        }

        $rangeHeader = null;
        $rangeStart = 0;
        $rangeEnd = max(0, $totalSize - 1);
        $isPartial = false;
        if (!empty($_SERVER['HTTP_RANGE']) && $totalSize > 0) {
            $parsedRange = $this->parseByteRange((string) $_SERVER['HTTP_RANGE'], $totalSize);
            if ($parsedRange === false) {
                header('HTTP/1.1 416 Range Not Satisfiable', true, 416);
                header('Content-Range: bytes */' . $totalSize);
                exit;
            }
            if (is_array($parsedRange)) {
                [$rangeStart, $rangeEnd] = $parsedRange;
                $isPartial = true;
                $rangeHeader = "bytes={$rangeStart}-{$rangeEnd}";
            }
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        @set_time_limit(0);

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        if ($isPartial) {
            $contentLength = ($rangeEnd - $rangeStart) + 1;
            header('HTTP/1.1 206 Partial Content', true, 206);
            header("Content-Range: bytes {$rangeStart}-{$rangeEnd}/{$totalSize}");
            header('Content-Length: ' . $contentLength);
        } else {
            header('Content-Length: ' . $totalSize);
        }
        header('Content-Type: ' . $mimeType);
        header('X-Content-Type-Options: nosniff');
        header('Accept-Ranges: bytes');
        header('Content-Disposition: ' . $disposition);
        if ($etag !== '') {
            header('ETag: "' . $etag . '"');
        }
        if ($lastModified !== '') {
            header('Last-Modified: ' . $lastModified);
        }
        header('Cache-Control: ' . $cacheControl);
        if ($isPublicGalley) {
            header('Pragma: public');
        }
        $client->passthroughObject($path, $rangeHeader);
        exit;
    }

    /**
     * Mail::send — stage any offloaded files_dir email attachments from S3
     * right before OJS 3.3's Mail::send() reads them from disk, and clean up
     * the temporary copies at request shutdown.
     */
    public function callbackMailSend($hookName, $args)
    {
        $mail = $args[0] ?? null;
        if (!is_object($mail) || !method_exists($mail, 'getAttachments')) {
            return false;
        }
        $attachments = $mail->getAttachments();
        if (empty($attachments) || !is_array($attachments)) {
            return false;
        }

        $filesDirReal = realpath((string) Config::getVar('files', 'files_dir'));
        if ($filesDirReal === false) {
            return false;
        }
        $rootNorm = rtrim(str_replace('\\', '/', $filesDirReal), '/');
        $rootPrefix = $rootNorm . '/';
        $client = null;

        foreach ($attachments as $attachment) {
            $attachPath = is_array($attachment) ? (string) ($attachment['pathname'] ?? '') : '';
            if ($attachPath === '' || is_file($attachPath)) {
                continue;
            }
            $normAttach = str_replace('\\', '/', $attachPath);
            if (strncmp($normAttach, $rootPrefix, strlen($rootPrefix)) !== 0) {
                continue;
            }
            $relPath = substr($normAttach, strlen($rootPrefix));
            $safeLocal = $this->resolveSafeFilesDirPath($rootNorm, $relPath);
            if ($safeLocal === null || is_file($safeLocal)) {
                continue;
            }
            // Verify this relative path actually belongs to an indexed OJS file row.
            $existsInDb = Capsule::table('files')->where('path', $relPath)->exists();
            if (!$existsInDb) {
                continue;
            }
            if ($client === null) {
                $client = $this->getClient();
                if ($client === null) {
                    return false;
                }
            }
            $this->stageObjectLocally($client, $relPath, $safeLocal);
        }
        return false;
    }

    /**
     * Remove any temporary local files staged for email attachments.
     */
    public function cleanupStagedFiles(): void
    {
        if (empty($this->stagedAttachmentFiles)) {
            return;
        }
        $files = $this->stagedAttachmentFiles;
        $this->stagedAttachmentFiles = [];

        $filesDirReal = realpath((string) Config::getVar('files', 'files_dir'));
        if ($filesDirReal === false) {
            return;
        }
        $rootNorm = rtrim(str_replace('\\', '/', $filesDirReal), '/');
        $rootPrefix = $rootNorm . '/';

        foreach ($files as $stagedPath) {
            $norm = str_replace('\\', '/', $stagedPath);
            if (strncmp($norm, $rootPrefix, strlen($rootPrefix)) !== 0) {
                continue;
            }
            if (is_file($norm)) {
                @unlink($norm);
            }
            $dir = dirname($norm);
            while (strncmp($dir, $rootPrefix, strlen($rootPrefix)) === 0 && $dir !== $rootNorm) {
                if (!@rmdir($dir)) {
                    break;
                }
                $dir = dirname($dir);
            }
        }
    }

    /**
     * ArticleSearchIndex::submissionFileChanged — skips full-text indexing by
     * default, or streams supported files (<= 50 MiB) into sys_get_temp_dir()
     * when fullTextIndexing is enabled and cleans up immediately per file.
     */
    public function callbackSearchIndexing($hookName, $args)
    {
        $settings = $this->loadSettings();
        if (empty($settings['fullTextIndexing'])) {
            return true;
        }

        $articleId = (int) ($args[0] ?? 0);
        $type = (int) ($args[1] ?? 0);
        $submissionFileId = (int) ($args[2] ?? 0);
        if ($articleId <= 0 || $submissionFileId <= 0) {
            return true;
        }

        $row = Capsule::table('submission_files as sf')
            ->join('files as f', 'f.file_id', '=', 'sf.file_id')
            ->where('sf.submission_file_id', $submissionFileId)
            ->first(['f.path', 'f.mimetype']);
        if (!$row || empty($row->path)) {
            return true;
        }

        $path = (string) $row->path;
        $mimeType = (string) ($row->mimetype ?: 'application/octet-stream');

        import('lib.pkp.classes.search.SearchFileParser');
        if (SearchFileParser::fromFileType($mimeType, __FILE__) === null) {
            return true;
        }

        $client = $this->getClient();
        if ($client === null) {
            return true;
        }

        try {
            $head = $client->headObject($path);
            if ((int) $head['size'] > self::MAX_FULLTEXT_INDEX_BYTES) {
                return true;
            }
        } catch (S3Exception $e) {
            return true;
        }

        $tmpPath = @tempnam(sys_get_temp_dir(), 'ojs_s3_idx_');
        if ($tmpPath === false) {
            error_log('s3Storage: unable to create temp file for full-text indexing.');
            return true;
        }

        try {
            $fp = @fopen($tmpPath, 'wb');
            if ($fp === false) {
                return true;
            }
            try {
                $client->getObject($path, $fp);
            } finally {
                if (is_resource($fp)) {
                    fclose($fp);
                }
            }

            $parser = SearchFileParser::fromFileType($mimeType, $tmpPath);
            if ($parser === null) {
                return true;
            }

            $parser->open();
            try {
                import('lib.pkp.classes.search.SubmissionSearchIndex');
                /** @var ArticleSearchDAO $searchDao */
                $searchDao = DAORegistry::getDAO('ArticleSearchDAO');
                $objectId = $searchDao->insertObject($articleId, $type, $submissionFileId);
                do {
                    for ($buffer = ''; ($chunk = $parser->read()) !== false && strlen($buffer .= $chunk) < 81920;);
                    if ($buffer !== '') {
                        $keywords = SubmissionSearchIndex::filterKeywords($buffer);
                        $searchDao->insertObjectKeywords($objectId, $keywords);
                    }
                } while ($chunk !== false);
            } finally {
                $parser->close();
            }
        } catch (Throwable $e) {
            error_log('s3Storage: full-text indexing failed for "' . $path . '" (' . $e->getMessage() . ')');
        } finally {
            @unlink($tmpPath);
        }

        return true;
    }

    //
    // Public helpers
    //

    public function loadSettings(): array
    {
        if ($this->settingsCache === null) {
            $names = [
                'endpoint', 'region', 'bucket', 'accessKeyId', 'secretAccessKey',
                'usePathStyle', 'keyPrefix', 'storageMode', 'offloadEnabled',
                'mirrorDelete', 'mirrorTimeout', 'mirrorRetries', 'serveMode',
                'publicBaseUrl', 'fullTextIndexing', 'deleteLocalAfterUpload',
                'migrateBatchSize', 'verifySsl',
            ];
            $this->settingsCache = [];
            foreach ($names as $name) {
                $val = $this->getSetting(self::SITE_CONTEXT, $name);
                if ($name === 'secretAccessKey' && is_string($val) && $val !== '') {
                    $val = $this->decryptSecret($val);
                }
                $this->settingsCache[$name] = $val;
            }
            if (!in_array((string) ($this->settingsCache['storageMode'] ?? ''), [self::MODE_DISABLED, self::MODE_BACKUP, self::MODE_OFFLOAD], true)) {
                $this->settingsCache['storageMode'] = !empty($this->settingsCache['offloadEnabled'])
                    ? self::MODE_OFFLOAD
                    : self::MODE_DISABLED;
            }
        }
        return $this->settingsCache;
    }

    public function clearSettingsCache(): void
    {
        $this->settingsCache = null;
        $this->client = null;
    }

    public function encryptSecret(string $plaintext): string
    {
        if ($plaintext === '' || strncmp($plaintext, self::SECRET_PREFIX, strlen(self::SECRET_PREFIX)) === 0) {
            return $plaintext;
        }
        $key = $this->deriveEncryptionKey();
        if ($key === null) {
            return $plaintext;
        }
        $iv = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt(
            $plaintext,
            'aes-256-gcm',
            $key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            's3Storage:v1'
        );
        if ($ciphertext === false || strlen($tag) !== 16) {
            return $plaintext;
        }
        return self::SECRET_PREFIX . base64_encode($iv . $tag . $ciphertext);
    }

    public function decryptSecret(string $stored): string
    {
        if ($stored === '' || strncmp($stored, self::SECRET_PREFIX, strlen(self::SECRET_PREFIX)) !== 0) {
            return $stored;
        }
        $key = $this->deriveEncryptionKey();
        if ($key === null) {
            error_log('s3Storage: unable to decrypt secretAccessKey (OpenSSL or security salt unavailable).');
            return '';
        }
        $raw = base64_decode(substr($stored, strlen(self::SECRET_PREFIX)), true);
        if ($raw === false || strlen($raw) < 28) {
            error_log('s3Storage: corrupted encrypted secretAccessKey payload.');
            return '';
        }
        $iv = substr($raw, 0, 12);
        $tag = substr($raw, 12, 16);
        $ciphertext = substr($raw, 28);
        $plaintext = openssl_decrypt(
            $ciphertext,
            'aes-256-gcm',
            $key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            's3Storage:v1'
        );
        if ($plaintext === false) {
            error_log('s3Storage: failed to authenticate/decrypt secretAccessKey (did config.inc.php security salt change?).');
            return '';
        }
        return $plaintext;
    }

    public function getClient(): ?S3Client
    {
        if ($this->client !== null) {
            return $this->client;
        }
        $s = $this->loadSettings();
        if (empty($s['endpoint']) || empty($s['bucket']) || empty($s['accessKeyId']) || empty($s['secretAccessKey'])) {
            return null;
        }
        $this->client = new S3Client([
            'endpoint' => (string) $s['endpoint'],
            'region' => (string) ($s['region'] ?: 'auto'),
            'bucket' => (string) $s['bucket'],
            'accessKeyId' => (string) $s['accessKeyId'],
            'secretAccessKey' => (string) $s['secretAccessKey'],
            'usePathStyle' => (bool) ($s['usePathStyle'] ?? true),
            'keyPrefix' => (string) ($s['keyPrefix'] ?? ''),
            'verifySsl' => (bool) ($s['verifySsl'] ?? true),
        ]);
        return $this->client;
    }

    public function getMirrorClient(): ?S3Client
    {
        $s = $this->loadSettings();
        if (empty($s['endpoint']) || empty($s['bucket']) || empty($s['accessKeyId']) || empty($s['secretAccessKey'])) {
            return null;
        }
        $timeout = max(5, min(120, (int) ($s['mirrorTimeout'] ?? 20)));
        $maxRetries = max(0, min(5, (int) ($s['mirrorRetries'] ?? 2)));
        return new S3Client([
            'endpoint' => (string) $s['endpoint'],
            'region' => (string) ($s['region'] ?: 'auto'),
            'bucket' => (string) $s['bucket'],
            'accessKeyId' => (string) $s['accessKeyId'],
            'secretAccessKey' => (string) $s['secretAccessKey'],
            'usePathStyle' => (bool) ($s['usePathStyle'] ?? true),
            'keyPrefix' => (string) ($s['keyPrefix'] ?? ''),
            'timeout' => $timeout,
            'maxRetries' => $maxRetries,
            'verifySsl' => (bool) ($s['verifySsl'] ?? true),
        ]);
    }

    public function runMigrationBatch(): ?array
    {
        $client = $this->getClient();
        if ($client === null) {
            return null;
        }
        $state = $this->getSetting(self::SITE_CONTEXT, 'migrationState') ?: [];
        $settings = $this->loadSettings();
        $migrator = new S3StorageMigrator(
            $client,
            (string) Config::getVar('files', 'files_dir'),
            (bool) ($settings['deleteLocalAfterUpload'] ?? false)
        );
        $batch = max(1, min(S3StorageSettingsForm::MAX_BATCH_SIZE, (int) ($settings['migrateBatchSize'] ?? 25)));
        $state = $migrator->processBatch($state, $batch);
        unset($state['batchProcessed']);
        $this->updateSetting(self::SITE_CONTEXT, 'migrationState', $state, 'object');
        return $state;
    }

    public function runCleanLocalBatch(): ?array
    {
        $client = $this->getClient();
        if ($client === null) {
            return null;
        }
        $state = $this->getSetting(self::SITE_CONTEXT, 'cleanLocalState') ?: [];
        $settings = $this->loadSettings();
        $migrator = new S3StorageMigrator($client, (string) Config::getVar('files', 'files_dir'), true);
        $batch = max(1, min(S3StorageSettingsForm::MAX_BATCH_SIZE, (int) ($settings['migrateBatchSize'] ?? 25)));
        $state = $migrator->cleanLocalBatch($state, $batch);
        unset($state['batchProcessed']);
        $this->updateSetting(self::SITE_CONTEXT, 'cleanLocalState', $state, 'object');
        return $state;
    }

    public function runRestoreBatch(): ?array
    {
        $client = $this->getClient();
        if ($client === null) {
            return null;
        }
        $state = $this->getSetting(self::SITE_CONTEXT, 'restoreState') ?: [];
        $settings = $this->loadSettings();
        $migrator = new S3StorageMigrator($client, (string) Config::getVar('files', 'files_dir'), false);
        $batch = max(1, min(S3StorageSettingsForm::MAX_BATCH_SIZE, (int) ($settings['migrateBatchSize'] ?? 25)));
        $state = $migrator->restoreBatch($state, $batch);
        unset($state['batchProcessed']);
        $this->updateSetting(self::SITE_CONTEXT, 'restoreState', $state, 'object');
        return $state;
    }

    public static function buildCorsPolicyJson(string $origin): string
    {
        $policy = [[
            'AllowedOrigins' => [$origin],
            'AllowedMethods' => ['GET', 'HEAD'],
            'AllowedHeaders' => ['Range', 'If-None-Match', 'If-Modified-Since', 'Content-Type'],
            'ExposeHeaders' => ['Accept-Ranges', 'Content-Encoding', 'Content-Length', 'Content-Range', 'ETag'],
            'MaxAgeSeconds' => 3600,
        ]];
        return (string) json_encode($policy, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    private function buildClientFromRequest($request): S3Client
    {
        $secret = trim((string) $request->getUserVar('s3_secretAccessKey'));
        if ($secret === '') {
            $secret = (string) ($this->loadSettings()['secretAccessKey'] ?? '');
        }
        return new S3Client([
            'endpoint' => (string) $request->getUserVar('s3_endpoint'),
            'region' => (string) $request->getUserVar('s3_region'),
            'bucket' => (string) $request->getUserVar('s3_bucket'),
            'accessKeyId' => (string) $request->getUserVar('s3_accessKeyId'),
            'secretAccessKey' => $secret,
            'usePathStyle' => (bool) $request->getUserVar('s3_usePathStyle'),
            'keyPrefix' => (string) $request->getUserVar('s3_keyPrefix'),
            'verifySsl' => (bool) $request->getUserVar('s3_verifySsl'),
        ]);
    }

    //
    // Internals
    //

    private function isSiteAdmin($user): bool
    {
        if (!$user || !method_exists($user, 'hasRole')) {
            return false;
        }
        $adminRole = defined('ROLE_ID_SITE_ADMIN') ? ROLE_ID_SITE_ADMIN : 0x00000001;
        $siteContext = defined('CONTEXT_ID_NONE') ? CONTEXT_ID_NONE : 0;
        return (bool) $user->hasRole([$adminRole], $siteContext);
    }

    private function isPublishedGalleyFile(int $fileId): bool
    {
        if ($fileId <= 0) {
            return false;
        }
        $published = defined('STATUS_PUBLISHED') ? STATUS_PUBLISHED : 3;
        $openMode = (string) (defined('PUBLISHING_MODE_OPEN') ? PUBLISHING_MODE_OPEN : 0);
        $proofStage = defined('SUBMISSION_FILE_PROOF') ? SUBMISSION_FILE_PROOF : 10;
        $depStage = defined('SUBMISSION_FILE_DEPENDENT') ? SUBMISSION_FILE_DEPENDENT : 17;
        $assocSubFile = defined('ASSOC_TYPE_SUBMISSION_FILE') ? ASSOC_TYPE_SUBMISSION_FILE : 515;

        $isDirectGalley = Capsule::table('submission_files as sf')
            ->join('publication_galleys as pg', 'pg.submission_file_id', '=', 'sf.submission_file_id')
            ->join('publications as p', 'p.publication_id', '=', 'pg.publication_id')
            ->join('submissions as s', 's.submission_id', '=', 'p.submission_id')
            ->leftJoin('journal_settings as js', function ($join) {
                $join->on('js.journal_id', '=', 's.context_id')
                    ->where('js.setting_name', '=', 'publishingMode');
            })
            ->where('sf.file_id', $fileId)
            ->where('sf.file_stage', $proofStage)
            ->where('p.status', $published)
            ->where('s.status', $published)
            ->where(function ($q) use ($openMode) {
                $q->whereNull('js.setting_value')
                    ->orWhere('js.setting_value', '=', $openMode);
            })
            ->exists();

        if ($isDirectGalley) {
            return true;
        }

        return (bool) Capsule::table('submission_files as dep')
            ->join('publication_galleys as pg', 'pg.submission_file_id', '=', 'dep.assoc_id')
            ->join('publications as p', 'p.publication_id', '=', 'pg.publication_id')
            ->join('submissions as s', 's.submission_id', '=', 'p.submission_id')
            ->leftJoin('journal_settings as js', function ($join) {
                $join->on('js.journal_id', '=', 's.context_id')
                    ->where('js.setting_name', '=', 'publishingMode');
            })
            ->where('dep.file_id', $fileId)
            ->where('dep.file_stage', $depStage)
            ->where('dep.assoc_type', $assocSubFile)
            ->where('p.status', $published)
            ->where('s.status', $published)
            ->where(function ($q) use ($openMode) {
                $q->whereNull('js.setting_value')
                    ->orWhere('js.setting_value', '=', $openMode);
            })
            ->exists();
    }

    private function buildProxyCacheControl(bool $isPublicGalley): string
    {
        return $isPublicGalley
            ? 'public, max-age=3600, stale-while-revalidate=86400'
            : 'private, no-store';
    }

    private function buildContentDisposition(string $filename, bool $inline): string
    {
        $disposition = $inline ? 'inline' : 'attachment';
        $safeAscii = preg_replace('/[^A-Za-z0-9._-]/', '_', $filename) ?: 'file';
        $encodedUtf8 = rawurlencode($filename);
        return "{$disposition}; filename=\"{$safeAscii}\"; filename*=UTF-8''{$encodedUtf8}";
    }

    private function ifNoneMatchMatches(string $header, string $etag): bool
    {
        $header = trim($header);
        if ($header === '*') {
            return true;
        }
        foreach (explode(',', $header) as $candidate) {
            $clean = trim($candidate);
            if (strncmp($clean, 'W/', 2) === 0) {
                $clean = substr($clean, 2);
            }
            $clean = trim($clean, '"');
            if ($clean !== '' && hash_equals($etag, $clean)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return array|false|null
     */
    private function parseByteRange(string $rangeHeader, int $totalSize)
    {
        if (!preg_match('/^\s*bytes\s*=\s*(\d*)-(\d*)\s*$/i', $rangeHeader, $m)) {
            return null;
        }
        $startStr = $m[1];
        $endStr = $m[2];
        if ($startStr === '' && $endStr === '') {
            return false;
        }
        if ($startStr === '') {
            $suffix = (int) $endStr;
            if ($suffix <= 0) {
                return false;
            }
            $start = max(0, $totalSize - $suffix);
            $end = $totalSize - 1;
        } else {
            $start = (int) $startStr;
            $end = ($endStr === '') ? ($totalSize - 1) : min((int) $endStr, $totalSize - 1);
            if ($start >= $totalSize || $start > $end) {
                return false;
            }
        }
        return [$start, $end];
    }

    private function encodeKeyPath(string $path): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $path)));
    }

    private function checkManageCsrf($request): bool
    {
        if (!$request->isPost()) {
            return false;
        }
        $token = (string) $request->getUserVar('csrfToken');
        $expected = (string) $request->getSession()->getCSRFToken();
        return $token !== '' && $expected !== '' && hash_equals($expected, $token);
    }

    private function isValidHttpUrl(string $url): bool
    {
        if ($url === '' || preg_match('/[\s\x00-\x1f]/', $url)) {
            return false;
        }
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        return in_array($scheme, ['http', 'https'], true) && !empty($parts['host']);
    }

    private function stageObjectLocally(S3Client $client, string $objectKey, string $localPath): bool
    {
        $dir = dirname($localPath);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            error_log('s3Storage: unable to create staging directory "' . $dir . '" for email attachment.');
            return false;
        }

        $tmpPath = $localPath . '.s3tmp.' . bin2hex(random_bytes(6));
        $fp = @fopen($tmpPath, 'wb');
        if ($fp === false) {
            error_log('s3Storage: unable to open staging file "' . $tmpPath . '" for email attachment.');
            return false;
        }

        try {
            $client->getObject($objectKey, $fp);
        } catch (S3Exception $e) {
            if (is_resource($fp)) {
                fclose($fp);
            }
            @unlink($tmpPath);
            error_log('s3Storage: failed to stage email attachment "' . $objectKey . '" (' . $e->getMessage() . ')');
            return false;
        }

        if (is_resource($fp)) {
            fclose($fp);
        }

        if (!@rename($tmpPath, $localPath)) {
            @unlink($tmpPath);
            error_log('s3Storage: failed to move staged email attachment into place at "' . $localPath . '".');
            return false;
        }

        $this->stagedAttachmentFiles[] = $localPath;
        if (!$this->cleanupRegistered) {
            $this->cleanupRegistered = true;
            register_shutdown_function([$this, 'cleanupStagedFiles']);
        }
        return true;
    }

    private function resolveSafeFilesDirPath(string $rootNorm, string $path): ?string
    {
        if ($path === '' || strpos($path, "\0") !== false || preg_match('#(^|[/\\\\])\.\.([/\\\\]|$)#', $path)) {
            return null;
        }
        $rel = ltrim(str_replace('\\', '/', $path), '/');
        if ($rel === '' || preg_match('#^[A-Za-z]:#', $rel)) {
            return null;
        }
        $candidate = $rootNorm . '/' . $rel;
        $rootPrefix = $rootNorm . '/';
        if (file_exists($candidate) || is_link($candidate)) {
            $real = realpath($candidate);
            if ($real === false) {
                return null;
            }
            $realNorm = str_replace('\\', '/', $real);
            return strncmp($realNorm, $rootPrefix, strlen($rootPrefix)) === 0 ? $realNorm : null;
        }
        $ancestor = dirname($candidate);
        while ($ancestor !== $rootNorm && strncmp($ancestor, $rootPrefix, strlen($rootPrefix)) === 0 && !file_exists($ancestor)) {
            $ancestor = dirname($ancestor);
        }
        $ancestorReal = realpath($ancestor);
        if ($ancestorReal === false) {
            return null;
        }
        $ancestorNorm = rtrim(str_replace('\\', '/', $ancestorReal), '/');
        if ($ancestorNorm !== $rootNorm && strncmp($ancestorNorm, $rootPrefix, strlen($rootPrefix)) !== 0) {
            return null;
        }
        return $candidate;
    }

    private function deriveEncryptionKey(): ?string
    {
        if (!function_exists('openssl_encrypt') || !in_array('aes-256-gcm', openssl_get_cipher_methods(), true)) {
            return null;
        }
        $salt = (string) Config::getVar('security', 'salt', '');
        if ($salt === '' || $salt === 'YouMustSetASecretKeyHere!!') {
            $salt = (string) Config::getVar('security', 'api_key_secret', '');
            if ($salt === '') {
                return null;
            }
        }
        return hash_hmac('sha256', 's3Storage:secretAccessKey:v1', $salt, true);
    }
}
