<?php

/**
 * @file plugins/generic/s3Storage/classes/S3Adapter.php
 *
 * Copyright (c) 2026 Stefanus Eko Prasetyo
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class S3Adapter
 *
 * @ingroup plugins_generic_s3Storage
 *
 * @brief League Flysystem v3 adapter backed by the plugin's S3Client
 *  (Cloudflare R2 / any S3-compatible endpoint). Swapped in for OJS's
 *  LocalFilesystemAdapter through the File::adapter hook so every file
 *  handled by PKPFileService lands in the bucket instead of local disk.
 */

namespace APP\plugins\generic\s3Storage\classes;

use League\Flysystem\Config;
use League\Flysystem\DirectoryAttributes;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\UnableToCopyFile;
use League\Flysystem\UnableToDeleteFile;
use League\Flysystem\UnableToListContents;
use League\Flysystem\UnableToMoveFile;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToRetrieveMetadata;
use League\Flysystem\UnableToWriteFile;
use League\Flysystem\Visibility;
use League\MimeTypeDetection\ExtensionMimeTypeDetector;

class S3Adapter implements FilesystemAdapter
{
    private S3Client $client;

    private ExtensionMimeTypeDetector $mimeDetector;

    public function __construct(S3Client $client)
    {
        $this->client = $client;
        $this->mimeDetector = new ExtensionMimeTypeDetector();
    }

    /**
     * @copydoc FilesystemAdapter::fileExists()
     */
    public function fileExists(string $path): bool
    {
        try {
            return $this->client->objectExists($path);
        } catch (S3Exception $e) {
            return false;
        }
    }

    /**
     * @copydoc FilesystemAdapter::directoryExists()
     */
    public function directoryExists(string $path): bool
    {
        try {
            foreach ($this->client->iterateKeys($this->normalizeDirPrefix($path), 1) as $_) {
                return true;
            }
            return false;
        } catch (S3Exception $e) {
            return false;
        }
    }

    /**
     * @copydoc FilesystemAdapter::write()
     */
    public function write(string $path, string $contents, Config $config): void
    {
        $stream = fopen('php://temp', 'r+b');
        fwrite($stream, $contents);
        rewind($stream);
        try {
            $this->writeStream($path, $stream, $config);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    /**
     * @copydoc FilesystemAdapter::writeStream()
     */
    public function writeStream(string $path, $contents, Config $config): void
    {
        $mimeType = $config->get('mimetype')
            ?? $this->mimeDetector->detectMimeTypeFromPath($path)
            ?? 'application/octet-stream';
        try {
            $this->client->putObject($path, $contents, null, $mimeType);
        } catch (S3Exception $e) {
            throw UnableToWriteFile::atLocation($path, $e->getMessage());
        }
    }

    /**
     * @copydoc FilesystemAdapter::read()
     */
    public function read(string $path): string
    {
        $stream = fopen('php://temp', 'w+b');
        try {
            $this->client->getObject($path, $stream);
        } catch (S3Exception $e) {
            fclose($stream);
            throw UnableToReadFile::fromLocation($path, $e->getMessage());
        }
        rewind($stream);
        $content = stream_get_contents($stream);
        fclose($stream);
        return $content;
    }

    /**
     * @copydoc FilesystemAdapter::readStream()
     */
    public function readStream(string $path)
    {
        try {
            return $this->client->readObjectToStream($path);
        } catch (S3Exception $e) {
            throw UnableToReadFile::fromLocation($path, $e->getMessage());
        }
    }

    /**
     * @copydoc FilesystemAdapter::delete()
     */
    public function delete(string $path): void
    {
        try {
            $this->client->deleteObject($path);
        } catch (S3Exception $e) {
            throw UnableToDeleteFile::atLocation($path, $e->getMessage());
        }
    }

    /**
     * @copydoc FilesystemAdapter::deleteDirectory()
     */
    public function deleteDirectory(string $path): void
    {
        $prefix = $this->normalizeDirPrefix($path);
        if ($prefix === '') {
            // Safety guard: never allow wiping the entire bucket root.
            throw UnableToDeleteFile::atLocation($path, 'Refusing to delete the bucket root directory.');
        }
        try {
            // Stream keys in DELETE_BATCH_SIZE chunks to keep memory O(1)
            // even when deleting directories containing tens of thousands of objects.
            $batch = [];
            foreach ($this->client->iterateKeys($prefix) as $object) {
                $batch[] = $object['key'];
                if (count($batch) >= S3Client::DELETE_BATCH_SIZE) {
                    $this->client->deleteObjects($batch);
                    $batch = [];
                }
            }
            if (!empty($batch)) {
                $this->client->deleteObjects($batch);
            }
        } catch (S3Exception $e) {
            throw UnableToDeleteFile::atLocation($path, $e->getMessage());
        }
    }

    /**
     * @copydoc FilesystemAdapter::createDirectory()
     */
    public function createDirectory(string $path, Config $config): void
    {
        // Object storage has no real directories; nothing to do.
    }

    /**
     * @copydoc FilesystemAdapter::mimeType()
     */
    public function mimeType(string $path): FileAttributes
    {
        try {
            $head = $this->client->headObject($path);
        } catch (S3Exception $e) {
            throw UnableToRetrieveMetadata::mimeType($path, $e->getMessage());
        }
        $mimeType = $head['contentType'] ?? '';
        // Objects stored without a useful content type fall back to
        // extension-based detection, matching OJS's local behavior.
        if ($mimeType === '' || $mimeType === 'application/octet-stream') {
            $mimeType = $this->mimeDetector->detectMimeTypeFromPath($path) ?: 'application/octet-stream';
        }
        return new FileAttributes($path, null, null, null, $mimeType);
    }

    /**
     * @copydoc FilesystemAdapter::fileSize()
     */
    public function fileSize(string $path): FileAttributes
    {
        try {
            $head = $this->client->headObject($path);
        } catch (S3Exception $e) {
            throw UnableToRetrieveMetadata::fileSize($path, $e->getMessage());
        }
        return new FileAttributes($path, $head['size']);
    }

    /**
     * @copydoc FilesystemAdapter::lastModified()
     */
    public function lastModified(string $path): FileAttributes
    {
        try {
            $head = $this->client->headObject($path);
        } catch (S3Exception $e) {
            throw UnableToRetrieveMetadata::lastModified($path, $e->getMessage());
        }
        return new FileAttributes($path, null, null, strtotime($head['lastModified']) ?: null);
    }

    /**
     * @copydoc FilesystemAdapter::visibility()
     */
    public function visibility(string $path): FileAttributes
    {
        // Objects are reached through OJS's access control; the bucket
        // itself may be private or public depending on the serve mode.
        return new FileAttributes($path, null, Visibility::PRIVATE);
    }

    /**
     * @copydoc FilesystemAdapter::setVisibility()
     */
    public function setVisibility(string $path, string $visibility): void
    {
        // Not applicable to object storage; accepted silently.
    }

    /**
     * @copydoc FilesystemAdapter::listContents()
     */
    public function listContents(string $path, bool $deep): iterable
    {
        $prefix = $this->normalizeDirPrefix($path);
        $seenDirs = [];
        try {
            foreach ($this->client->iterateKeys($prefix) as $object) {
                $key = $object['key'];
                if (!$deep) {
                    $relative = $prefix !== '' && str_starts_with($key, $prefix)
                        ? substr($key, strlen($prefix))
                        : $key;
                    $slashPos = strpos($relative, '/');
                    if ($slashPos !== false) {
                        $dirPath = $prefix . substr($relative, 0, $slashPos);
                        if (!isset($seenDirs[$dirPath])) {
                            $seenDirs[$dirPath] = true;
                            yield new DirectoryAttributes($dirPath);
                        }
                        continue;
                    }
                }
                yield new FileAttributes(
                    $key,
                    $object['size'],
                    null,
                    strtotime($object['lastModified']) ?: null
                );
            }
        } catch (S3Exception $e) {
            throw UnableToListContents::atLocation($path, $deep, $e);
        }
    }

    /**
     * Newer Flysystem 3 releases renamed listContents to list(); kept as
     * an alias so the adapter satisfies either interface version.
     */
    public function list(string $path, bool $deep, Config $config): iterable
    {
        return $this->listContents($path, $deep);
    }

    /**
     * @copydoc FilesystemAdapter::move()
     */
    public function move(string $source, string $destination, Config $config): void
    {
        try {
            $this->client->copyObject($source, $destination);
            $this->client->deleteObject($source);
        } catch (S3Exception $e) {
            throw UnableToMoveFile::fromLocationTo($source, $destination, $e->getMessage());
        }
    }

    /**
     * @copydoc FilesystemAdapter::copy()
     */
    public function copy(string $source, string $destination, Config $config): void
    {
        try {
            $this->client->copyObject($source, $destination);
        } catch (S3Exception $e) {
            throw UnableToCopyFile::fromLocationTo($source, $destination, $e->getMessage());
        }
    }

    /**
     * Ensure a directory prefix ends with "/" (except root) so prefix-based
     * operations never bleed into sibling paths like "journals/10" from "journals/1".
     */
    private function normalizeDirPrefix(string $path): string
    {
        $trimmed = trim($path, '/');
        return $trimmed === '' ? '' : $trimmed . '/';
    }
}
