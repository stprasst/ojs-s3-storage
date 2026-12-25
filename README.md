# OJS S3 Object Storage Plugin (`s3Storage`)

[![CI (OJS 3.3)](https://github.com/stprasst/ojs-s3-storage/actions/workflows/ci.yml/badge.svg?branch=stable-3_3_0)](https://github.com/stprasst/ojs-s3-storage/actions/workflows/ci.yml?query=branch%3Astable-3_3_0)
[![OJS Compatibility](https://img.shields.io/badge/OJS-3.3.x-blue.svg)](https://pkp.sfu.ca/software/ojs/)
[![PHP Version](https://img.shields.io/badge/PHP-7.4%20--%208.5-777BB4.svg)](https://www.php.net/)
[![Dependencies](https://img.shields.io/badge/Dependencies-Zero%20(cURL%20only)-brightgreen.svg)](#requirements)
[![License: GPL v3](https://img.shields.io/badge/License-GPLv3-blue.svg)](LICENSE)

> **Branch `stable-3_3_0` (OJS 3.3.x / Flysystem v1 / PHP 7.4–8.5)** — See [CHANGELOG.md](CHANGELOG.md) for release history.
> Looking for **OJS 3.4.x**? Switch to [`main`](https://github.com/stprasst/ojs-s3-storage/tree/main).
> Looking for **OJS 3.5.x**? Switch to [`stable-3_5_0`](https://github.com/stprasst/ojs-s3-storage/tree/stable-3_5_0).

A **zero-dependency** generic site-wide plugin for **Open Journal Systems (OJS) 3.3.x** that stores submission files (manuscripts, review files, galleys, etc.) in any **S3-compatible object storage** — including **Amazon S3**, **Cloudflare R2**, **Wasabi**, **DigitalOcean Spaces**, **Backblaze B2**, and self-hosted **MinIO** — without modifying any OJS core files.

---

## Table of Contents

- [Key Features](#key-features)
- [How It Works](#how-it-works)
- [Requirements](#requirements)
- [Installation](#installation)
- [Settings Overview](#settings-overview)
- [Provider Configuration Guides](#provider-configuration-guides)
  - [Cloudflare R2 (Recommended)](#1-cloudflare-r2-recommended)
  - [Amazon AWS S3](#2-amazon-aws-s3)
  - [Wasabi](#3-wasabi)
  - [DigitalOcean Spaces](#4-digitalocean-spaces)
  - [Backblaze B2](#5-backblaze-b2)
  - [MinIO (Self-Hosted)](#6-minio-self-hosted)
- [Serving Modes & PDF.js CORS Setup](#serving-modes--pdfjs-cors-setup)
- [Safe Production Go-Live Checklist](#safe-production-go-live-checklist)
- [Migration Tuning & CLI Migrator](#migration-tuning--cli-migrator)
- [Security & Backup](#security--backup)
- [Limitations](#limitations)
- [Troubleshooting](#troubleshooting)
- [Building an OJS Release Package](#building-an-ojs-release-package)
- [Repository Structure](#repository-structure)
- [Author & License](#author--license)

---

## Key Features

- **Three Storage Modes (`Disabled`, `Active Backup / Mirror`, `Offload`)** — Run in **Active Backup (Mirror)** mode to keep OJS writing and serving from local disk FIRST while automatically backing up every new upload to S3/R2 on shutdown (with configurable timeout, automatic retries, fail-safe failed-backup retry queue, and optional delete mirroring — default keeps backups safely in bucket!), or switch to **Offload** mode to stop local disk growth completely.
- **Zero core modifications** — Uses official PKP hooks (`File::adapter`, `File::download`, `Mail::send`, and `ArticleSearchIndex::submissionFileChanged`), keeping OJS upgrades safe.
- **Zero external dependencies** — Includes a built-in AWS Signature Version 4 client (`S3Client`) written in pure PHP + `ext-curl` (no AWS SDK, no Composer install required).
- **Email attachments supported** — Automatically stages offloaded submission files just-in-time via `Mail::send` when attached to outgoing emails, then removes the temporary local copy at request shutdown.
- **Three serving modes** — Choose between `proxy` (with **ETag/`304 Not Modified`**, **smart `Cache-Control`** (`public` for published open-access galleys, `private, no-store` for unpublished/review/subscription files), and **HTTP `Range` / `206 Partial Content`** streaming for fast PDF.js loading), **short-lived `presigned` URL redirect** (keeps bucket 100% private while offloading hosting bandwidth), or public `redirect` (strictly scoped to published open-access galleys).
- **Resumable web & CLI migrator, local cleaner & reverse restore** — Migrate existing files via the Admin UI (with **Pause/Stop**, unsaved-change warning, scrollable error log, **full CSV error report export**, and a dedicated **Verify & Clean Local Copies** tool) or `tools/migrate.php` (`--clean-local`, `--restore`, `--dry-run`, `ListObjectsV2` pre-indexing, MD5 ETag verification).
- **Storage health & orphan audit** — Compare OJS's `files` table against your bucket and local disk in the Admin UI or via `tools/audit.php` to inspect storage sizes, detect missing published files, export CSV reports, and batch-delete orphan bucket objects safely.
- **Built-in CORS generator & live browser self-test** — Automatically generates the exact CORS Policy JSON for your OJS origin and verifies cross-origin `GET`/`Range` access directly from the browser for PDF.js Viewer.
- **Bucket-to-bucket S3 migration CLI (`tools/syncBuckets.php`)** — Migrate objects directly between S3 providers or buckets/prefixes with zero-bandwidth server-side copy on the same endpoint and O(1)-RAM streaming across providers.
- **Optional full-text search indexing** — Disabled by default; toggleable in Settings to temporarily stream supported PDF/HTML/TXT files into `sys_get_temp_dir()`, run OJS's `SearchFileParser`, and delete the temp file immediately per file.
- **Large file support** — Files ≥ 64 MB automatically use S3 Multipart Upload in 16 MB chunks, keeping PHP memory usage low.
- **Hardened security** — Site-admin-only management, POST-enforced constant-time CSRF checks, AES-256-GCM encryption at rest for `secretAccessKey`, SSRF/cloud-IMDS endpoint validation, path-traversal protection, bucket-root delete protection, and `X-Content-Type-Options: nosniff`.
- **Performance & reliability optimized** — Persistent cURL Keep-Alive / TLS session reuse, automatic exponential backoff retry on transient `429`/`5xx`/network errors, per-request `HEAD` cache, **O(1)-memory streaming `iterateKeys()` generator**, and S3 batch `DeleteObjects` (up to 1,000 keys per request).
- **Bilingual UI** — Full English (`en`) and Indonesian (`id`) translations included.

---

## How It Works

1. **Storage Adapter Swap (`File::adapter`)** — Replaces OJS 3.3's default `Local` Flysystem v1 adapter with `S3Adapter` (`AbstractAdapter`). Existing database paths (`journals/1/articles/...`) map directly to S3 object keys (with an optional `keyPrefix`) — **no database schema changes**.
2. **Download Serving (`File::download`)** — Runs *after* OJS enforces its own authentication and authorization checks, then serves the file via `proxy`, `presigned`, or `redirect`.
3. **Outgoing Email Attachments (`Mail::send`)** — When an outgoing OJS email attaches an offloaded submission file from `files_dir`, the plugin streams the object temporarily into `files_dir` right before `Mail::send()` reads it, then automatically deletes the temporary copy and prunes empty directories at request shutdown.
4. **Resumable Migration** — Iterates through the `files` table in batches, checks if each object already exists with a matching size, uploads missing files with their stored `mimetype`, verifies the uploaded size, and optionally prunes local copies and empty directories.

### What Intentionally Stays on Local Disk

The following small directories remain local because OJS core reads them directly by local filesystem path:
- Issue galleys (`files/journals/<id>/issues/...`)
- Publisher library files (`files/contexts/<id>/library/`)
- Public assets (`public/` — logos, CSS, cover images)
- Temporary & usage stats directories (`files/temp/`, `files/usageStats/`)

---

## Requirements

- **OJS**: 3.3.x (for OJS 3.4.x+, use the `main` branch)
- **PHP**: 7.4 through 8.5
- **PHP Extensions**: `ext-curl`, `ext-openssl` (recommended for AES-256-GCM secret encryption)
- **Accurate server clock**: AWS SigV4 signatures require NTP-synced server time (typical tolerance: ±15 minutes)
- **OJS `config.inc.php`**: Set a unique, non-default `[security] salt` value so `secretAccessKey` is encrypted at rest in `plugin_settings`

---

## Installation

> **Important:** OJS requires the plugin directory name to be exactly **`s3Storage`** (matching `<application>s3Storage</application>` in `version.xml`).

### Option 1: Install via OJS Plugin Upload (Recommended)

1. Download the **`s3Storage-v1.5.1-ojs33.tar.gz`** release archive from the **Releases** page.
2. Log in to OJS as a **Site Administrator**.
3. Go to **Administration → Site Settings → Plugins → Installed Plugins → Upload A New Plugin**.
4. Upload the `.tar.gz` archive and confirm installation.
5. Enable **S3 Object Storage** in the site-wide plugin list, then click **Settings**.

### Option 2: Manual / Git Installation

```bash
cd /path/to/ojs/plugins/generic
git clone -b stable-3_3_0 https://github.com/stprasst/ojs-s3-storage.git s3Storage
```

Then register the plugin version in OJS:

```bash
cd /path/to/ojs
php lib/pkp/tools/installPluginVersion.php plugins/generic/s3Storage/version.xml
```

Enable the plugin under **Administration → Site Settings → Plugins** and open **Settings**.

---

## Settings Overview

Open **Administration → Site Settings → Plugins → S3 Object Storage → Settings**. Settings apply site-wide across all journals.

| Field | Description |
|---|---|
| **Provider preset** | Helper dropdown to pre-fill endpoint format, region, and path-style defaults. |
| **Endpoint** | Bare S3 API URL (`https://host[:port]`, no trailing slash or path). Use `http://` only for local MinIO. |
| **Bucket** | Exact bucket name (no spaces or slashes). |
| **Region** | Bucket region code. Use `auto` for Cloudflare R2; for other providers, **must** match the exact bucket region (e.g. `ap-southeast-1`). |
| **Access key ID / Secret access key** | Scoped read/write credentials for this bucket only. Secret is encrypted at rest (AES-256-GCM) and never echoed back into the HTML form. |
| **Key prefix (optional)** | Virtual folder prefix inside the bucket (e.g. `ojs` → `ojs/journals/1/...`). Useful when sharing a bucket. |
| **Path-style addressing** | Checked: `endpoint/bucket/key`. Unchecked (virtual-hosted): `bucket.endpoint/key`. Check for R2, Wasabi, DO, B2, MinIO; uncheck for AWS S3. |
| **Verify TLS certificate** | Keep enabled in production. Disable only for local self-signed MinIO testing. |
| **Storage mode** | `Disabled` (local only), `Active Backup / Mirror` (local disk primary + automatic real-time backup to bucket on shutdown with retry queue), or `Offload` (bucket primary; enable last after migrating existing files). |
| **Active Backup options** | Optional delete mirroring (unchecked by default so deleted local files remain backed up), per-request backup timeout (`5–120s`), automatic retry count (`0–5`), and a **Failed / pending automatic backups** retry queue panel. |
| **Serving mode** | `proxy` (default), `presigned` (recommended for saving bandwidth on a private bucket), or `redirect` (public URL for published open-access galleys only). |
| **Public base URL** | Used **only** by `redirect` mode. Public bucket/CDN base URL (`keyPrefix` is appended automatically). |
| **Enable full-text file search indexing** | Optional (default **OFF**). When enabled, downloads supported PDF/HTML/TXT files temporarily into `sys_get_temp_dir()` for OJS full-text search indexing and deletes them immediately afterwards. |
| **Delete local files after verified upload** | Removes local copy + empty parent folders during migration once MD5 ETag / size is verified in the bucket (requires confirmation). Keep unchecked on your first pass. |
| **Files per batch** | Number of files processed per AJAX migration request (default `25`, max `500`). |

---

## Provider Configuration Guides

### 1. Cloudflare R2 (Recommended)

Zero egress fees — ideal for journals with high PDF download volume.

1. In the Cloudflare Dashboard, open **R2 Object Storage → Create bucket** (e.g. `ojs-files`). Note your **Account ID**.
2. Go to **R2 → Manage R2 API Tokens → Create API Token**:
   - **Permissions**: *Object Read & Write*
   - **Specify bucket**: Select only your OJS bucket
   - Save the generated **Access Key ID** and **Secret Access Key**.
3. Plugin settings:

   | Setting | Value |
   |---|---|
   | Endpoint | `https://<ACCOUNT_ID>.r2.cloudflarestorage.com` |
   | Region | `auto` |
   | Path-style addressing | Checked |
   | Key prefix | Optional (e.g. `ojs`) |

4. For **bandwidth offload**, either:
   - Choose **`presigned`** serving mode (keeps bucket **100% private** — recommended), or
   - Enable a custom domain under bucket **Settings → Public access** (e.g. `https://cdn.yourjournal.org`), enter it in **Public base URL**, and select **`redirect`** mode.

---

### 2. Amazon AWS S3

> Note: AWS S3 charges for outbound data transfer (egress).

1. Create a bucket in the **S3 Console** in the region closest to your users (e.g. `ap-southeast-1`). Keep **Block all public access** enabled when using `proxy` or `presigned` mode.
2. Create an **IAM User** (programmatic access) with the following least-privilege inline policy (replace `YOUR-BUCKET-NAME`):

   ```json
   {
     "Version": "2012-10-17",
     "Statement": [
       {
         "Effect": "Allow",
         "Action": [
           "s3:PutObject",
           "s3:GetObject",
           "s3:DeleteObject",
           "s3:AbortMultipartUpload",
           "s3:ListMultipartUploadParts"
         ],
         "Resource": ["arn:aws:s3:::YOUR-BUCKET-NAME/*"]
       },
       {
         "Effect": "Allow",
         "Action": ["s3:ListBucket", "s3:GetBucketLocation"],
         "Resource": ["arn:aws:s3:::YOUR-BUCKET-NAME"]
       }
     ]
   }
   ```

3. Plugin settings:

   | Setting | Value |
   |---|---|
   | Endpoint | `https://s3.ap-southeast-1.amazonaws.com` (match your region) |
   | Region | `ap-southeast-1` (**must match bucket region exactly**) |
   | Path-style addressing | **Unchecked** (AWS requires virtual-hosted style for newer buckets) |

---

### 3. Wasabi

1. Create a bucket in your preferred region (e.g. `ap-southeast-1`).
2. Create a scoped access key under **Access Keys**.
3. Plugin settings:

   | Setting | Value |
   |---|---|
   | Endpoint | `https://s3.ap-southeast-1.wasabisys.com` (`https://s3.<region>.wasabisys.com`) |
   | Region | `ap-southeast-1` |
   | Path-style addressing | Checked |

---

### 4. DigitalOcean Spaces

1. Create a Space (e.g. region `sgp1` Singapore).
2. Generate keys under **API → Spaces Keys**.
3. Plugin settings:

   | Setting | Value |
   |---|---|
   | Endpoint | `https://sgp1.digitaloceanspaces.com` |
   | Region | `sgp1` |
   | Path-style addressing | Checked |

---

### 5. Backblaze B2

1. Create a **Private** bucket and note the **Endpoint** and **Region** shown on the bucket page (e.g. `s3.us-west-004.backblazeb2.com`, region `us-west-004`).
2. Under **Application Keys → Add a New Application Key**, restrict access to your bucket only and save `keyID` and `applicationKey`.
3. Plugin settings:

   | Setting | Value |
   |---|---|
   | Endpoint | `https://s3.<region>.backblazeb2.com` |
   | Region | Exact region string (e.g. `us-west-004`) |
   | Path-style addressing | Checked |

---

### 6. MinIO (Self-Hosted)

1. Create a bucket and a restricted user policy:

   ```bash
   mc alias set local http://<IP>:9000 <ADMIN> <ADMINPASS>
   mc mb local/ojs-files
   mc admin user add local OJSACCESSKEY OJSSECRET

   cat > ojs-policy.json <<'EOF'
   {
     "Version": "2012-10-17",
     "Statement": [
       {
         "Effect": "Allow",
         "Action": [
           "s3:GetObject",
           "s3:PutObject",
           "s3:DeleteObject",
           "s3:ListBucket",
           "s3:GetBucketLocation",
           "s3:AbortMultipartUpload",
           "s3:ListMultipartUploadParts"
         ],
         "Resource": [
           "arn:aws:s3:::ojs-files/*",
           "arn:aws:s3:::ojs-files"
         ]
       }
     ]
   }
   EOF

   mc admin policy create local ojspolicy ojs-policy.json
   mc admin policy attach local ojspolicy --user OJSACCESSKEY
   ```

2. Plugin settings:

   | Setting | Value |
   |---|---|
   | Endpoint | `https://minio.yourserver.org` (or `http://127.0.0.1:9000` for local dev) |
   | Region | `us-east-1` (or your `MINIO_REGION`) |
   | Path-style addressing | Checked |
   | Verify TLS certificate | Checked in production (uncheck only for local HTTP/self-signed) |

---

## Serving Modes & PDF.js CORS Setup

| Mode | Bucket Visibility | Bandwidth Offload | Access Control | Best For |
|---|---|---|---|---|
| **`proxy`** (default) | Private | No (streams via PHP) | Full OJS auth | Maximum compatibility, zero CORS setup |
| **`presigned`** *(recommended)* | **Private** | **Yes** (HTTP 302) | Full OJS auth (120s signed URL) | Saving hosting bandwidth while keeping unpublished/review/subscription files strictly private |
| **`redirect`** | Public | **Yes** (HTTP 302) | Open-access published galleys only (others fall back to proxy) | CDN-cached public open-access archives (note: any key in a public bucket is technically reachable if known) |

### Required CORS Policy for OJS PDF.js Viewer (`presigned` & `redirect` modes)

OJS's built-in **PDF.js Viewer** (`pdfJsViewer`) fetches PDF files via cross-origin `fetch`/XHR inside an iframe. When using **`presigned`** or **`redirect`** mode, add a CORS rule on your bucket allowing your journal's origin:

```json
[
  {
    "AllowedOrigins": ["https://yourjournal.org"],
    "AllowedMethods": ["GET", "HEAD"],
    "AllowedHeaders": ["*"],
    "ExposeHeaders": ["Content-Length", "Content-Range", "Accept-Ranges", "ETag"],
    "MaxAgeSeconds": 3600
  }
]
```

*(Cloudflare R2: **Bucket → Settings → CORS Policy**; AWS S3: **Bucket → Permissions → Cross-origin resource sharing (CORS)**.)*

---

## Safe Production Go-Live Checklist

Follow these steps in order to avoid downtime or broken downloads:

1. **Full Backup** — Back up both the OJS database and the entire `files/` directory, and verify the backup can be restored.
2. **Verify `config.inc.php` Salt** — Ensure `[security] salt` is set to a unique random string (not `"YouMustSetASecretKeyHere!!"`) so `secretAccessKey` is stored encrypted (AES-256-GCM).
3. **Configure & Test Connection** — Fill in your bucket settings, click **Test connection**, and save with **offload OFF** and **delete local files OFF**.
4. **Migrate Existing Files (Keep Local Copies)** — Click **Start migration** and keep the browser tab open until it reports *"Migration finished"* with zero unexpected errors. (Migration is resumable if interrupted.)
5. **Activate Offload** — Enable **Store new files in the bucket (activate offload)** and save.
6. **Spot-Check Downloads & Uploads** —
   - Download several published PDFs (and open them in PDF.js Viewer if enabled).
   - Upload a new test file in an editorial workflow and verify it appears in the bucket and downloads cleanly.
7. **Reclaim Local Disk Space (Optional)** — Once verified, check **Delete local files after a verified upload**, save, click **Reset progress**, and run **Start migration** once more. Existing bucket objects are verified by size and their local copies are safely removed.

---

## Migration Tuning & CLI Migrator

- **Shared hosting / cPanel**: Set **Files per batch** to `10–25` and ensure `max_execution_time >= 60`.
- **VPS / Dedicated server**: `50–100` files per batch runs significantly faster (persistent cURL keep-alive reuses the TLS connection across every file in the batch, and single-part uploads verify integrity via MD5 ETag with zero extra `HEAD` call).
- **Large files (≥ 64 MB)**: Automatically uploaded via S3 Multipart Upload in 16 MB chunks, safe even with modest PHP `memory_limit`.
- **Interruptions**: Safe to close the tab or retry on network hiccups — clicking **Start migration** resumes from the last processed `file_id`.

### CLI Migrator, Local Cleaner & Reverse Restore (`tools/migrate.php`)

For large journals (10,000+ files / multi-GB archives), run the CLI tool over SSH (`tmux`/`screen`) to avoid web-server and proxy timeouts. It shares checkpoints with the web UI:

```bash
# Check current migration progress
php plugins/generic/s3Storage/tools/migrate.php --status

# Dry-run preview (does not upload or delete anything)
php plugins/generic/s3Storage/tools/migrate.php --dry-run

# Migrate all files in batches of 100 (keeps local copies)
php plugins/generic/s3Storage/tools/migrate.php --batch=100 --no-delete-local

# Verify & delete ONLY local copies already matching in bucket (size + MD5 ETag)
php plugins/generic/s3Storage/tools/migrate.php --clean-local --batch=100

# Reverse migration: download objects from S3/R2 bucket back into local files_dir
php plugins/generic/s3Storage/tools/migrate.php --restore --batch=100
```

### Storage Health Audit & Orphan Cleaner CLI (`tools/audit.php`)

```bash
# Print full bucket vs local disk vs OJS DB health summary
php plugins/generic/s3Storage/tools/audit.php

# Export all missing files (with Published status) and orphan objects to CSV
php plugins/generic/s3Storage/tools/audit.php --export-csv=/tmp/s3-audit.csv

# Preview and delete orphan objects from the bucket (objects absent from OJS `files` table)
php plugins/generic/s3Storage/tools/audit.php --delete-orphans --dry-run
php plugins/generic/s3Storage/tools/audit.php --delete-orphans
```

### Bucket-to-Bucket S3 Migration CLI (`tools/syncBuckets.php`)

Migrate directly from another S3 provider (e.g. Wasabi/MinIO/AWS S3 → Cloudflare R2) or change bucket/keyPrefix. Uses **zero-bandwidth server-side copy** when source and destination share the same endpoint, and **O(1)-RAM streaming** across providers:

```bash
# Pass secrets via environment variables to keep them out of shell history
export S3_DST_SECRET="your-destination-secret"

# Dry-run preview from the currently configured OJS bucket to a new R2 bucket
php plugins/generic/s3Storage/tools/syncBuckets.php --source=current \
  --dst-endpoint=https://<ACCOUNT_ID>.r2.cloudflarestorage.com \
  --dst-bucket=new-bucket --dst-region=auto --dst-key=<ACCESS_KEY_ID> --dry-run

# Sync only files referenced in OJS's `files` table
php plugins/generic/s3Storage/tools/syncBuckets.php --source=current \
  --dst-endpoint=https://<ACCOUNT_ID>.r2.cloudflarestorage.com \
  --dst-bucket=new-bucket --dst-region=auto --dst-key=<ACCESS_KEY_ID> --db-only

# Verify destination matches source (zero writes)
php plugins/generic/s3Storage/tools/syncBuckets.php --source=current \
  --dst-endpoint=https://<ACCOUNT_ID>.r2.cloudflarestorage.com \
  --dst-bucket=new-bucket --dst-region=auto --dst-key=<ACCESS_KEY_ID> --verify-only
```

---

## Security & Backup

- **Least-privilege IAM**: Always issue a dedicated key scoped to a single bucket. Never use account-level root/master credentials.
- **Secret encryption at rest**: `secretAccessKey` is encrypted with **AES-256-GCM** using a key derived from `[security] salt` in `config.inc.php`, and is never rendered back into the settings form HTML. If you rotate `[security] salt` in `config.inc.php`, re-enter and save your `secretAccessKey` in plugin settings.
- **Enable Bucket Versioning**: Turning on object versioning (supported by R2, AWS S3, Backblaze B2, MinIO) protects against accidental file deletion in OJS.
- **Do not delete `files/` manually**: Even after reclaiming submission file space, OJS still uses `files/` for `temp/`, `usageStats/`, issue galleys, and library files.
- **Back up your bucket**: Once offload is active and local copies are removed, the bucket is the sole copy of your submission files. Configure cross-region replication or scheduled `rclone` backups.

---

## Limitations

- **Full-text file search indexing (disabled by default)**: Because full-text extraction requires downloading files temporarily from S3, it is turned **OFF** by default to avoid extra egress/CPU. You can enable **Enable full-text file search indexing** in plugin Settings if you want OJS to index text inside PDF/HTML/TXT files (metadata search always works regardless).
- **Issue galleys & library files**: Remain on local disk (see [What Intentionally Stays on Local Disk](#what-intentionally-stays-on-local-disk)).

---

## Troubleshooting

| Symptom | Cause & Fix |
|---|---|
| `SignatureDoesNotMatch` | 1) Server clock drift > 15 min → sync NTP; 2) Wrong Secret Access Key; 3) Region mismatch with endpoint. |
| `400 AuthorizationHeaderMalformed ... expecting region X` | Configured **Region** does not match the bucket's actual region. |
| `Bucket "..." not found` | Incorrect bucket name, wrong endpoint, or missing `<ACCOUNT_ID>` in R2 endpoint. |
| `403 AccessDenied` | Token lacks `PutObject`/`GetObject`/`DeleteObject`/`ListBucket` permission for the target bucket. |
| PDF.js Viewer fails to load PDF in `presigned`/`redirect` mode | Missing bucket **CORS** policy allowing your journal's origin (see [Required CORS Policy](#required-cors-policy-for-ojs-pdfjs-viewer-presigned--redirect-modes)). |
| Published article returns 404 after activating offload | Existing files were not fully migrated before enabling offload. Check PHP error log (`s3Storage: object miss ...`) and finish migration. |
| Migration times out mid-batch | Lower **Files per batch** (e.g. `10`), save, and click **Start migration** to resume from the last checkpoint. |
| `cURL error 6/7/28/35/60` | DNS, firewall/port block, or TLS CA bundle issue. Do not disable **Verify TLS certificate** in production. |

---

## Building an OJS Release Package

OJS's **Upload A New Plugin** installer requires a `.tar.gz` archive whose top-level folder is named `s3Storage/` (note that GitHub's auto-generated *Source code* archives use `<repo>-<tag>/` and cannot be uploaded directly to OJS).

To build an OJS-ready release archive:

```bash
git archive --format=tar.gz --prefix=s3Storage/ -o s3Storage-v1.5.1-ojs33.tar.gz HEAD
```

Attach `s3Storage-v1.5.1-ojs33.tar.gz` as a release asset on GitHub Releases *(pushing a `v*-ojs33` tag builds and publishes the `.tar.gz` and `.sha256` automatically via GitHub Actions; `.gitattributes` excludes `.github/` and `tests/` from the package)*.

---

## Repository Structure

```text
s3Storage/
├── index.php                  # OJS 3.3 plugin entrypoint
├── S3StoragePlugin.inc.php    # Main site-wide GenericPlugin (hooks, settings, serving, encryption)
├── version.xml                # OJS plugin version descriptor (sitewide, lazy-load)
├── scheduledTasks.xml         # Hourly AcronPlugin task descriptor for Active Backup auto-retry
├── CHANGELOG.md               # Version release history & OJS branch compatibility matrix
├── classes/
│   ├── S3Client.inc.php       # Dependency-free AWS SigV4 S3-compatible client (PHP 7.4–8.5)
│   ├── S3Exception.inc.php    # Transport and S3 API error exception
│   ├── S3Adapter.inc.php      # League Flysystem v1 AbstractAdapter (Offload mode)
│   ├── MirrorAdapter.inc.php  # Local-first write-through Flysystem v1 adapter (Active Backup / Mirror mode)
│   ├── Migrator.inc.php       # Resumable batch migrator, verified local cleaner, and reverse restorer
│   ├── StorageAuditor.inc.php # Bucket vs DB vs local disk health audit, CSV export, and orphan cleaner
│   ├── tasks/
│   │   └── MirrorRetryTask.inc.php # Hourly OJS 3.3 ScheduledTask auto-retrying failed Active Backup uploads
│   └── form/
│       └── SettingsForm.inc.php # Site-level configuration, CORS generator & validation form
├── tools/
│   ├── migrate.php            # CLI migrator (--clean-local, --restore, --dry-run, --status)
│   ├── audit.php              # CLI storage health audit (--export-csv, --delete-orphans)
│   └── syncBuckets.php        # CLI bucket-to-bucket / provider-to-provider S3 migration tool
├── templates/
│   └── settingsForm.tpl       # Smarty FBV settings, CORS self-test, migration, restore & audit UI
├── locale/
│   ├── en_US/locale.po        # English localization (OJS 3.3)
│   └── id_ID/locale.po        # Indonesian localization (OJS 3.3)
├── LICENSE                    # GNU General Public License v3.0
└── README.md                  # Documentation & provider guides
```

---

## Author & License

- **Author**: Stefanus Eko Prasetyo
- **License**: [GNU General Public License v3.0](LICENSE) (following OJS/PKP licensing)
