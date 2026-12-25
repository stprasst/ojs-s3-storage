<?php

/**
 * @file plugins/generic/s3Storage/classes/tasks/MirrorRetryTask.php
 *
 * Copyright (c) 2026 Stefanus Eko Prasetyo
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class MirrorRetryTask
 *
 * @ingroup plugins_generic_s3Storage
 *
 * @brief OJS ScheduledTask (run automatically via AcronPlugin or cron) that
 *  retries any failed Active Backup (Mirror) uploads in failedMirrorQueue.
 */

namespace APP\plugins\generic\s3Storage\classes\tasks;

use APP\plugins\generic\s3Storage\S3StoragePlugin;
use PKP\plugins\PluginRegistry;
use PKP\scheduledTask\ScheduledTask;
use PKP\scheduledTask\ScheduledTaskHelper;

class MirrorRetryTask extends ScheduledTask
{
    /** Maximum queued paths retried per scheduled run (safe for shared hosting) */
    public const MAX_PER_RUN = 50;

    public function getName(): string
    {
        return __('plugins.generic.s3Storage.task.mirrorRetry.name');
    }

    protected function executeActions(): bool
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
        if ($result === null) {
            $this->addExecutionLogEntry(
                's3Storage: skipped scheduled mirror retry (storage not configured).',
                ScheduledTaskHelper::SCHEDULED_TASK_MESSAGE_TYPE_WARNING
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
        $this->addExecutionLogEntry(
            $msg,
            ((int) $result['failed'] > 0)
                ? ScheduledTaskHelper::SCHEDULED_TASK_MESSAGE_TYPE_WARNING
                : ScheduledTaskHelper::SCHEDULED_TASK_MESSAGE_TYPE_COMPLETED
        );
        return true;
    }
}
