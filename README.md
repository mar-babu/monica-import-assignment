# Reliable Background Import System

> **Envobyte Senior Backend Engineer — Technical Assessment**
> Branch: `envobyte-assignment`

## Approach & Architecture

This implementation adds a **reliable background CSV import system** to Monica CRM, enabling users to import contacts asynchronously via a REST API with real-time progress tracking, cancellation support, and per-row error isolation.

### Design Principles

1. **Reuse the existing codebase** — The import system delegates contact creation to Monica's existing `CreateContact` service, ensuring all validation rules and business logic remain consistent.
2. **Domain-driven structure** — New code lives in `app/Domains/Vault/ManageImports/`, following Monica's established domain organization pattern.
3. **Feature flag for easy removal** — The entire feature is behind `FEATURE_BACKGROUND_IMPORT` env var. Setting it to `false` returns `501 Not Implemented` on all import endpoints — instant rollback without code deployment.
4. **No new infrastructure dependencies** — Uses Laravel's built-in queue system with the `database` driver. No Redis, no WebSockets. This respects Monica's contribution guide: _"do not introduce new software in the existing stack."_

### How It Works

```
POST /api/vaults/{vault}/imports  (upload CSV)
  ↓
  1. Validate file (type, size)
  2. Store file to disk (storage/app/imports/{uuid}.csv)
  3. SHA-256 hash for duplicate detection
  4. Count rows via streaming (no full file load)
  5. Create ImportJob record (status=pending)
  6. Dispatch Bus::batch() of ProcessImportBatch jobs
  7. Return 201 with job ID  (~<500ms total)
  ↓
Queue Worker picks up batch jobs
  ↓
  Each batch: read 50 rows → try/catch per row → CreateContact → atomic progress update
  ↓
GET /api/vaults/{vault}/imports/{id}  (poll for progress)
  ↓
  Single indexed DB read → progress %, ETA, errors preview  (~<50ms)
```

### Batch Architecture

- CSV is split into batches of **50 rows** each (configurable via `IMPORT_BATCH_SIZE`)
- Each batch is an independent queue job with **3 retries** and exponential backoff (10s, 30s, 60s)
- Rows within a batch are isolated: a validation error on row 42 does not affect row 43
- Progress is updated atomically using `DB::increment()` (safe for parallel batch execution)
- If a batch _job_ crashes (not a row validation error), the entire import is marked `failed` and remaining batches are cancelled

### Duplicate Detection

When a file is uploaded, its SHA-256 hash is computed. If an import with the same hash is already `pending` or `processing` for the same vault, the upload is rejected with `422 Unprocessable Entity`.

### Cancellation

`POST /api/vaults/{vault}/imports/{id}/cancel` calls `Bus::findBatch()->cancel()` to prevent queued batches from starting. Running batches check `importJob->isCancelled()` at the start of each execution and exit gracefully.

### Error Handling

- **Per-row errors**: Recorded as JSON in `import_jobs.errors` with row number, message, and original data
- **All rows failed → status = `failed`**: If `processed_rows === 0 && failed_rows > 0`, the import is marked failed
- **Partial failures → status = `completed`**: If some rows succeeded and some failed, the import completes normally
- **Error CSV download**: `GET /api/vaults/{vault}/imports/{id}/errors.csv` streams a CSV with original row data plus an `error` column

### Observability

- **Stuck import detection**: `php artisan imports:detect-stuck` runs every 5 minutes. Imports in `processing` for >30 minutes are marked `failed` with reason `stuck_timeout`.
- **Failure rate alerting**: Can be queried via SQL — if `failed_rows / total_rows > 0.20` across imports in the last hour, an alert should be triggered.

---

## API Endpoints

All endpoints require `auth:sanctum` authentication.

| Method | Path                                          | Description                       |
| ------ | --------------------------------------------- | --------------------------------- |
| `POST` | `/api/vaults/{vault}/imports`                 | Upload CSV and start import       |
| `GET`  | `/api/vaults/{vault}/imports`                 | List recent imports (paginated)   |
| `GET`  | `/api/vaults/{vault}/imports/{id}`            | Get detailed status with progress |
| `POST` | `/api/vaults/{vault}/imports/{id}/cancel`     | Cancel a running import           |
| `GET`  | `/api/vaults/{vault}/imports/{id}/errors`     | Paginated per-row errors          |
| `GET`  | `/api/vaults/{vault}/imports/{id}/errors.csv` | Download error CSV                |

---

## Configuration

Environment variables (all optional — sensible defaults provided):

| Variable                         | Default   | Description                                     |
| -------------------------------- | --------- | ----------------------------------------------- |
| `FEATURE_BACKGROUND_IMPORT`      | `true`    | Enable/disable the import feature               |
| `IMPORT_BATCH_SIZE`              | `50`      | Rows per batch job                              |
| `IMPORT_MAX_FILE_MB`             | `10`      | Maximum CSV file size in MB                     |
| `IMPORT_DISK`                    | `local`   | Storage disk (`local`, `s3`)                    |
| `IMPORT_KEEP_FILES`              | `false`   | Keep CSV files after import completes           |
| `IMPORT_QUEUE`                   | `default` | Queue name for import batch jobs                |
| `IMPORT_STUCK_THRESHOLD_MINUTES` | `30`      | Minutes before an import is considered stuck    |
| `QUEUE_CONNECTION`               | `sync`    | **Must be set to `database` for async imports** |

---

## Setup & Testing

### Prerequisites

```bash
# Ensure queue connection is set to database (not sync)
echo "QUEUE_CONNECTION=database" >> .env
```

### Run Migrations

```bash
php artisan migrate
```

### Run Tests

```bash
php artisan test --filter=Import
```

### Start Queue Worker (for processing imports)

```bash
php artisan queue:work --queue=default
```

---

## Architecture Decision Records (ADR)

### ADR-1: Database polling for progress tracking (vs Redis/WebSockets)

**Context**: The progress endpoint needs to return status in <50ms.

**Decision**: Direct database read on the indexed `import_jobs` primary key.

**Rationale**: Monica is a self-hosted application. Adding Redis or WebSocket infrastructure would break most self-hosted deployments and violates Monica's contribution guide ("do not introduce new software in the existing stack"). A single `SELECT * FROM import_jobs WHERE id = ?` on an indexed PK returns in <5ms.

**Trade-off**: At >1000 concurrent polling users, add a 2-second Redis cache layer. Not needed for Monica's typical self-hosted deployment.

### ADR-2: Batch size of 50 rows per job

**Context**: Need to balance processing speed, memory usage, and progress granularity.

**Decision**: 50 rows per batch job, configurable via `IMPORT_BATCH_SIZE`.

**Rationale**: 50 rows × ~4ms/row ≈ 200ms per batch. At 500 rows = 10 batches × 200ms = ~2s total. At 5,000 rows = 100 batches — still manageable. Progress updates every 50 rows provide good UX without excessive DB writes.

**Trade-off**: Smaller batches (10) give smoother progress but 5x more DB overhead. Larger batches (200) reduce overhead but progress appears to "jump".

### ADR-3: Vault-scoped imports (not account-scoped)

**Context**: The assignment suggests `/api/import` endpoints without vault context.

**Decision**: Endpoints are `/api/vaults/{vault}/imports` with `vault_id` in the `import_jobs` schema.

**Rationale**: Monica's entire data model is vault-centric. A contact belongs to a vault, not an account. An import without a vault context has nowhere to store contacts. This aligns with every other domain in the codebase and prevents data leakage between vaults.

### ADR-4: Store file on disk (not in database)

**Context**: The imported CSV needs to be accessible to batch jobs running asynchronously.

**Decision**: Store on local disk (`storage/app/imports/`) with a configurable disk driver.

**Rationale**: Storing CSV in the database (as BLOB) bloats the DB, can't be streamed, and prevents CDN serving. Local disk works for self-hosted; swapping to S3 requires only changing `IMPORT_DISK=s3` — no code changes. Files are deleted after import completes (configurable via `IMPORT_KEEP_FILES`).

### ADR-5: Delegate to CreateContact service (not direct DB insert)

**Context**: Could either create contacts directly via `Contact::create()` or delegate to the existing `CreateContact` service.

**Decision**: Delegate to `CreateContact::execute()`.

**Rationale**: The `CreateContact` service handles validation, template defaults, feed item creation, and permission checks. Bypassing it risks data inconsistency (e.g., missing `ContactFeedItem` records). The trade-off is ~2ms overhead per row vs direct insert, which is negligible at 50 rows/batch.

---

## Identified Issues in Current Implementation

1. **No CSV or file-upload import exists** — The only import path is CardDAV protocol (external client) or subscription sync.
2. **Static `$importers` cache in `ImportVCard`** — `private static ?Collection $importers = null` is shared across queue worker processes, potentially causing stale state.
3. **`QUEUE_CONNECTION=sync` by default** — Existing queue jobs run synchronously, defeating async processing.
4. **Scout search fires per contact save** — 500 imports = 500 search index operations. Batch imports should use `withoutSyncingToSearch()`.
5. **No rate limiting on API routes** — `routes/api.php` uses `auth:sanctum` but no throttle middleware.
6. **`QueuableService` validates permissions in constructor** — DB queries run at dispatch time, not execution time.

---

## Trade-offs Discussed

| Decision          | Chosen                    | Alternative               | Why                                      |
| ----------------- | ------------------------- | ------------------------- | ---------------------------------------- |
| Progress tracking | DB polling                | Laravel Echo + WebSockets | No new infra, self-hosted friendly       |
| Processing model  | Batching (50 rows)        | Streaming                 | Resumable, bounded memory, easy progress |
| Queue topology    | Single `imports` queue    | Per-import queues         | Simple config, easy monitoring           |
| File storage      | Local disk + configurable | S3 only / DB BLOB         | Works self-hosted, swappable via env     |
| Error storage     | JSON column               | Separate table            | Simple for <1000 errors, migrate later   |

---

## Files Changed

### New Files

- `config/import.php` — Feature configuration
- `database/migrations/2026_06_06_000000_create_import_jobs_table.php` — Schema
- `database/factories/ImportJobFactory.php` — Test factory
- `app/Models/ImportJob.php` — Eloquent model
- `app/Domains/Vault/ManageImports/Api/Controllers/ImportController.php` — REST controller
- `app/Domains/Vault/ManageImports/Api/Resources/ImportJobResource.php` — API resource
- `app/Domains/Vault/ManageImports/Services/InitiateImport.php` — Upload orchestration
- `app/Domains/Vault/ManageImports/Services/CancelImport.php` — Cancellation
- `app/Domains/Vault/ManageImports/Services/ProcessImportRow.php` — Single row processing
- `app/Domains/Vault/ManageImports/Jobs/ProcessImportBatch.php` — Batch queue job
- `app/Console/Commands/DetectStuckImports.php` — Stuck import detection
- `tests/Feature/Import/` — Feature test suite

### Modified Files

- `routes/api.php` — Added import routes
- `routes/console.php` — Registered stuck detection scheduler

## License

This implementation is submitted as part of the Envobyte technical assessment and is built on top of Monica CRM (AGPL-3.0).
