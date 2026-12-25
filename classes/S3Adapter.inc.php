<?php

/**
 * @file plugins/generic/s3Storage/classes/S3Adapter.inc.php
 *
 * Copyright (c) 2026 Stefanus Eko Prasetyo
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class S3Adapter
 *
 * @ingroup plugins_generic_s3Storage
 *
 * @brief League Flysystem v1 adapter (for OJS 3.3.x) backed by S3Client.
 *  Swapped in for OJS's Local adapter via the File::adapter hook.
 *  Compatible with PHP 7.4 through PHP 8.5.
 */

use League\Flysystem\Adapter\AbstractAdapter;
use League\Flysystem\AdapterInterface;
use League\Flysystem\Config;
use League\Flysystem\Util\MimeType;

require_once __DIR__ . '/S3Client.inc.php';

class S3Adapter extends AbstractAdapter
{
    private S3Client $client;

    public function __construct(S3Client $client)
    {
        $this->client = $client;
    }

    /**
     * @copydoc AdapterInterface::write()
     */
    public function write($path, $contents, Config $config)
    {
        $stream = fopen('php://temp', 'r+b');
        fwrite($stream, (string) $contents);
        rewind($stream);
        try {
            $result = $this->writeStream($path, $stream, $config);
            if (is_array($result)) {
                $result['size'] = strlen((string) $contents);
            }
            return $result;
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    /**
     * @copydoc AdapterInterface::writeStream()
     */
    public function writeStream($path, $resource, Config $config)
    {
        $mimeType = $config->get('mimetype')
            ?: $this->detectMimeTypeFromPath((string) $path);
        try {
            $this->client->putObject((string) $path, $resource, null, $mimeType);
            return [
                'type' => 'file',
                'path' => (string) $path,
                'mimetype' => $mimeType,
            ];
        } catch (S3Exception $e) {
            return false;
        }
    }

    /**
     * @copydoc AdapterInterface::update()
     */
    public function update($path, $contents, Config $config)
    {
        return $this->write($path, $contents, $config);
    }

    /**
     * @copydoc AdapterInterface::updateStream()
     */
    public function updateStream($path, $resource, Config $config)
    {
        return $this->writeStream($path, $resource, $config);
    }

    /**
     * @copydoc AdapterInterface::rename()
     */
    public function rename($path, $newpath)
    {
        try {
            $this->client->copyObject((string) $path, (string) $newpath);
            $this->client->deleteObject((string) $path);
            return true;
        } catch (S3Exception $e) {
            return false;
        }
    }

    /**
     * @copydoc AdapterInterface::copy()
     */
    public function copy($path, $newpath)
    {
        try {
            $this->client->copyObject((string) $path, (string) $newpath);
            return true;
        } catch (S3Exception $e) {
            return false;
        }
    }

    /**
     * @copydoc AdapterInterface::delete()
     */
    public function delete($path)
    {
        try {
            $this->client->deleteObject((string) $path);
            return true;
        } catch (S3Exception $e) {
            return false;
        }
    }

    /**
     * @copydoc AdapterInterface::deleteDir()
     */
    public function deleteDir($dirname)
    {
        $prefix = $this->normalizeDirPrefix((string) $dirname);
        if ($prefix === '') {
            // Safety guard: never allow wiping the entire bucket root.
            return false;
        }
        try {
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
            return true;
        } catch (S3Exception $e) {
            return false;
        }
    }

    /**
     * @copydoc AdapterInterface::createDir()
     */
    public function createDir($dirname, Config $config)
    {
        return ['path' => (string) $dirname, 'type' => 'dir'];
    }

    /**
     * @copydoc AdapterInterface::setVisibility()
     */
    public function setVisibility($path, $visibility)
    {
        return ['path' => (string) $path, 'visibility' => (string) $visibility];
    }

    /**
     * @copydoc ReadInterface::has()
     */
    public function has($path)
    {
        try {
            return $this->client->objectExists((string) $path);
        } catch (S3Exception $e) {
            return false;
        }
    }

    /**
     * @copydoc ReadInterface::read()
     */
    public function read($path)
    {
        $stream = fopen('php://temp', 'w+b');
        try {
            $this->client->getObject((string) $path, $stream);
        } catch (S3Exception $e) {
            fclose($stream);
            return false;
        }
        rewind($stream);
        $contents = stream_get_contents($stream);
        fclose($stream);
        return [
            'type' => 'file',
            'path' => (string) $path,
            'contents' => $contents !== false ? $contents : '',
        ];
    }

    /**
     * @copydoc ReadInterface::readStream()
     */
    public function readStream($path)
    {
        try {
            return [
                'type' => 'file',
                'path' => (string) $path,
                'stream' => $this->client->readObjectToStream((string) $path),
            ];
        } catch (S3Exception $e) {
            return false;
        }
    }

    /**
     * @copydoc ReadInterface::listContents()
     */
    public function listContents($directory = '', $recursive = false)
    {
        $prefix = $this->normalizeDirPrefix((string) $directory);
        $prefixLen = strlen($prefix);
        $seenDirs = [];
        $results = [];
        try {
            foreach ($this->client->iterateKeys($prefix) as $object) {
                $key = $object['key'];
                if (!$recursive) {
                    $relative = ($prefix !== '' && strncmp($key, $prefix, $prefixLen) === 0)
                        ? substr($key, $prefixLen)
                        : $key;
                    $slashPos = strpos($relative, '/');
                    if ($slashPos !== false) {
                        $dirPath = $prefix . substr($relative, 0, $slashPos);
                        if (!isset($seenDirs[$dirPath])) {
                            $seenDirs[$dirPath] = true;
                            $results[] = [
                                'type' => 'dir',
                                'path' => $dirPath,
                            ];
                        }
                        continue;
                    }
                }
                $results[] = [
                    'type' => 'file',
                    'path' => $key,
                    'size' => (int) $object['size'],
                    'timestamp' => strtotime($object['lastModified']) ?: 0,
                ];
            }
        } catch (S3Exception $e) {
            return [];
        }
        return $results;
    }

    /**
     * @copydoc ReadInterface::getMetadata()
     */
    public function getMetadata($path)
    {
        try {
            $head = $this->client->headObject((string) $path);
        } catch (S3Exception $e) {
            return false;
        }
        $mimeType = $head['contentType'] ?? '';
        if ($mimeType === '' || $mimeType === 'application/octet-stream') {
            $mimeType = $this->detectMimeTypeFromPath((string) $path);
        }
        return [
            'type' => 'file',
            'path' => (string) $path,
            'size' => (int) $head['size'],
            'mimetype' => $mimeType,
            'timestamp' => strtotime($head['lastModified']) ?: 0,
        ];
    }

    /**
     * @copydoc ReadInterface::getSize()
     */
    public function getSize($path)
    {
        return $this->getMetadata($path);
    }

    /**
     * @copydoc ReadInterface::getMimetype()
     */
    public function getMimetype($path)
    {
        return $this->getMetadata($path);
    }

    /**
     * @copydoc ReadInterface::getTimestamp()
     */
    public function getTimestamp($path)
    {
        return $this->getMetadata($path);
    }

    /**
     * @copydoc ReadInterface::getVisibility()
     */
    public function getVisibility($path)
    {
        return [
            'path' => (string) $path,
            'visibility' => AdapterInterface::VISIBILITY_PRIVATE,
        ];
    }

    private function detectMimeTypeFromPath(string $path): string
    {
        if (class_exists(MimeType::class)) {
            $detected = MimeType::detectByFilename($path);
            if (!empty($detected)) {
                return (string) $detected;
            }
        }
        $ext = strtolower((string) pathinfo($path, PATHINFO_EXTENSION));
        $map = [
            'pdf' => 'application/pdf',
            'html' => 'text/html',
            'htm' => 'text/html',
            'xml' => 'application/xml',
            'txt' => 'text/plain',
            'csv' => 'text/csv',
            'doc' => 'application/msword',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'xls' => 'application/vnd.ms-excel',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'png' => 'image/png',
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'svg' => 'image/svg+xml',
            'zip' => 'application/zip',
            'epub' => 'application/epub+zip',
            'css' => 'text/css',
            'js' => 'application/javascript',
        ];
        return $map[$ext] ?? 'application/octet-stream';
    }

    private function normalizeDirPrefix(string $path): string
    {
        $trimmed = trim($path, '/');
        return $trimmed === '' ? '' : $trimmed . '/';
    }
}
