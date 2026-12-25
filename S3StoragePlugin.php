<?php

/**
 * @file plugins/generic/s3Storage/S3StoragePlugin.php
 *
 * Copyright (c) 2026 Stefanus Eko Prasetyo
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class S3StoragePlugin
 *
 * @ingroup plugins_generic_s3Storage
 *
 * @brief Stores OJS submission files in S3-compatible object storage
 *  (Cloudflare R2, AWS S3, Wasabi, DigitalOcean Spaces, MinIO, ...) and
 *  serves them from the bucket, freeing the web host's disk.
 *
 *  Relies on the official File::adapter hook to replace OJS's local
 *  Flysystem adapter and on the File::download hook to serve requests.
 *  No core files are modified.
 */

namespace APP\plugins\generic\s3Storage;

use APP\core\Application;
use APP\journal\Journal;
use APP\notification\NotificationManager;
use APP\plugins\generic\s3Storage\classes\form\SettingsForm;
use APP\plugins\generic\s3Storage\classes\Migrator;
use APP\plugins\generic\s3Storage\classes\MirrorAdapter;
use APP\plugins\generic\s3Storage\classes\S3Adapter;
use APP\plugins\generic\s3Storage\classes\S3Client;
use APP\plugins\generic\s3Storage\classes\S3Exception;
use APP\plugins\generic\s3Storage\classes\StorageAuditor;
use APP\plugins\generic\s3Storage\classes\tasks\MirrorRetryTask;
use APP\template\TemplateManager;
use Illuminate\Support\Facades\DB;
use League\Flysystem\FilesystemAdapter;
use PKP\config\Config;
use PKP\core\JSONMessage;
use PKP\db\DAORegistry;
use PKP\linkAction\LinkAction;
use PKP\linkAction\request\AjaxModal;
use PKP\mail\Mailable;
use PKP\notification\Notification;
use PKP\plugins\GenericPlugin;
use PKP\plugins\Hook;
use PKP\plugins\interfaces\HasTaskScheduler;
use PKP\scheduledTask\PKPScheduler;
use PKP\search\SearchFileParser;
use PKP\search\SubmissionSearchIndex;
use PKP\security\Role;
use PKP\submission\PKPSubmission;
use PKP\submissionFile\SubmissionFile;

class S3StoragePlugin extends GenericPlugin implements HasTaskScheduler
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

    /** @var array<string, array{op:string,path:string,mimeType:?string,isDir:bool}> pending Active Backup ops flushed on shutdown */
    private array $pendingMirrorOps = [];

    /** @var bool whether flushMirrorQueue() has been registered as a shutdown callback */
    private bool $mirrorShutdownRegistered = false;

    /**
     * @copydoc LazyLoadPlugin::register()
     */
    public function register($category, $path, $mainContextId = null)
    {
        $success = parent::register($category, $path, $mainContextId);
        if (!$success || Application::isUnderMaintenance()) {
            return $success;
        }
        if (!$this->getEnabled($mainContextId) && !$this->getEnabled(self::SITE_CONTEXT)) {
            return $success;
        }
        $mode = $this->getStorageMode();
        if ($mode === self::MODE_OFFLOAD) {
            Hook::add('File::adapter', [$this, 'callbackFileAdapter']);
            Hook::add('File::download', [$this, 'callbackFileDownload']);
            // Stage offloaded submission files locally just-in-time when an
            // editor attaches them to a decision email, then clean up at shutdown.
            Hook::add('Decision::validate', [$this, 'callbackDecisionValidate']);
            // Full-text extraction of submission files reads the local path
            // directly; skip by default, or optionally stage into temp when
            // fullTextIndexing is enabled in plugin settings.
            Hook::add('ArticleSearchIndex::submissionFileChanged', [$this, 'callbackSearchIndexing']);
        } elseif ($mode === self::MODE_BACKUP) {
            // Active Backup (Mirror): local disk remains primary for all reads,
            // writes, downloads, email attachments, and full-text search;
            // every new local write is automatically backed up to S3/R2 on shutdown.
            Hook::add('File::adapter', [$this, 'callbackFileAdapter']);
        }
        return $success;
    }

    /**
     * Resolve the active storage mode ('disabled', 'backup', or 'offload'),
     * transparently migrating legacy v1.0-v1.4 offloadEnabled settings.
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
     *
     * The files directory and the bucket are per-installation, so the
     * plugin is configured and enabled once at the site level.
     */
    public function isSitePlugin(): bool
    {
        return true;
    }

    /**
     * @copydoc Plugin::getDisplayName()
     */
    public function getDisplayName(): string
    {
        return __('plugins.generic.s3Storage.displayName');
    }

    /**
     * @copydoc Plugin::getDescription()
     */
    public function getDescription(): string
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
        if (!$this->getEnabled() || !$user || !$user->hasRole([Role::ROLE_ID_SITE_ADMIN], Application::SITE_CONTEXT_ID)) {
            return $actions;
        }
        $router = $request->getRouter();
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
        if (!$user || !$user->hasRole([Role::ROLE_ID_SITE_ADMIN], Application::SITE_CONTEXT_ID)) {
            return new JSONMessage(false, __('plugins.generic.s3Storage.error.adminOnly'));
        }

        switch ($request->getUserVar('verb')) {
            case 'settings':
                $templateMgr = TemplateManager::getManager($request);
                $templateMgr->registerPlugin('function', 'plugin_url', [$this, 'smartyPluginUrl']);
                $form = new SettingsForm($this);
                if ($request->getUserVar('save')) {
                    $form->readInputData();
                    if ($form->validate()) {
                        $form->execute();
                        $notificationMgr = new NotificationManager();
                        $notificationMgr->createTrivialNotification(
                            $user->getId(),
                            Notification::NOTIFICATION_TYPE_SUCCESS,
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
                $auditor = new StorageAuditor($client, (string) Config::getVar('files', 'files_dir'));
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
                // UTF-8 BOM so Excel opens non-ASCII filenames cleanly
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
                        Migrator::sanitizeCsvCell((string) ($row['journal_path'] ?? '')),
                        Migrator::sanitizeCsvCell((string) ($row['journal_name'] ?? '')),
                        (int) $row['submission_id'],
                        Migrator::sanitizeCsvCell((string) ($row['article_title'] ?? '')),
                        (int) $row['file_stage'],
                        Migrator::sanitizeCsvCell((string) ($row['file_stage_name'] ?? StorageAuditor::stageLabel((int) $row['file_stage']))),
                        Migrator::sanitizeCsvCell((string) $row['submission_status']),
                        !empty($row['is_active_published_galley']) ? 'yes' : 'no',
                        Migrator::sanitizeCsvCell((string) $row['path']),
                        Migrator::sanitizeCsvCell((string) $row['reason']),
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
                    $auditor = new StorageAuditor($client, (string) Config::getVar('files', 'files_dir'));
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
                    $auditor = new StorageAuditor($client, (string) Config::getVar('files', 'files_dir'));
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
                $total = (int) DB::table('files')->count();
                $remaining = (int) DB::table('files')
                    ->where('file_id', '>', (int) ($state[Migrator::STATE_LAST_FILE_ID] ?? 0))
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
     * @copydoc HasTaskScheduler::registerSchedules()
     *
     * Register the hourly MirrorRetryTask into OJS 3.5's built-in Laravel
     * task scheduler (replaces AcronPlugin::parseCronTab from OJS 3.3/3.4).
     */
    public function registerSchedules(PKPScheduler $scheduler): void
    {
        $scheduler
            ->addSchedule(new MirrorRetryTask())
            ->hourly()
            ->name(MirrorRetryTask::class)
            ->withoutOverlapping();
    }

    /**
     * File::adapter — in 'offload' mode replaces OJS's local adapter with
     * S3Adapter; in 'backup' mode wraps OJS's local adapter with MirrorAdapter
     * so writes always hit local disk FIRST and are mirrored to S3/R2 on shutdown.
     */
    public function callbackFileAdapter($hookName, $args)
    {
        $adapter =& $args[0];
        $mode = $this->getStorageMode();

        if ($mode === self::MODE_BACKUP) {
            if (!($adapter instanceof FilesystemAdapter) || ($adapter instanceof MirrorAdapter)) {
                return Hook::CONTINUE;
            }
            if ($this->getMirrorClient() === null) {
                return Hook::CONTINUE;
            }
            $settings = $this->loadSettings();
            $mirrorDelete = (bool) ($settings['mirrorDelete'] ?? false);
            $adapter = new MirrorAdapter(
                $adapter,
                [$this, 'enqueueMirrorUpload'],
                $mirrorDelete ? [$this, 'enqueueMirrorDelete'] : null,
                $mirrorDelete
            );
            return Hook::ABORT;
        }

        if ($mode !== self::MODE_OFFLOAD) {
            return Hook::CONTINUE;
        }

        $client = $this->getClient();
        if ($client === null) {
            // incomplete configuration: keep local storage as a safe fallback
            return Hook::CONTINUE;
        }
        $adapter = new S3Adapter($client);
        return Hook::ABORT;
    }

    /**
     * Queue a locally-written file path to be backed up to S3/R2 on request shutdown.
     */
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

    /**
     * Queue a locally-deleted path to be deleted from S3/R2 on request shutdown
     * (invoked only when mirrorDelete is explicitly enabled).
     */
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

    /**
     * Flush pending Active Backup operations on PHP shutdown (after sending the
     * HTTP response on PHP-FPM). Any upload error is recorded to failedMirrorQueue
     * for one-click retry in Settings; never throws or disrupts OJS.
     */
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
                } catch (\Throwable $e) {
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
            } catch (\Throwable $e) {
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

    /**
     * Retry all (or a batch of) entries in failedMirrorQueue from Settings UI.
     */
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
            } catch (\Throwable $e) {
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

    /**
     * Return the persisted failed Active Backup queue keyed by relative path.
     *
     * @return array<string, array{path:string,error:string,attempts:int,lastAttempt:string}>
     */
    public function loadFailedMirrorQueue(): array
    {
        $raw = $this->getSetting(self::SITE_CONTEXT, 'failedMirrorQueue');
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $key => $item) {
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
            $row = DB::table('files')->where('path', $path)->first(['mimetype']);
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
     * File::download — serve the object from the bucket after OJS's own
     * access checks have already run:
     *  - presigned: HTTP 302 to a short-lived signed URL on a private bucket
     *  - redirect:  HTTP 302 to publicBaseUrl for published open-access galleys
     *  - proxy:     stream the object through PHP
     */
    public function callbackFileDownload($hookName, $args)
    {
        $file = $args[0];
        $filename = &$args[1];
        $inline = (bool) $args[2];
        $client = $this->getClient();
        if ($client === null) {
            return Hook::CONTINUE;
        }
        $path = ltrim(trim((string) ($file->path ?? '')), '/');
        if ($path === '') {
            return Hook::CONTINUE;
        }
        try {
            // Reuses the per-request HEAD cache populated by PKPFileService::download()
            $head = $client->headObject($path);
        } catch (S3Exception $e) {
            error_log('s3Storage: object miss for "' . $path . '" (' . $e->getMessage() . ')');
            return Hook::CONTINUE; // let OJS produce its 404
        }

        $settings = $this->loadSettings();
        $serveMode = (string) ($settings['serveMode'] ?: 'proxy');
        $mimeType = preg_replace('/[\r\n\x00-\x1f]/', '', (string) ($file->mimetype ?: 'application/octet-stream'))
            ?: 'application/octet-stream';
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
            && $this->isPublishedGalleyFile((int) $file->id)) {
            $baseUrl = preg_replace('/[\r\n\x00-\x1f]/', '', rtrim((string) $settings['publicBaseUrl'], '/'));
            $url = $baseUrl . '/' . $this->encodeKeyPath($client->getObjectKey($path));
            header('Location: ' . $url, true, 302);
            exit;
        }

        $totalSize = (int) $head['size'];
        $etag = preg_replace('/["\r\n\x00-\x1f]/', '', trim((string) ($head['etag'] ?? ''), '"')) ?: '';
        $lastModified = preg_replace('/[\r\n\x00-\x1f]/', '', (string) ($head['lastModified'] ?? ''));
        $isPublicGalley = $this->isPublishedGalleyFile((int) $file->id);
        $cacheControl = $this->buildProxyCacheControl($isPublicGalley);

        // Handle conditional GET (If-None-Match -> 304 Not Modified) to avoid
        // downloading & streaming unchanged objects on repeat views.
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

        // Parse optional HTTP Range header for partial/resumable streaming
        // (greatly speeds up PDF.js rendering of large PDFs in proxy mode).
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

        // Release PHP session lock and execution time limit so large proxy
        // downloads do not block concurrent user tabs or time out mid-stream.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        @set_time_limit(0);

        // Discard any active PHP output buffers so large files stream
        // directly to the client without buffering in memory.
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        // Stream the object (or requested byte range) through PHP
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
     * Decision::validate — when an editorial decision passes validation and
     * includes submission-file email attachments whose local copies were
     * offloaded to S3, stream them into files_dir just-in-time so OJS's
     * Mailable::attachSubmissionFile() succeeds without modifying core, then
     * delete the staged copies at request shutdown.
     */
    public function callbackDecisionValidate($hookName, $args)
    {
        $errors = $args[0] ?? [];
        $props = $args[1] ?? [];
        if (!empty($errors) || empty($props['actions']) || !is_array($props['actions'])) {
            return Hook::CONTINUE;
        }

        $submissionFileIds = [];
        foreach ($props['actions'] as $action) {
            if (!is_array($action) || empty($action['attachments']) || !is_array($action['attachments'])) {
                continue;
            }
            foreach ($action['attachments'] as $attachment) {
                if (is_array($attachment) && !empty($attachment[Mailable::ATTACHMENT_SUBMISSION_FILE])) {
                    $submissionFileIds[] = (int) $attachment[Mailable::ATTACHMENT_SUBMISSION_FILE];
                }
            }
        }
        $submissionFileIds = array_values(array_unique(array_filter($submissionFileIds, fn (int $id) => $id > 0)));
        if (empty($submissionFileIds)) {
            return Hook::CONTINUE;
        }

        $client = $this->getClient();
        if ($client === null) {
            return Hook::CONTINUE;
        }

        $filesDirReal = realpath((string) Config::getVar('files', 'files_dir'));
        if ($filesDirReal === false) {
            return Hook::CONTINUE;
        }
        $rootNorm = rtrim(str_replace('\\', '/', $filesDirReal), '/');

        $submissionId = (int) ($props['submissionId'] ?? 0);
        if ($submissionId <= 0) {
            return Hook::CONTINUE;
        }

        $rows = DB::table('submission_files as sf')
            ->join('files as f', 'f.file_id', '=', 'sf.file_id')
            ->where('sf.submission_id', $submissionId)
            ->whereIn('sf.submission_file_id', $submissionFileIds)
            ->get(['sf.submission_file_id', 'f.path']);

        foreach ($rows as $row) {
            $path = (string) $row->path;
            $localPath = $this->resolveSafeFilesDirPath($rootNorm, $path);
            if ($localPath === null || is_file($localPath)) {
                // Unsafe path or already present on local disk — leave untouched.
                continue;
            }
            $this->stageObjectLocally($client, $path, $localPath);
        }

        return Hook::CONTINUE;
    }

    /**
     * Remove any temporary local files staged for editorial decision email
     * attachments and prune empty directories created along the way.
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

        foreach ($files as $stagedPath) {
            $norm = str_replace('\\', '/', $stagedPath);
            if (!str_starts_with($norm, $rootNorm . '/')) {
                continue;
            }
            if (is_file($norm)) {
                @unlink($norm);
            }
            $dir = dirname($norm);
            while (str_starts_with($dir, $rootNorm . '/') && $dir !== $rootNorm) {
                if (!@rmdir($dir)) {
                    break;
                }
                $dir = dirname($dir);
            }
        }
    }

    /**
     * ArticleSearchIndex::submissionFileChanged — skips full-text indexing by
     * default when offload is active. When the optional fullTextIndexing setting
     * is enabled, streams the object into a temporary file under sys_get_temp_dir(),
     * runs OJS's SearchFileParser + ArticleSearchDAO, and immediately deletes the
     * temp file so disk usage stays bounded even during rebuildSearchIndex.php.
     */
    public function callbackSearchIndexing($hookName, $args)
    {
        $settings = $this->loadSettings();
        if (empty($settings['fullTextIndexing'])) {
            return Hook::ABORT;
        }

        $articleId = (int) ($args[0] ?? 0);
        $type = (int) ($args[1] ?? 0);
        $submissionFileId = (int) ($args[2] ?? 0);
        if ($articleId <= 0 || $submissionFileId <= 0) {
            return Hook::ABORT;
        }

        $row = DB::table('submission_files as sf')
            ->join('files as f', 'f.file_id', '=', 'sf.file_id')
            ->where('sf.submission_file_id', $submissionFileId)
            ->first(['f.path', 'f.mimetype']);
        if (!$row || empty($row->path)) {
            return Hook::ABORT;
        }

        $path = (string) $row->path;
        $mimeType = (string) ($row->mimetype ?: 'application/octet-stream');

        // Probe parser availability BEFORE downloading anything from S3 so
        // unsupported types (or servers without pdftotext) incur zero egress.
        if (SearchFileParser::fromFileType($mimeType, __FILE__) === null) {
            return Hook::ABORT;
        }

        $client = $this->getClient();
        if ($client === null) {
            return Hook::ABORT;
        }

        // Guard against /tmp disk exhaustion and PHP stalls on huge files.
        try {
            $head = $client->headObject($path);
            if ((int) $head['size'] > self::MAX_FULLTEXT_INDEX_BYTES) {
                return Hook::ABORT;
            }
        } catch (S3Exception $e) {
            return Hook::ABORT;
        }

        $tmpPath = @tempnam(sys_get_temp_dir(), 'ojs_s3_idx_');
        if ($tmpPath === false) {
            error_log('s3Storage: unable to create temp file for full-text indexing.');
            return Hook::ABORT;
        }

        try {
            $fp = @fopen($tmpPath, 'wb');
            if ($fp === false) {
                return Hook::ABORT;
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
                return Hook::ABORT;
            }

            $parser->open();
            try {
                /** @var \APP\search\ArticleSearchDAO $searchDao */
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
        } catch (\Throwable $e) {
            error_log('s3Storage: full-text indexing failed for "' . $path . '" (' . $e->getMessage() . ')');
        } finally {
            @unlink($tmpPath);
        }

        return Hook::ABORT;
    }

    //
    // Public helpers (also used by the settings form)
    //

    /**
     * Read all site-level settings in one go.
     */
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

    /**
     * Invalidate cached settings and S3 client after configuration changes.
     */
    public function clearSettingsCache(): void
    {
        $this->settingsCache = null;
        $this->client = null;
    }

    /**
     * Encrypt a secret for storage in plugin_settings using AES-256-GCM
     * keyed from OJS's config.inc.php security salt. Falls back gracefully
     * to plaintext only if ext-openssl or a non-default salt is unavailable.
     */
    public function encryptSecret(string $plaintext): string
    {
        if ($plaintext === '' || str_starts_with($plaintext, self::SECRET_PREFIX)) {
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

    /**
     * Decrypt a secret stored in plugin_settings. Transparently returns
     * legacy plaintext values that do not carry the encrypted prefix.
     */
    public function decryptSecret(string $stored): string
    {
        if ($stored === '' || !str_starts_with($stored, self::SECRET_PREFIX)) {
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

    /**
     * Build the S3 client from the stored settings.
     */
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

    /**
     * Build an S3 client configured with Active Backup's timeout and retry limits.
     */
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

    /**
     * Process one migration batch of local files into the bucket.
     *
     * @return ?array updated state incl. progress, null when storage is not configured
     */
    public function runMigrationBatch(): ?array
    {
        $client = $this->getClient();
        if ($client === null) {
            return null;
        }
        $state = $this->getSetting(self::SITE_CONTEXT, 'migrationState') ?: [];
        $settings = $this->loadSettings();
        $migrator = new Migrator(
            $client,
            (string) Config::getVar('files', 'files_dir'),
            (bool) ($settings['deleteLocalAfterUpload'] ?? false)
        );
        $batch = max(1, min(SettingsForm::MAX_BATCH_SIZE, (int) ($settings['migrateBatchSize'] ?? 25)));
        $state = $migrator->processBatch($state, $batch);
        // drop one-off batch bookkeeping before persisting state
        unset($state['batchProcessed']);
        $this->updateSetting(self::SITE_CONTEXT, 'migrationState', $state, 'object');
        return $state;
    }

    /**
     * Process one batch of verified local-copy cleanup (without uploading).
     */
    public function runCleanLocalBatch(): ?array
    {
        $client = $this->getClient();
        if ($client === null) {
            return null;
        }
        $state = $this->getSetting(self::SITE_CONTEXT, 'cleanLocalState') ?: [];
        $settings = $this->loadSettings();
        $migrator = new Migrator($client, (string) Config::getVar('files', 'files_dir'), true);
        $batch = max(1, min(SettingsForm::MAX_BATCH_SIZE, (int) ($settings['migrateBatchSize'] ?? 25)));
        $state = $migrator->cleanLocalBatch($state, $batch);
        unset($state['batchProcessed']);
        $this->updateSetting(self::SITE_CONTEXT, 'cleanLocalState', $state, 'object');
        return $state;
    }

    /**
     * Process one reverse-migration (restore from S3/R2 to local files_dir) batch.
     */
    public function runRestoreBatch(): ?array
    {
        $client = $this->getClient();
        if ($client === null) {
            return null;
        }
        $state = $this->getSetting(self::SITE_CONTEXT, 'restoreState') ?: [];
        $settings = $this->loadSettings();
        $migrator = new Migrator($client, (string) Config::getVar('files', 'files_dir'), false);
        $batch = max(1, min(SettingsForm::MAX_BATCH_SIZE, (int) ($settings['migrateBatchSize'] ?? 25)));
        $state = $migrator->restoreBatch($state, $batch);
        unset($state['batchProcessed']);
        $this->updateSetting(self::SITE_CONTEXT, 'restoreState', $state, 'object');
        return $state;
    }

    /**
     * Build a ready-to-paste S3/Cloudflare R2 CORS Policy JSON for an OJS origin.
     */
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

    /**
     * Construct a temporary S3Client from form values posted to manage()
     * (falling back to the stored encrypted secret when the form field is blank).
     */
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

    /**
     * A file is safe to redirect to a public bucket URL only when it is a
     * galley proof (or a galley's dependent asset) belonging to a published
     * publication of an open-access journal. Review, revision, copyedit and
     * subscription-gated files stay behind OJS access checks.
     */
    private function isPublishedGalleyFile(int $fileId): bool
    {
        $published = PKPSubmission::STATUS_PUBLISHED;
        $openMode = (string) Journal::PUBLISHING_MODE_OPEN;

        $isDirectGalley = DB::table('submission_files as sf')
            ->join('publication_galleys as pg', 'pg.submission_file_id', '=', 'sf.submission_file_id')
            ->join('publications as p', 'p.publication_id', '=', 'pg.publication_id')
            ->join('submissions as s', 's.submission_id', '=', 'p.submission_id')
            ->leftJoin('journal_settings as js', function ($join) {
                $join->on('js.journal_id', '=', 's.context_id')
                    ->where('js.setting_name', '=', 'publishingMode');
            })
            ->where('sf.file_id', $fileId)
            ->where('sf.file_stage', SubmissionFile::SUBMISSION_FILE_PROOF)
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

        return (bool) DB::table('submission_files as dep')
            ->join('publication_galleys as pg', 'pg.submission_file_id', '=', 'dep.assoc_id')
            ->join('publications as p', 'p.publication_id', '=', 'pg.publication_id')
            ->join('submissions as s', 's.submission_id', '=', 'p.submission_id')
            ->leftJoin('journal_settings as js', function ($join) {
                $join->on('js.journal_id', '=', 's.context_id')
                    ->where('js.setting_name', '=', 'publishingMode');
            })
            ->where('dep.file_id', $fileId)
            ->where('dep.file_stage', SubmissionFile::SUBMISSION_FILE_DEPENDENT)
            ->where('dep.assoc_type', Application::ASSOC_TYPE_SUBMISSION_FILE)
            ->where('p.status', $published)
            ->where('s.status', $published)
            ->where(function ($q) use ($openMode) {
                $q->whereNull('js.setting_value')
                    ->orWhere('js.setting_value', '=', $openMode);
            })
            ->exists();
    }

    /**
     * Choose smart Cache-Control header for proxy downloads: allow CDN/browser
     * caching for published open-access galleys while keeping unpublished,
     * review, and subscription-gated files strictly uncached by shared proxies.
     */
    private function buildProxyCacheControl(bool $isPublicGalley): string
    {
        return $isPublicGalley
            ? 'public, max-age=3600, stale-while-revalidate=86400'
            : 'private, no-store';
    }

    /**
     * Format a safe RFC 5987 Content-Disposition header value.
     */
    private function buildContentDisposition(string $filename, bool $inline): string
    {
        $disposition = $inline ? 'inline' : 'attachment';
        $safeAscii = preg_replace('/[^A-Za-z0-9._-]/', '_', $filename) ?: 'file';
        $encodedUtf8 = rawurlencode($filename);
        return "{$disposition}; filename=\"{$safeAscii}\"; filename*=UTF-8''{$encodedUtf8}";
    }

    /**
     * Check whether an HTTP If-None-Match header matches the object's ETag.
     */
    private function ifNoneMatchMatches(string $header, string $etag): bool
    {
        $header = trim($header);
        if ($header === '*') {
            return true;
        }
        foreach (explode(',', $header) as $candidate) {
            $clean = trim($candidate);
            if (str_starts_with($clean, 'W/')) {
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
     * Parse a single HTTP Range header ("bytes=start-end", "bytes=start-", or
     * "bytes=-suffix") against $totalSize.
     *
     * @return array{0:int,1:int}|false|null
     *  - [start, end] for a valid single range
     *  - false when the range is unsatisfiable (416)
     *  - null when header is not a single byte range (fall back to 200 OK)
     */
    private function parseByteRange(string $rangeHeader, int $totalSize)
    {
        if (!preg_match('/^\s*bytes\s*=\s*(\d*)-(\d*)\s*$/i', $rangeHeader, $m)) {
            return null; // multi-range or non-byte unit: serve full 200 OK
        }
        $startStr = $m[1];
        $endStr = $m[2];
        if ($startStr === '' && $endStr === '') {
            return false;
        }
        if ($startStr === '') {
            // Suffix range: last N bytes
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

    /**
     * URI-encode an object key for a public URL, preserving slashes.
     */
    private function encodeKeyPath(string $path): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $path)));
    }

    /**
     * Validate the CSRF token and enforce POST for AJAX manage verbs.
     */
    private function checkManageCsrf($request): bool
    {
        if (!$request->isPost()) {
            return false;
        }
        $token = (string) $request->getUserVar('csrfToken');
        $expected = (string) $request->getSession()->getCSRFToken();
        return $token !== '' && $expected !== '' && hash_equals($expected, $token);
    }

    /**
     * Validate that a URL uses http(s), has a host, and contains no control chars.
     */
    private function isValidHttpUrl(string $url): bool
    {
        if ($url === '' || preg_match('/[\s\x00-\x1f]/', $url)) {
            return false;
        }
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        return in_array($scheme, ['http', 'https'], true) && !empty($parts['host']);
    }

    /**
     * Stream an S3 object into a temporary local file inside files_dir so
     * OJS core's Mailable::attachSubmissionFile() can read it, and schedule
     * automatic cleanup on request shutdown.
     */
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

    /**
     * Resolve a relative DB file path strictly within $rootNorm, rejecting
     * traversal (".."), null bytes, drive paths, and symlinks escaping files_dir.
     */
    private function resolveSafeFilesDirPath(string $rootNorm, string $path): ?string
    {
        if ($path === '' || str_contains($path, "\0") || preg_match('#(^|[/\\\\])\.\.([/\\\\]|$)#', $path)) {
            return null;
        }
        $rel = ltrim(str_replace('\\', '/', $path), '/');
        if ($rel === '' || preg_match('#^[A-Za-z]:#', $rel)) {
            return null;
        }
        $candidate = $rootNorm . '/' . $rel;
        if (file_exists($candidate) || is_link($candidate)) {
            $real = realpath($candidate);
            if ($real === false) {
                return null;
            }
            $realNorm = str_replace('\\', '/', $real);
            return str_starts_with($realNorm, $rootNorm . '/') ? $realNorm : null;
        }
        // Check nearest existing ancestor directory is inside $rootNorm (guards against escaping symlinks)
        $ancestor = dirname($candidate);
        while ($ancestor !== $rootNorm && str_starts_with($ancestor, $rootNorm . '/') && !file_exists($ancestor)) {
            $ancestor = dirname($ancestor);
        }
        $ancestorReal = realpath($ancestor);
        if ($ancestorReal === false) {
            return null;
        }
        $ancestorNorm = rtrim(str_replace('\\', '/', $ancestorReal), '/');
        if ($ancestorNorm !== $rootNorm && !str_starts_with($ancestorNorm, $rootNorm . '/')) {
            return null;
        }
        return $candidate;
    }

    /**
     * Derive a 32-byte encryption key from OJS's config.inc.php security salt.
     */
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

if (!PKP_STRICT_MODE) {
    class_alias('\APP\plugins\generic\s3Storage\S3StoragePlugin', '\S3StoragePlugin');
}
