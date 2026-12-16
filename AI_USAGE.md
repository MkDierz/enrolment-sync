# AI usage

I directed the project in phases: I set the scope, order of work and rules for each phase ("work step by step, commit small, run the tests after every step, stop and ask rather than guess"), and wrote the plan documents the agent worked from. An AI coding agent implemented most of the code in phases 2 to 4. The plan documents themselves (`REFACTOR_PLAN.md`, `FRONTEND_PLAN.md`) were working documents for directing the agent and are not part of the delivered repository - `FRONTEND_PLAN.md` was removed from the repo after the frontend phase, and `REFACTOR_PLAN.md` was never committed.

## Background - second attempt, built from the ground up

On my first attempt the AI over-complicated things and created files and folders the project didn't need before the core behaviour worked. This time I built the base myself as a single working script (CSV parsing, name/email normalisation, validation and classification rules, database save) before delegating anything. Only then did the agent refactor it into modules, followed by the HTTP API, web UI and unit tests, in that order.

## Phase 1 - base core (my code, with limited AI help)

I built the CLI (`bin/sync`), the single-file `src/Import.php` core, `src/Database.php`, `GenerateSchema`/`src/schema.sql`, and the initial `DECISIONS.md` entries (e.g. unknown role/status as `missing_field`, never deleting rows absent from the file).

AI help was limited to specific pieces: merging the PHP and Node `.gitignore` templates, suggesting commit messages, drafting the first/last name normaliser, writing a battle-test script for big and pre-existing data (update/stale cases) - the generator behind those files now lives in the companion [enrolment-sync-testdata](https://github.com/MkDierz/enrolment-sync-testdata) repo, and documenting my decision to ignore the hidden-identifier comments in the starter files, plus this file.

## Phase 2 - refactor into modules

I wrote `REFACTOR_PLAN.md`: split `src/Import.php` into reusable modules, separate preview (a pure classifier that cannot write) from apply (the writer), pin existing behaviour with characterization tests first, and keep the CLI working after every step.

The agent carried out Steps 0-13, one small commit per step with tests run after each: PHPUnit and fixtures, extracted enums, `Columns`, normaliser, validator, CSV reader, `FileIndex`, repository, classifier and applier, `ImportService` with `preview()`/`apply()`, import lock and transaction, output formatters, batched lookups/writes for the 200,000-row / 128M requirement, and removal of the old `Import.php`. It also implemented the strict date-parsing fix (Step 2b: impossible dates like 2024-02-30 now report `bad_date`) and drafted most of the tests and doc updates.

## Phase 3 - HTTP API

I specified the endpoints, security rules (random ids, strict id validation, env-only config), memory rules (outcomes streamed to disk, never a whole file in memory) and the error shape. The agent implemented the Slim 4 adapter (`AppFactory`, a thin `ImportController`, `ImportStore`, `ErrorMiddleware`), the shared `ServiceFactory`, the Docker `api` service, and the integration and 200,000-row memory tests, without changing core import behaviour. I condensed `DECISIONS.md` myself afterwards.

## Phase 4 - web UI

I provided `FRONTEND_PLAN.md` (Vite + React + TypeScript + Tailwind, no router/state/UI libraries, MSW-mocked tests, server-side paging). The agent implemented Steps 1-8: scaffold, typed API client, `useImportFlow` state machine, upload panel, preview table with filters and paging, apply with confirmation, result view with the `rejects.csv` link, the Docker `web` service with the Vite `/api` proxy, and docs. It verified a full import of `sample/small.csv` through the dev server against an isolated test database. No PHP changed in this phase.

## Where AI output was wrong

When writing the strict date-parsing tests, the agent assumed an ambiguous autumn-back time (02:30 on the Pacific/Auckland DST overlap day) would resolve to its first occurrence. A probe script showed PHP actually resolves it to the second (standard time) occurrence, one hour later. I corrected the test expectation and the `DECISIONS.md` entry.

No MCP server was built in any phase.
