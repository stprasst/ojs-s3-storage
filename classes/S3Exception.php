<?php

/**
 * @file plugins/generic/s3Storage/classes/S3Exception.php
 *
 * Copyright (c) 2026 Stefanus Eko Prasetyo
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class S3Exception
 *
 * @ingroup plugins_generic_s3Storage
 *
 * @brief Exception thrown by the S3Client for transport and API errors.
 */

namespace APP\plugins\generic\s3Storage\classes;

class S3Exception extends \Exception
{
    /** @var int HTTP status code, 0 for transport errors */
    private int $status;

    /** @var string S3 error code from the XML error response, e.g. NoSuchKey */
    private string $s3Code;

    public function __construct(string $message, int $status = 0, string $s3Code = '')
    {
        parent::__construct($message);
        $this->status = $status;
        $this->s3Code = $s3Code;
    }

    public function getStatus(): int
    {
        return $this->status;
    }

    public function getS3Code(): string
    {
        return $this->s3Code;
    }
}
