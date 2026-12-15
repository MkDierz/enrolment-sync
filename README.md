# Enrolment Sync

Loads enrolment CSV exports from a student information system into
PostgreSQL: `Upload -> Parse -> Validate -> Diff preview -> Apply`.
One shared import core (`src/Core`) classifies every row as
`create`, `update`, `unchanged`, `skip` or `conflict` with a reason
code. Preview only classifies; apply writes the decisions inside a
lock and a single transaction.

The command line tool, the HTTP API and the web UI (in `web/`) are
implemented over the one shared core; `docker compose up` starts
all three services together.

## Layout

```
bin/sync                     CLI entrypoint (thin)
src/
  Core/
    Action.php, Reason.php   output enums (the eight brief reason codes)
    Columns.php              required columns and roles
    Classification.php, RowOutcome.php, PlannedRow.php
    ImportService.php        preview() and apply() over one planning pass
    Csv/                     CsvReader, CsvException
    Row/                     RowNormalizer, RowValidator
    Plan/                    FileIndex (in-file conflicts/duplicates), RowClassifier (pure)
    Persistence/             EnrolmentRepository (SQL), EnrolmentApplier (writes), ImportLock
  Cli/
    Application.php          composition root: builds the core, picks formatter, exit codes
    Output/                  JsonFormatter, TextFormatter (streaming)
  Http/                      Slim HTTP API (thin adapter over the core)
  Bootstrap/                 ServiceFactory shared by CLI and HTTP
  Database.php               PDO connection from DB_* env vars
  GenerateSchema.php, schema.sql
web/                         React + TypeScript + Tailwind UI (Vite)
tests/                       PHPUnit: characterization, unit and integration tests
sample/                      example exports (enrolments_sample.csv, small.csv)
```

## Setup

Needs PHP 8.4+ with the `pdo_pgsql` and `mbstring` extensions, and
PostgreSQL 16 (`docker compose up` starts the `db` service).

```bash
composer install
docker compose up -d db
php bin/sync create-schema
```

## Configuration

Connection settings come from environment variables, never
hard-coded (defaults in parentheses):

| Variable | Default |
| --- | --- |
| `DB_HOST` | `localhost` |
| `DB_PORT` | `5432` |
| `DB_USER` | `sync` |
| `DB_PASSWORD` | `sync` |
| `DB_NAME` | `sync` |
| `IMPORT_STORAGE_DIR` | `storage/imports` (HTTP API only) |
| `IMPORT_MAX_UPLOAD_BYTES` | `67108864` (64 MiB, HTTP API only) |
| `VITE_API_PROXY_TARGET` | `http://localhost:8080` (web dev server only) |

## CLI

```bash
# Preview only - never modifies the database
php bin/sync import --file enrolments.csv --dry-run --format=json
php bin/sync import --file enrolments.csv --dry-run            # text is the default

# Apply
php bin/sync import --file enrolments.csv

# Create the database schema
php bin/sync create-schema
```

Dry-run JSON is streamed as
`{"rows":[{"line":1,"action":"create","reason":"ok"}]}` where
`line` is the 1-based data row (header excluded). Text mode prints
one `Line N: action (reason)` line per row plus a `Summary:` line.
Exit codes: `0` success/help, `2` usage error, `1` runtime or
file-level error (reported on STDERR, nothing on STDOUT).

Importing the same file twice changes nothing the second time
(rows report `unchanged`), and a second import running at the same
time is refused while the first holds the import lock.

## HTTP API

`docker compose up` starts the API service (PHP 8.4 built-in server
on port 8080, `memory_limit=128M`, docroot `public/`) next to the
database. It is a thin Slim 4 adapter over the same
`ImportService` the CLI uses. Uploads and outcomes live under
`IMPORT_STORAGE_DIR` (a Docker volume in compose); see
`DECISIONS.md` for storage, id and paging decisions.

```bash
curl http://localhost:8080/api/health

# Upload (201: {id, filename, size})
ID=$(curl -s -F file=@enrolments.csv http://localhost:8080/api/imports | jq -r .id)

# Preview: classify and save outcomes (never writes the table)
curl -X POST http://localhost:8080/api/imports/$ID/preview

# Paged/filtered outcomes: action, reason, page, per_page (default 100, max 500)
curl "http://localhost:8080/api/imports/$ID/preview?action=skip&page=1&per_page=50"

# Apply (409 until a preview exists for this import)
curl -X POST http://localhost:8080/api/imports/$ID/apply
curl http://localhost:8080/api/imports/$ID/result

# Rows needing fixing: original columns plus line, action, reason
curl -o rejects.csv http://localhost:8080/api/imports/$ID/rejects.csv
```

Errors always return `{"error":{"code":"...","message":"..."}}`:
400 invalid upload/query, 404 unknown import, 409 no preview yet
or another import running, 413 upload too large, 422 malformed
CSV structure, 500 anything else (generic message).

## Web UI

React + TypeScript + Tailwind in `web/`, built with Vite. It is a
thin adapter over the HTTP API: upload a CSV, review the paged
preview with filters, confirm, apply, view the result, and
download `rejects.csv`. It never parses or classifies the CSV in
the browser.

With Docker (starts db, api and web together; the web dev server
runs on port 5173 and proxies `/api` to the api service):

```bash
docker compose up
# open http://localhost:5173
```

Without Docker, run the API as above, then:

```bash
cd web
npm ci
npm run dev        # http://localhost:5173, proxies /api to VITE_API_PROXY_TARGET
```

Scripts: `dev`, `build` (typechecks first), `preview`, `test`
(Vitest + React Testing Library, network mocked with MSW),
`typecheck`, `lint`. The client calls relative `/api/...` URLs,
so the dev proxy variable is the only URL configuration; see
`web/.env.example`.

## Tests

```bash
vendor/bin/phpunit
```

The suite includes Step 0 characterization tests pinning the exact
CLI JSON output for the sample files, unit tests for the
normalizer, validator, file index and classifier, integration
tests against a real PostgreSQL test database, CLI exit-code
tests, and a performance test importing 200,000 rows under
`memory_limit=128M` (adds roughly 15 seconds).

Tests take their database settings from the same `DB_*`
environment variables and use a database named after `DB_NAME`
with a `_test` suffix (created if missing), so they never touch
the development database. Start the database first:

```bash
docker compose up -d db
```

Web UI tests (MSW-mocked API, no server or database needed):

```bash
cd web
npm test
npm run typecheck
npm run lint
npm run build
```

See `DECISIONS.md` for ambiguity resolutions and measurements,
and `AI_USAGE.md` for how AI tools were used.
