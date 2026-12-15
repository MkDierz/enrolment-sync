# Enrolment Sync

Loads enrolment CSV exports from a student information system into
PostgreSQL: `Upload -> Parse -> Validate -> Diff preview -> Apply`.
One shared import core (`src/Core`) classifies every row as
`create`, `update`, `unchanged`, `skip` or `conflict` with a reason
code. Preview only classifies; apply writes the decisions inside a
lock and a single transaction.

The command line tool is implemented. The web UI and HTTP API
services in `docker-compose.yml` are still placeholders.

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
  Database.php               PDO connection from DB_* env vars
  GenerateSchema.php, schema.sql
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

See `DECISIONS.md` for ambiguity resolutions and measurements,
and `AI_USAGE.md` for how AI tools were used.
