# AGENTS.md

## Working agreement (from the user - follow this first)

- Go **little by little, in the user's flow**. Do only the step asked for;
  do not over-engineer or build later layers (parsing, DB, UI, API, MCP)
  ahead of being asked.
- Staged build order (how we will work):
  1. Write the CLI first, with everything in the single file `bin/sync`.
  2. Then offload parts of it into new files under `src/...`, only when
     the user asks for that specific move. Example: `bin/sync` currently
     has the autoload checker inline; a later step may port it to a new
     file - do that port only when asked, not before.
  3. After the CLI is completed, move on to the server, then the web
     React app. Do not start server or web work while CLI work is current.
- If a request looks wrong, risky, or conflicts with the brief/repo,
  **pause and ask** instead of silently complying or silently "fixing" it.
- Small commits, one logical change each, imperative subject
  (`docs/CONVENTIONS.md`). History should show the work - no big-bang commit.

## Writing style

- Use plain hyphen `-` only. Never use em dash or en dash characters in
  prose, docs, comments, or commit messages.

## Current state - verify before assuming

- Implemented end to end: one shared import core in `src/Core/`
  (`ImportService` with separate `preview()`/`apply()`) behind the
  CLI (`bin/sync` thin entrypoint; parsing/dispatch in `src/Cli/`
  - add a command by adding one entry to `Application::$commands`),
  the HTTP API (`src/Http/`, Slim 4, `public/index.php`), and the
  web UI (`web/`, Vite + React + TypeScript + Tailwind).
  `src/Bootstrap/ServiceFactory.php` is the one wiring point
  shared by CLI and HTTP. `create-schema` runs `src/schema.sql`
  via `src/Database.php` (`DB_HOST`/`DB_PORT`/`DB_USER`/
  `DB_PASSWORD`/`DB_NAME`); the same file is mounted into the
  Docker db's initdb directory, so a fresh `docker compose up`
  creates the table too. The optional MCP server was not built.
- Tests and gates configured: PHPUnit (`vendor/bin/phpunit`; the
  200k HTTP memory test is in the explicit `--group
  http-performance` group) and web Vitest (`cd web && npm test`,
  plus `npm run typecheck`, `npm run lint`, `npm run build`).
  `docker compose up` starts db (5432), api (8080) and web (5173).
  See `README.md` for commands and `DECISIONS.md`/`AI_USAGE.md`
  for the decision and AI-use records.
- Requirements live in `docs/internal/moodle_coding_challenge.md`.
  That directory is gitignored/local-only: read it, don't commit it, and
  don't quote it as public repo documentation.

## Commands

```bash
php bin/sync --help
php bin/sync import --file <csv> [--dry-run] [--format=json|text]
php bin/sync create-schema
./bin/sync ...                # same thing; bin/sync is executable PHP, no .php extension
docker compose up             # PostgreSQL 16 (db) + api (8080) + web (5173)
composer install              # vendor/ is gitignored; PSR-4: Dierz\EnrolmentSync\ -> src/
```

- Target **PHP 8.4** (brief), Node 22 for `web/`. Don't use newer-only syntax.
- DB connection is env-configurable, never hard-coded: `DB_HOST`, `DB_USER`,
  `DB_PASSWORD`, `DB_NAME` (compose defaults: db host `db`, `sync`/`sync`/`sync`).

## Hard rules from the brief (don't break these)

Flow: `Upload -> Parse -> Validate -> Diff preview -> Apply`, one shared
import core behind web UI, CLI and HTTP API.

- File is the source of truth after import - **but** never overwrite stored
  data with older data: if incoming `source_updated_at` < stored, keep stored.
- Idempotent (same file twice = no change second time) and safe under two
  concurrent imports. Must handle 200k rows at `memory_limit=128M` - stream
  the CSV, don't load a whole file into memory.
- Normalise before saving: email identifies a person, stored normalised
  (sample has `USER15@EXAMPLE.COM` vs `user15@example.com`); display names
  normalised. Timestamps arrive as `Pacific/Auckland` local ISO-8601 with no
  offset - store in UTC.
- Reject invalid records and report each problem with its row. Real files
  are messy and may carry extra columns (sample CSV has a `notes` column);
  don't demand an exact header match.
- Dry run must not modify the database.

### Diff classification & reason precedence (subtle - read the brief)

Actions: `create`, `update`, `unchanged`, `skip`, `conflict`. Dry-run JSON
is exactly `{"rows":[{"line":1,"action":"create","reason":"ok"}]}` where
`line` is the 1-based **data** row (header excluded). Reviewers dry-run
against an empty DB. Errors go to STDERR; `--format=json` keeps STDOUT pure JSON.

Precedence, in order:

1. Validation first - `invalid_email`, `missing_field`, `bad_date`,
   `ends_before_start` → action `skip`. A row failing validation takes no
   part in any check below (e.g. it can't cause a duplicate/conflict).
2. Same email+course+role as an earlier valid row → later row `skip`:
   `duplicate_in_file`, **or** `stale_source` if the later row's
   `source_updated_at` is older than the earlier row's. First occurrence wins.
3. Same email+course but different roles in one file → **every** such row
   is `conflict` / `role_conflict_in_file`.
4. Otherwise valid → `create` / `ok` (on an empty DB).

Overlaps the brief doesn't spell out (e.g. duplicate that is also part of a
role conflict): don't guess silently - note the ambiguity in `DECISIONS.md`.

CLI exit codes in the current skeleton: `0` ok/help, `2` usage error,
`1` runtime/not-implemented. Update this file when that changes.

## Conventions (`docs/CONVENTIONS.md`)

- PHP: PSR-12, `declare(strict_types=1)` in every file, no global state.
- TypeScript (`web/`, React+Vite+TS when built): strict mode, no `any`
  without a comment saying why.
- Test behaviour, not implementation. Every bug fix ships with a test that
  failed before the fix. One shared import core - UI/CLI/API must not
  grow separate import logics.

## Deliverables to maintain as work lands

- `README.md` - overview, setup, UI/CLI/tests, configuration (still the
  starter stub; replace it when there's something real to describe).
- `DECISIONS.md` - every ambiguity in the brief and how it was resolved.
- `AI_USAGE.md` - where AI helped, and one place its output was wrong and
  how that was noticed.
- Automated tests for the behaviour that matters most.
