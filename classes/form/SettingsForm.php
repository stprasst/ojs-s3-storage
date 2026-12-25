<?php

/**
 * @file plugins/generic/s3Storage/classes/form/SettingsForm.php
 *
 * Copyright (c) 2026 Stefanus Eko Prasetyo
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class SettingsForm
 *
 * @ingroup plugins_generic_s3Storage
 *
 * @brief Site-level configuration form for the s3Storage plugin.
 */

namespace APP\plugins\generic\s3Storage\classes\form;

use APP\plugins\generic\s3Storage\classes\Migrator;
use APP\plugins\generic\s3Storage\classes\S3Client;
use APP\plugins\generic\s3Storage\S3StoragePlugin;
use Illuminate\Support\Facades\DB;
use PKP\form\Form;
use PKP\form\validation\FormValidatorCSRF;
use PKP\form\validation\FormValidatorCustom;
use PKP\form\validation\FormValidatorPost;

class SettingsForm extends Form
{
    /** @var array<int, string> supported storage modes */
    public const ALLOWED_STORAGE_MODES = [
        S3StoragePlugin::MODE_DISABLED,
        S3StoragePlugin::MODE_BACKUP,
        S3StoragePlugin::MODE_OFFLOAD,
    ];

    /** @var array<int, string> supported serving modes */
    public const ALLOWED_SERVE_MODES = ['proxy', 'presigned', 'redirect'];

    /** upper bound for files per migration batch */
    public const MAX_BATCH_SIZE = 500;

    /** @var array config var name => setting type (see Plugin::updateSetting) */
    public const CONFIG_VARS = [
        'endpoint' => 'string',
        'region' => 'string',
        'bucket' => 'string',
        'accessKeyId' => 'string',
        'secretAccessKey' => 'string',
        'usePathStyle' => 'bool',
        'keyPrefix' => 'string',
        'storageMode' => 'string',
        'mirrorDelete' => 'bool',
        'mirrorTimeout' => 'int',
        'mirrorRetries' => 'int',
        'serveMode' => 'string',
        'publicBaseUrl' => 'string',
        'fullTextIndexing' => 'bool',
        'deleteLocalAfterUpload' => 'bool',
        'migrateBatchSize' => 'int',
        'verifySsl' => 'bool',
    ];

    public S3StoragePlugin $plugin;

    public function __construct(S3StoragePlugin $plugin)
    {
        parent::__construct($plugin->getTemplateResource('settingsForm.tpl'));
        $this->plugin = $plugin;
        $this->addCheck(new FormValidatorPost($this));
        $this->addCheck(new FormValidatorCSRF($this));

        $this->addCheck(new FormValidatorCustom(
            $this,
            'endpoint',
            'required',
            'plugins.generic.s3Storage.error.invalidEndpoint',
            function ($value): bool {
                $v = rtrim(trim((string) $value), '/');
                if ($v === '' || preg_match('/[\s\x00-\x1f]/', $v)) {
                    return false;
                }
                if (!preg_match('#^https?://#i', $v)) {
                    $v = 'https://' . $v;
                }
                $parts = parse_url($v);
                $scheme = strtolower((string) ($parts['scheme'] ?? ''));
                $host = (string) ($parts['host'] ?? '');
                return in_array($scheme, ['http', 'https'], true)
                    && $host !== ''
                    && !S3Client::isBlockedMetadataHost($host)
                    && !isset($parts['user'], $parts['pass'])
                    && !isset($parts['user'])
                    && !isset($parts['query'])
                    && !isset($parts['fragment'])
                    && (empty($parts['path']) || $parts['path'] === '/');
            }
        ));

        $this->addCheck(new FormValidatorCustom(
            $this,
            'bucket',
            'required',
            'plugins.generic.s3Storage.error.invalidBucket',
            function ($value): bool {
                $v = trim((string) $value);
                return $v !== '' && !preg_match('/[\s\/\\\\\x00-\x1f]/', $v);
            }
        ));

        $this->addCheck(new FormValidatorCustom(
            $this,
            'region',
            'optional',
            'plugins.generic.s3Storage.error.invalidRegion',
            function ($value): bool {
                $v = trim((string) $value);
                return $v === '' || (bool) preg_match('/^[a-z0-9-]+$/i', $v);
            }
        ));

        $this->addCheck(new FormValidatorCustom(
            $this,
            'storageMode',
            'required',
            'plugins.generic.s3Storage.error.invalidStorageMode',
            function ($value): bool {
                return in_array((string) $value, self::ALLOWED_STORAGE_MODES, true);
            }
        ));

        $this->addCheck(new FormValidatorCustom(
            $this,
            'serveMode',
            'required',
            'plugins.generic.s3Storage.error.invalidServeMode',
            function ($value): bool {
                return in_array((string) $value, self::ALLOWED_SERVE_MODES, true);
            }
        ));

        $this->addCheck(new FormValidatorCustom(
            $this,
            'publicBaseUrl',
            'optional',
            'plugins.generic.s3Storage.error.invalidPublicBaseUrl',
            function ($value): bool {
                $v = trim((string) $value);
                if ($v === '') {
                    return true;
                }
                if (preg_match('/[\s\x00-\x1f]/', $v)) {
                    return false;
                }
                $parts = parse_url($v);
                $scheme = strtolower((string) ($parts['scheme'] ?? ''));
                return in_array($scheme, ['http', 'https'], true) && !empty($parts['host']);
            }
        ));
    }

    /**
     * @copydoc Form::initData()
     */
    public function initData()
    {
        $this->_data = [];
        foreach (array_keys(self::CONFIG_VARS) as $name) {
            if ($name === 'secretAccessKey') {
                // Never echo the stored secret back into the HTML form.
                $this->_data[$name] = '';
                continue;
            }
            $this->_data[$name] = $this->plugin->getSetting(S3StoragePlugin::SITE_CONTEXT, $name);
        }
        // defaults for a fresh installation + backward compat from offloadEnabled
        $this->_data['storageMode'] = $this->plugin->getStorageMode();
        $this->_data['mirrorDelete'] = (bool) ($this->_data['mirrorDelete'] ?? false);
        $this->_data['mirrorTimeout'] = max(5, min(120, (int) ($this->_data['mirrorTimeout'] ?: 20)));
        $this->_data['mirrorRetries'] = max(0, min(5, (int) ($this->_data['mirrorRetries'] ?? 2)));
        $this->_data['region'] ??= 'auto';
        $this->_data['usePathStyle'] ??= true;
        $this->_data['serveMode'] ??= 'proxy';
        $this->_data['fullTextIndexing'] ??= false;
        $this->_data['migrateBatchSize'] ??= 25;
        $this->_data['verifySsl'] ??= true;
    }

    /**
     * @copydoc Form::readInputData()
     */
    public function readInputData()
    {
        $this->readUserVars(array_keys(self::CONFIG_VARS));
    }

    /**
     * @copydoc Form::fetch()
     */
    public function fetch($request, $template = null, $display = false)
    {
        $templateMgr = \APP\template\TemplateManager::getManager($request);
        $state = $this->plugin->getSetting(S3StoragePlugin::SITE_CONTEXT, 'migrationState') ?: [];
        $lastFileId = (int) ($state[Migrator::STATE_LAST_FILE_ID] ?? 0);
        $total = (int) DB::table('files')->count();
        $remaining = (int) DB::table('files')
            ->where('file_id', '>', $lastFileId)
            ->count();
        $done = max(0, $total - $remaining);
        $pct = $total > 0 ? (int) round($done * 100 / $total) : 0;
        $hasSecretKey = !empty($this->plugin->getSetting(S3StoragePlugin::SITE_CONTEXT, 'secretAccessKey'));

        $rawErrors = (array) ($state[Migrator::STATE_ERRORS] ?? []);
        $errorLines = [];
        foreach (array_slice($rawErrors, 0, Migrator::MAX_STORED_ERRORS) as $err) {
            $errorLines[] = is_array($err)
                ? implode(' — ', array_map('strval', $err))
                : (string) $err;
        }

        $restoreStateRaw = $this->plugin->getSetting(S3StoragePlugin::SITE_CONTEXT, 'restoreState') ?: [];
        $restoreLastId = (int) ($restoreStateRaw[Migrator::STATE_LAST_FILE_ID] ?? 0);
        $restoreRemaining = (int) DB::table('files')->where('file_id', '>', $restoreLastId)->count();
        $restoreDone = max(0, $total - $restoreRemaining);
        $restorePct = $total > 0 ? (int) round($restoreDone * 100 / $total) : 0;
        $restoreErrors = [];
        foreach (array_slice((array) ($restoreStateRaw[Migrator::STATE_ERRORS] ?? []), 0, Migrator::MAX_STORED_ERRORS) as $err) {
            $restoreErrors[] = is_array($err)
                ? implode(' — ', array_map('strval', $err))
                : (string) $err;
        }

        $cleanStateRaw = $this->plugin->getSetting(S3StoragePlugin::SITE_CONTEXT, 'cleanLocalState') ?: [];
        $cleanLastId = (int) ($cleanStateRaw[Migrator::STATE_LAST_FILE_ID] ?? 0);
        $cleanRemaining = (int) DB::table('files')->where('file_id', '>', $cleanLastId)->count();
        $cleanDone = max(0, $total - $cleanRemaining);
        $cleanPct = $total > 0 ? (int) round($cleanDone * 100 / $total) : 0;

        $baseUrl = (string) $request->getBaseUrl();
        $urlParts = parse_url($baseUrl);
        $originScheme = (string) ($urlParts['scheme'] ?? 'https');
        $originHost = (string) ($urlParts['host'] ?? 'your-ojs-domain.example');
        $originPort = isset($urlParts['port']) ? ':' . (int) $urlParts['port'] : '';
        $siteOrigin = $originScheme . '://' . $originHost . $originPort;

        $failedMirrorItems = array_values($this->plugin->loadFailedMirrorQueue());
        $failedMirrorLines = [];
        foreach ($failedMirrorItems as $item) {
            $failedMirrorLines[] = $item['path']
                . ' (attempts: ' . (int) $item['attempts']
                . ($item['lastAttempt'] !== '' ? ', ' . $item['lastAttempt'] : '')
                . ') — ' . $item['error'];
        }

        $templateMgr->assign([
            'pluginName' => $this->plugin->getName(),
            'hasSecretKey' => $hasSecretKey,
            'siteOrigin' => $siteOrigin,
            'corsPolicyJson' => S3StoragePlugin::buildCorsPolicyJson($siteOrigin),
            'storageModes' => [
                S3StoragePlugin::MODE_DISABLED => __('plugins.generic.s3Storage.behavior.storageMode.disabled'),
                S3StoragePlugin::MODE_BACKUP => __('plugins.generic.s3Storage.behavior.storageMode.backup'),
                S3StoragePlugin::MODE_OFFLOAD => __('plugins.generic.s3Storage.behavior.storageMode.offload'),
            ],
            'failedMirrorCount' => count($failedMirrorItems),
            'failedMirrorLines' => $failedMirrorLines,
            'providerPresets' => [
                'custom' => __('plugins.generic.s3Storage.settings.provider.custom'),
                'cloudflare_r2' => __('plugins.generic.s3Storage.settings.provider.cloudflare_r2'),
                'aws_s3' => __('plugins.generic.s3Storage.settings.provider.aws_s3'),
                'wasabi' => __('plugins.generic.s3Storage.settings.provider.wasabi'),
                'do_spaces' => __('plugins.generic.s3Storage.settings.provider.do_spaces'),
                'minio' => __('plugins.generic.s3Storage.settings.provider.minio'),
            ],
            'serveModes' => [
                'proxy' => __('plugins.generic.s3Storage.behavior.serveMode.proxy'),
                'presigned' => __('plugins.generic.s3Storage.behavior.serveMode.presigned'),
                'redirect' => __('plugins.generic.s3Storage.behavior.serveMode.redirect'),
            ],
            'migrateState' => [
                'lastFileId' => $lastFileId,
                'uploaded' => (int) ($state[Migrator::STATE_UPLOADED] ?? 0),
                'inCloud' => (int) ($state[Migrator::STATE_IN_CLOUD] ?? 0),
                'localDeleted' => (int) ($state[Migrator::STATE_LOCAL_DELETED] ?? 0),
                'finished' => (bool) ($state[Migrator::STATE_FINISHED] ?? false),
                'errors' => $rawErrors,
                'errorLines' => $errorLines,
                'errorCount' => (int) ($state[Migrator::STATE_ERROR_COUNT] ?? count($rawErrors)),
                'total' => $total,
                'remaining' => $remaining,
                'done' => $done,
                'pct' => $pct,
            ],
            'cleanState' => [
                'lastFileId' => $cleanLastId,
                'localDeleted' => (int) ($cleanStateRaw[Migrator::STATE_LOCAL_DELETED] ?? 0),
                'inCloud' => (int) ($cleanStateRaw[Migrator::STATE_IN_CLOUD] ?? 0),
                'skipped' => (int) ($cleanStateRaw[Migrator::STATE_SKIPPED] ?? 0),
                'errorCount' => (int) ($cleanStateRaw[Migrator::STATE_ERROR_COUNT] ?? 0),
                'finished' => (bool) ($cleanStateRaw[Migrator::STATE_FINISHED] ?? false),
                'total' => $total,
                'done' => $cleanDone,
                'pct' => $cleanPct,
            ],
            'restoreState' => [
                'lastFileId' => $restoreLastId,
                'downloaded' => (int) ($restoreStateRaw[Migrator::STATE_DOWNLOADED] ?? 0),
                'alreadyLocal' => (int) ($restoreStateRaw[Migrator::STATE_ALREADY_LOCAL] ?? 0),
                'errorCount' => (int) ($restoreStateRaw[Migrator::STATE_ERROR_COUNT] ?? count($restoreErrors)),
                'errorLines' => $restoreErrors,
                'finished' => (bool) ($restoreStateRaw[Migrator::STATE_FINISHED] ?? false),
                'total' => $total,
                'done' => $restoreDone,
                'pct' => $restorePct,
            ],
        ]);
        return parent::fetch($request, $template, $display);
    }

    /**
     * @copydoc Form::execute()
     */
    public function execute(...$functionArgs)
    {
        foreach (self::CONFIG_VARS as $name => $type) {
            $value = $this->getData($name);
            if ($type === 'bool') {
                $value = (bool) $value;
            } elseif ($type === 'int') {
                if ($name === 'mirrorTimeout') {
                    $value = max(5, min(120, (int) $value));
                } elseif ($name === 'mirrorRetries') {
                    $value = max(0, min(5, (int) $value));
                } else {
                    $value = max(1, min(self::MAX_BATCH_SIZE, (int) $value));
                }
            } else {
                $value = trim((string) $value);
            }

            if ($name === 'storageMode' && !in_array($value, self::ALLOWED_STORAGE_MODES, true)) {
                $value = S3StoragePlugin::MODE_DISABLED;
            }

            if ($name === 'serveMode' && !in_array($value, self::ALLOWED_SERVE_MODES, true)) {
                $value = 'proxy';
            }

            if ($name === 'secretAccessKey') {
                if ($value === '') {
                    // Keep the existing secret when left blank on edit, and
                    // transparently upgrade legacy plaintext secrets to encrypted form.
                    $rawExisting = (string) $this->plugin->getSetting(S3StoragePlugin::SITE_CONTEXT, 'secretAccessKey');
                    if ($rawExisting === '') {
                        continue;
                    }
                    $plainExisting = $this->plugin->decryptSecret($rawExisting);
                    $upgraded = $this->plugin->encryptSecret($plainExisting);
                    if ($upgraded === $rawExisting) {
                        continue;
                    }
                    $value = $upgraded;
                } else {
                    $value = $this->plugin->encryptSecret($value);
                }
            }

            $this->plugin->updateSetting(S3StoragePlugin::SITE_CONTEXT, $name, $value, $type);
        }
        // Keep legacy offloadEnabled flag in sync for backward compatibility.
        $storageMode = (string) $this->getData('storageMode');
        $this->plugin->updateSetting(
            S3StoragePlugin::SITE_CONTEXT,
            'offloadEnabled',
            $storageMode === S3StoragePlugin::MODE_OFFLOAD,
            'bool'
        );
        $this->plugin->clearSettingsCache();
        parent::execute(...$functionArgs);
    }
}
