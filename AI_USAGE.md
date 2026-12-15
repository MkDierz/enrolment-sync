# AI usage

I directed this project in phases: I set the scope, the order of
work and the rules for each phase (including "work step by step,
commit small, run the tests after every step, stop and ask rather
than guess"), and I wrote the plan documents the agent worked
from. An AI coding agent implemented most of the code in phases 2
to 4 below. The split of credit, honestly:

## Background - second attempt, built from the ground up

This is my second attempt at this project. On the previous
attempt the AI kept over-complicating things and started
creating files and folders the project did not need yet, before
the core behaviour even worked. This time I deliberately built
from the ground up myself: I started with a simple script that
worked end to end as one file, and did the manual coding and
research on the base code - CSV parsing, name/email
normalisation, the validation and classification rules, and the
database save - before delegating anything. Only once that base
worked did I have the agent refactor it into modules, and only
after that did we layer on the HTTP API, the web UI and the
unit tests, in that order.

## Phase 1 - base core (my code, with disclosed AI help)

I built the first working version myself: the CLI (`bin/sync`),
the original single-file `src/Import.php` import core (CSV
reading, normalisation, validation, role-conflict and duplicate
classification, database save), `src/Database.php`,
`GenerateSchema`/`src/schema.sql`, and the initial `DECISIONS.md`
entries (for example mapping unknown role/status to
`missing_field`, and never deleting database rows missing from
the file).

AI help during this phase was limited to specific pieces, not
the overall design: merging the PHP and Node `.gitignore`
templates, suggesting commit messages, drafting the first/last
name normaliser, creating a battle-test script that ran the
importer against big and pre-existing data (update/stale cases),
and helping document the decision to ignore/remove the
hidden-identifier comments in the starter files (that decision
was mine) and this file.

## Phase 2 - refactor into reusable modules

I wrote `REFACTOR_PLAN.md` and handed it to the agent: split
`src/Import.php` into reusable modules, separate preview (a pure
classifier that cannot write) from apply (the writer), pin the
existing behaviour with characterization tests first, and keep
the CLI working after every step.

The agent carried out Steps 0-13: it added PHPUnit and the
characterization fixtures, extracted the enums, `Columns`,
normaliser, validator, CSV reader, `FileIndex`, repository,
classifier and applier, built `ImportService` with `preview()` /
`apply()`, added the import lock and transaction, the output
formatters, batched lookups/writes for the 200,000-row /
128M requirement, and deleted the old `Import.php` - one small
commit per step, tests run after each. It also implemented the
deliberate strict-date-parsing fix in Step 2b (impossible dates
such as 2024-02-30 now report `bad_date` instead of silently
rolling over) and drafted most of the unit/integration tests and
documentation updates for this phase.

## Phase 3 - HTTP API

I specified the endpoints, security rules (random ids, strict id
validation, env-only configuration), memory rules (streamed
outcomes on disk, never a whole file in memory) and the error
shape. The agent implemented the Slim 4 adapter -
`AppFactory`, a thin `ImportController` with no import logic of
its own, `ImportStore`, `ErrorMiddleware`, the shared
`ServiceFactory` taken out of the CLI application, the Docker
`api` service, and the in-process integration tests and
200,000-row memory test - without changing core import
behaviour. I condensed `DECISIONS.md` myself afterwards.

## Phase 4 - web UI

I provided `FRONTEND_PLAN.md` (Vite + React + TypeScript +
Tailwind, no router/state/UI libraries, MSW-mocked tests,
server-side paging). The agent implemented Steps 1-8: scaffold,
typed API client, the `useImportFlow` state machine, upload
panel, preview table with filters and paging, apply with
confirmation, result view with the `rejects.csv` link, the
Docker `web` service with the Vite `/api` proxy, and the docs.
It verified a full import of `sample/small.csv` through the dev
server against an isolated test database. No PHP was changed in
this phase.

## Where AI output was wrong

When adding the strict date-parsing tests in the refactor, the
agent initially asserted that an ambiguous autumn-back local
time (02:30 on the DST overlap day in Pacific/Auckland) would
resolve to its first occurrence, and computed the expected UTC
instant from that assumption. Before encoding the expectation,
a small probe script ran `createFromFormat` on the value and
showed PHP actually resolves it to the second (standard time)
occurrence, one hour later than the agent had written. The test
expectation and the `DECISIONS.md` entry were corrected to the
probed behaviour. (The same first-occurrence mistake survives in
a docblock comment in `RowNormalizer.php`, noticed while
rewriting `DECISIONS.md`; the behaviour and tests are correct,
only the comment is stale.)

No MCP server was built in any phase.
