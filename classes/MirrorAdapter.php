<?php

/**
 * @file plugins/generic/s3Storage/classes/MirrorAdapter.php
 *
 * Copyright (c) 2026 Stefanus Eko Prasetyo
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class MirrorAdapter
 *
 * @ingroup plugins_generic_s3Storage
 *
 * @brief Local-first write-through Flysystem v3 adapter for Active Backup
 *  (Mirror) mode. Every read/write/delete executes on OJS's primary Local
 *  adapter FIRST; successful writes are then queued to be backed up to S3/R2
 *  on request shutdown (after fastcgi_finish_request when available), with
 *  fail-safe queueing on network/S3 failures so OJS uploads never fail.
 */

namespace APP\plugins\generic\s3Storage\classes;

use League\Flysystem\Config;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemAdapter;

class MirrorAdapter implements FilesystemAdapter
{
    private FilesystemAdapter $local;

    /** @var callable(string, ?string): void */
    private $onWrite;

    /** @var ?callable(string, bool): void */
    private $onDelete;

    private bool $mirrorDelete;

    /**
     * @param FilesystemAdapter $local OJS's primary Local filesystem adapter
     * @param callable $onWrite callback(string $path, ?string $mimeType) invoked AFTER local write succeeds
     * @param ?callable $onDelete optional callback(string $path, bool $isDir) invoked AFTER local delete when $mirrorDelete is true
     * @param bool $mirrorDelete false (default) keeps backup copies in bucket when deleted locally
     */
    public function __construct(
        FilesystemAdapter $local,
        callable $onWrite,
        ?callable $onDelete = null,
        bool $mirrorDelete = false
    ) {
        $this->local = $local;
        $this->onWrite = $onWrite;
        $this->onDelete = $onDelete;
        $this->mirrorDelete = $mirrorDelete;
    }

    public function fileExists(string $path): bool
    {
        return $this->local->fileExists($path);
    }

    public function directoryExists(string $path): bool
    {
        return $this->local->directoryExists($path);
    }

    public function write(string $path, string $contents, Config $config): void
    {
        // Always write locally FIRST.
        $this->local->write($path, $contents, $config);
        $this->notifyWrite($path, $config->get('mimetype'));
    }

    public function writeStream(string $path, $contents, Config $config): void
    {
        // Always write locally FIRST.
        $this->local->writeStream($path, $contents, $config);
        $this->notifyWrite($path, $config->get('mimetype'));
    }

    public function read(string $path): string
    {
        return $this->local->read($path);
    }

    public function readStream(string $path)
    {
        return $this->local->readStream($path);
    }

    public function delete(string $path): void
    {
        // Always delete locally FIRST.
        $this->local->delete($path);
        if ($this->mirrorDelete && $this->onDelete !== null) {
            try {
                ($this->onDelete)($path, false);
            } catch (\Throwable $e) {
                error_log('s3Storage: mirror delete callback error for "' . $path . '" (' . $e->getMessage() . ')');
            }
        }
    }

    public function deleteDirectory(string $path): void
    {
        $this->local->deleteDirectory($path);
        if ($this->mirrorDelete && $this->onDelete !== null) {
            try {
                ($this->onDelete)($path, true);
            } catch (\Throwable $e) {
                error_log('s3Storage: mirror deleteDirectory callback error for "' . $path . '" (' . $e->getMessage() . ')');
            }
        }
    }

    public function createDirectory(string $path, Config $config): void
    {
        $this->local->createDirectory($path, $config);
    }

    public function setVisibility(string $path, string $visibility): void
    {
        $this->local->setVisibility($path, $visibility);
    }

    public function visibility(string $path): FileAttributes
    {
        return $this->local->visibility($path);
    }

    public function mimeType(string $path): FileAttributes
    {
        return $this->local->mimeType($path);
    }

    public function lastModified(string $path): FileAttributes
    {
        return $this->local->lastModified($path);
    }

    public function fileSize(string $path): FileAttributes
    {
        return $this->local->fileSize($path);
    }

    public function listContents(string $path, bool $deep): iterable
    {
        return $this->local->listContents($path, $deep);
    }

    public function move(string $source, string $destination, Config $config): void
    {
        // Always move locally FIRST.
        $this->local->move($source, $destination, $config);
        $this->notifyWrite($destination, $config->get('mimetype'));
        if ($this->mirrorDelete && $this->onDelete !== null) {
            try {
                ($this->onDelete)($source, false);
            } catch (\Throwable $e) {
                error_log('s3Storage: mirror move-delete callback error for "' . $source . '" (' . $e->getMessage() . ')');
            }
        }
    }

    public function copy(string $source, string $destination, Config $config): void
    {
        // Always copy locally FIRST.
        $this->local->copy($source, $destination, $config);
        $this->notifyWrite($destination, $config->get('mimetype'));
    }

    private function notifyWrite(string $path, $mimeType): void
    {
        try {
            ($this->onWrite)($path, is_string($mimeType) && $mimeType !== '' ? $mimeType : null);
        } catch (\Throwable $e) {
            // Never fail OJS local upload if backup enqueueing hits an error
            error_log('s3Storage: mirror write callback error for "' . $path . '" (' . $e->getMessage() . ')');
        }
    }
}
