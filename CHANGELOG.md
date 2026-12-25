# Changelog

All notable changes to **OJS S3 Object Storage (`s3Storage`)** are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

### Branch & Release Tag Matrix

| OJS Version | Git Branch | Release Tag Suffix | PHP Support | Task Scheduler |
|---|---|---|---|---|
| **OJS 3.5.x** | `stable-3_5_0` | `vX.Y.Z-ojs35` | PHP 8.2 – 8.4 | Laravel `HasTaskScheduler` (`PKPScheduler`) |
| **OJS 3.4.x** | `main` | `vX.Y.Z` | PHP 8.0 – 8.4 | `AcronPlugin` (`scheduledTasks.xml`) |
| **OJS 3.3.x** | `stable-3_3_0` | `vX.Y.Z-ojs33` | PHP 7.4 – 8.5 | `AcronPlugin` (`scheduledTasks.xml`) |

---

## [1.5.1] - 2026-12-25

### Added
- **Scheduled Auto-Retry for Active Backup (`MirrorRetryTask`)**:
  - Automatically sweeps `failedMirrorQueue` hourly (up to 50 files per run) without requiring server crontab access.
  - Uses `AcronPlugin::parseCronTab` + `scheduledTasks.xml` on OJS 3.3 & OJS 3.4, and `HasTaskScheduler` / `PKPScheduler` on OJS 3.5.
- **OJS 3.5.x dedicated branch (`stable-3_5_0`)**:
  - Updated for OJS 3.5 APIs (`PKP\notification\Notification`, `PKP\plugins\interfaces\HasTaskScheduler`, strictly typed `ScheduledTask`, PHP 8.2–8.4 CI matrix, and automated `v*-ojs35` releases).
- **`CHANGELOG.md`** documenting all releases and OJS compatibility branches.

---

## [1.5.0] - 2026-12-25

### Added
- **3-Option `Storage mode`** (`Disabled`, `Active Backup / Mirror`, `Offload`) replacing the single `offloadEnabled` checkbox while preserving full backward compatibility.
- **Active Backup / Mirror Mode (`MirrorAdapter` / `S3MirrorAdapter`)**:
  - Local-first write-through adapter: every upload is written to local disk **first**, then mirrored asynchronously to S3/R2 on PHP shutdown (`fastcgi_finish_request()` supported on PHP-FPM) with MD5 ETag verification.
  - Safe delete default: deleting a file in OJS keeps the backup copy in the bucket unless `mirrorDelete` is explicitly enabled.
  - Configurable `mirrorTimeout` (`5–120s`) and `mirrorRetries` (`0–5` automatic retries with exponential backoff).
  - Fail-safe `failedMirrorQueue` persisted in `plugin_settings` with one-click **Retry failed backups** and **Clear queue** actions in Settings.

---

## [1.4.2] - 2026-12-25

### Added
- Enriched Storage Health Audit & CSV exports with `journal_id`, `journal_path`, `journal_name`, `article_title`, human-readable `file_stage_name` (`galley_proof`, `submission`, `review_file`, `copyedit`, etc.), and `is_active_published_galley` (`yes`/`no`).
- Dedicated **`Missing active published galleys (critical)`** counter and inline alert list in the Audit UI.
- Direct **Download missing files CSV (with journal & title)** button inside the Storage Health Audit panel.

---

## [1.4.1] - 2026-12-25

### Fixed
- Rendered all migration, verified local cleanup, and restore progress bars using a self-contained full-width `.s3StorageProgress` component so labels (`0 / N (0%)`) stay on a single line at `0%`.

---

## [1.4.0] - 2026-12-25

### Added
- **Full CSV Error Report Export** (`verb=exportErrors`) with OWASP CSV Formula Injection protection (`sanitizeCsvCell()`) and scrollable error log box (up to 100 entries) in Settings UI.
- **Pause/Stop** button on all batch web operations, unsaved-change warning before migration, and dedicated **Verify & Clean Local Copies** tool (`verb=cleanLocalBatch` & `tools/migrate.php --clean-local`).
- **Reverse Migration / Restore (`S3/R2 → Local Disk`)** in Web UI (`verb=restoreBatch`) and CLI (`tools/migrate.php --restore`) with atomic temp writes and MD5/size verification.
- **Storage Health Audit & Orphan Object Cleaner** (`StorageAuditor` / `S3StorageAuditor`, Web UI + `tools/audit.php` CLI) with batch `DeleteObjects` and empty-DB safety guard.
- **CORS Policy Generator & Live Browser Self-Test** (`verb=testCors` + `verb=cleanupCorsProbe`) tailored to the site's exact origin.
- **Bucket-to-Bucket S3 Migration CLI (`tools/syncBuckets.php`)** supporting zero-bandwidth server-side `CopyObject` on the same endpoint and O(1)-RAM streaming across providers.
- Empty object-key validation guard (`S3Client::requireObjectKey()`) on all object-level operations.

### Fixed
- Removed redundant `$plugin->register()` call in CLI tools so OJS 3.4 CLI execution does not trigger theme/request bootstrapping errors.

---

## [1.3.4-ojs33] - 2026-12-25

### Fixed (OJS 3.3.x)
- Fixed `File::download` hook handler on OJS 3.3 where `$args[0]` is `string $path` (rather than `stdClass $file` as in OJS 3.4), resolving empty presigned object paths (`501 Not Implemented` on Cloudflare R2) and restoring proper `Content-Type` headers.

---

## [1.3.3] - 2026-12-25

### Fixed
- Pre-formatted migration error lines in PHP (`$migrateState.errorLines`) to avoid Smarty `implode` argument-order `TypeError` on PHP 8+ when reopening Settings after migration errors.

---

## [1.3.2] - 2026-12-25

### Added
- Masked `••••••••••••••••••••` placeholder indicator when `secretAccessKey` is already saved.
- Explicit diagnostic message when local `files_dir` does not exist during migration.

---

## [1.3.1] - 2026-12-25

### Fixed
- Added `escape=false` to JavaScript `{url ...}` calls in `settingsForm.tpl` so AJAX `manage()` endpoints receive valid `&` query separators instead of `&amp;` (fixing HTTP 500 on Test Connection / Migration in OJS 3.3 & 3.4).

---

## [1.3.0] - 2026-12-25

### Added
- `ListObjectsV2` bucket pre-indexing in `Migrator` (1,000 objects/call vs per-file `HEAD`).
- Smart `Cache-Control` headers for published open-access galleys vs private/unpublished files in `proxy` mode.
- Streaming `S3Client::iterateKeys()` PHP Generator for O(1) memory usage on large buckets.
- Standalone unit test suite (`tests/run.php`), GitHub Actions CI matrix, and automated OJS `.tar.gz` + `.sha256` GitHub Releases.
- Initial `stable-3_3_0` branch for OJS 3.3.x (Flysystem v1, PHP 7.4–8.5).

---

## [1.2.1] - 2026-12-25

### Security
- Hardened OWASP Top 10 posture: cloud IMDS metadata SSRF blocking (`169.254.169.254`, `metadata.google.internal`, etc.), `submission_id` IDOR scoping on `Decision::validate`, 50 MiB cap on temporary full-text indexing downloads, and bucket-root deletion guard.

---

## [1.2.0] - 2026-12-25

### Added
- Optional **Full-Text Search Indexing** toggle (default OFF) via temporary `sys_get_temp_dir()` staging.
- MD5 ETag integrity verification in `Migrator`.
- Exponential backoff retry on transient `429`/`5xx`/cURL transport errors.
- `304 Not Modified` (`If-None-Match`) and HTTP `Range` / `206 Partial Content` streaming in `proxy` mode.
- CLI migrator (`tools/migrate.php`) and S3 batch `DeleteObjects` (up to 1,000 keys/request).

---

## [1.1.0] - 2026-12-25

### Added
- Just-in-time local attachment staging (`Decision::validate` on OJS 3.4 / `Mail::send` on OJS 3.3) with automatic shutdown cleanup so editorial decision email attachments work seamlessly while offload is active.

---

## [1.0.0] - 2026-12-25

### Added
- Initial public release of **S3 Object Storage (`s3Storage`)** for OJS 3.4.x+: zero-dependency AWS SigV4 `S3Client` (cURL keep-alive, multipart uploads ≥ 64 MB), Flysystem v3 `S3Adapter`, AES-256-GCM encryption at rest for `secretAccessKey`, `proxy`/`presigned`/`redirect` serving modes, resumable web migrator, and English + Indonesian translations.
