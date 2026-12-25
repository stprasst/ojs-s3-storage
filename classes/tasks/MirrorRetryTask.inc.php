<?php

/**
 * @file plugins/generic/s3Storage/classes/tasks/MirrorRetryTask.inc.php
 *
 * Copyright (c) 2026 Stefanus Eko Prasetyo
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class MirrorRetryTask
 *
 * @ingroup plugins_generic_s3Storage
 *
 * @brief OJS 3.3 ScheduledTask (run via AcronPlugin or cron) that automatically
 *  retries failed Active Backup (Mirror) uploads in failedMirrorQueue.
 *  Compatible with PHP 7.4 through PHP 8.5.
 */

import('lib.pkp.classes.scheduledTask.ScheduledTask');
require_once dirname(__DIR__, 2) . '/S3StoragePlugin.inc.php';

class MirrorRetryTask extends ScheduledTask
{
    /** Maximum queued paths retried per scheduled run */
    public const MAX_PER_RUN = 50;

    public function getName()
    {
        return __('plugins.generic.s3Storage.task.mirrorRetry.name');
    }

    protected function executeActions()
    {
        $plugin = PluginRegistry::getPlugin('generic', 's3storageplugin');
        if (!($plugin instanceof S3StoragePlugin)) {
            $plugin = new S3StoragePlugin();
        }
        if (!$plugin->getEnabled(S3StoragePlugin::SITE_CONTEXT)) {
            return true;
        }

        $queue = $plugin->loadFailedMirrorQueue();
        if (empty($queue)) {
            return true;
        }

        $result = $plugin->retryFailedMirrorQueue(self::MAX_PER_RUN);
        $warnType = defined('SCHEDULED_TASK_MESSAGE_TYPE_WARNING') ? SCHEDULED_TASK_MESSAGE_TYPE_WARNING : 'common.warning';
        $okType = defined('SCHEDULED_TASK_MESSAGE_TYPE_COMPLETED') ? SCHEDULED_TASK_MESSAGE_TYPE_COMPLETED : 'common.completed';

        if ($result === null) {
            $this->addExecutionLogEntry(
                's3Storage: skipped scheduled mirror retry (storage not configured).',
                $warnType
            );
            return true;
        }

        $msg = sprintf(
            's3Storage Active Backup auto-retry: uploaded=%d, failed=%d, missingLocal=%d, remaining=%d.',
            (int) $result['succeeded'],
            (int) $result['failed'],
            (int) $result['missingLocal'],
            (int) $result['remaining']
        );
        $this->addExecutionLogEntry($msg, ((int) $result['failed'] > 0) ? $warnType : $okType);
        return true;
    }
}
