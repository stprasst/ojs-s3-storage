<?php

/**
 * @file plugins/generic/s3Storage/index.php
 *
 * Copyright (c) 2026 Stefanus Eko Prasetyo
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @ingroup plugins_generic_s3Storage
 *
 * @brief Wrapper for S3 Object Storage plugin (OJS 3.3.x).
 */

require_once('S3StoragePlugin.inc.php');

return new S3StoragePlugin();
