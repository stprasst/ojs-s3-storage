<?php

/**
 * @file plugins/generic/s3Storage/classes/MirrorAdapter.inc.php
 *
 * Copyright (c) 2026 Stefanus Eko Prasetyo
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class S3MirrorAdapter
 *
 * @ingroup plugins_generic_s3Storage
 *
 * @brief Local-first write-through Flysystem v1 adapter (OJS 3.3.x, PHP 7.4-8.5)
 *  for Active Backup (Mirror) mode. Every read/write/delete runs on OJS's
 *  primary Local adapter FIRST; successful writes are then queued to be backed
 *  up to S3/R2 on request shutdown, never failing local OJS uploads.
 */

use League\Flysystem\Adapter\AbstractAdapter;
use League\Flysystem\AdapterInterface;
use League\Flysystem\Config;

class S3MirrorAdapter extends AbstractAdapter
{
    private AdapterInterface $local;

    /** @var callable */
    private $onWrite;

    /** @var ?callable */
    private $onDelete;

    private bool $mirrorDelete;

    public function __construct(
        AdapterInterface $local,
        callable $onWrite,
        ?callable $onDelete = null,
        bool $mirrorDelete = false
    ) {
        $this->local = $local;
        $this->onWrite = $onWrite;
        $this->onDelete = $onDelete;
        $this->mirrorDelete = $mirrorDelete;
    }

    public function write($path, $contents, Config $config)
    {
        // Always write locally FIRST.
        $result = $this->local->write($path, $contents, $config);
        if ($result !== false) {
            $this->notifyWrite((string) $path, $config->get('mimetype'));
        }
        return $result;
    }

    public function writeStream($path, $resource, Config $config)
    {
        // Always write locally FIRST.
        $result = $this->local->writeStream($path, $resource, $config);
        if ($result !== false) {
            $this->notifyWrite((string) $path, $config->get('mimetype'));
        }
        return $result;
    }

    public function update($path, $contents, Config $config)
    {
        $result = $this->local->update($path, $contents, $config);
        if ($result !== false) {
            $this->notifyWrite((string) $path, $config->get('mimetype'));
        }
        return $result;
    }

    public function updateStream($path, $resource, Config $config)
    {
        $result = $this->local->updateStream($path, $resource, $config);
        if ($result !== false) {
            $this->notifyWrite((string) $path, $config->get('mimetype'));
        }
        return $result;
    }

    public function rename($path, $newpath)
    {
        $result = $this->local->rename($path, $newpath);
        if ($result !== false) {
            $this->notifyWrite((string) $newpath, null);
            if ($this->mirrorDelete && $this->onDelete !== null) {
                $this->notifyDelete((string) $path, false);
            }
        }
        return $result;
    }

    public function copy($path, $newpath)
    {
        $result = $this->local->copy($path, $newpath);
        if ($result !== false) {
            $this->notifyWrite((string) $newpath, null);
        }
        return $result;
    }

    public function delete($path)
    {
        // Always delete locally FIRST.
        $result = $this->local->delete($path);
        if ($result !== false && $this->mirrorDelete && $this->onDelete !== null) {
            $this->notifyDelete((string) $path, false);
        }
        return $result;
    }

    public function deleteDir($dirname)
    {
        $result = $this->local->deleteDir($dirname);
        if ($result !== false && $this->mirrorDelete && $this->onDelete !== null) {
            $this->notifyDelete((string) $dirname, true);
        }
        return $result;
    }

    public function createDir($dirname, Config $config)
    {
        return $this->local->createDir($dirname, $config);
    }

    public function setVisibility($path, $visibility)
    {
        return $this->local->setVisibility($path, $visibility);
    }

    public function has($path)
    {
        return $this->local->has($path);
    }

    public function read($path)
    {
        return $this->local->read($path);
    }

    public function readStream($path)
    {
        return $this->local->readStream($path);
    }

    public function listContents($directory = '', $recursive = false)
    {
        return $this->local->listContents($directory, $recursive);
    }

    public function getMetadata($path)
    {
        return $this->local->getMetadata($path);
    }

    public function getSize($path)
    {
        return $this->local->getSize($path);
    }

    public function getMimetype($path)
    {
        return $this->local->getMimetype($path);
    }

    public function getTimestamp($path)
    {
        return $this->local->getTimestamp($path);
    }

    public function getVisibility($path)
    {
        return $this->local->getVisibility($path);
    }

    private function notifyWrite(string $path, $mimeType): void
    {
        try {
            call_user_func($this->onWrite, $path, is_string($mimeType) && $mimeType !== '' ? $mimeType : null);
        } catch (Throwable $e) {
            error_log('s3Storage: mirror write callback error for "' . $path . '" (' . $e->getMessage() . ')');
        }
    }

    private function notifyDelete(string $path, bool $isDir): void
    {
        try {
            call_user_func($this->onDelete, $path, $isDir);
        } catch (Throwable $e) {
            error_log('s3Storage: mirror delete callback error for "' . $path . '" (' . $e->getMessage() . ')');
        }
    }
}
