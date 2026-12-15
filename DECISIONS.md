# Decisions

Ambiguities in the brief, and how each was resolved, come first.
Implementation decisions made during the build follow in their own
section - they are design choices, not brief ambiguities, and are
recorded because the brief also asks for sound design decisions
to be written down.

## Ambiguities in the brief

- **Invalid role/status reason codes.** The brief enumerates the
  allowed roles and statuses and lists only eight reason codes,
  with no code for a value outside those sets. Resolved by
  rejecting such rows as `skip/missing_field` instead of inventing
  `invalid_role`/`invalid_status` codes that would break the
  stated JSON reason contract.
- **Order of the validation checks.** The brief says validation
  runs first, but a row can fail several checks at once and no
  order between them is stated. Resolved order: `missing_field`
  (empty required field, including unknown role/status above),
  then `invalid_email`, then `bad_date`, then `ends_before_start`.
  A row failing validation takes no part in any later check.
- **Duplicate and stale rows within one file.** The brief defines
  `duplicate_in_file` and in-file `stale_source`, but not what
  later rows compare against. Resolved: the first valid row for
  an email+course+role wins; later rows compare against that first
  row (not skipped duplicates) and are `duplicate_in_file`, or
  `stale_source` when older than the first row. `stale_source` is
  also used when an incoming row is older than the stored database
  row, per the never-overwrite-with-older rule.
- **Duplicate versus role-conflict overlap.** The brief does not
  say which wins when the same email+course has both a repeated
  role and another role. Resolved in favour of
  `role_conflict_in_file` for every valid row in such a group,
  including repeated same-role rows, because the brief says every
  such row is a conflict. `duplicate_in_file` therefore only
  applies where the email+course uses a single role in the file.
- **Database rows missing from the file.** "The database must
  match the file" could be read as deleting stored enrolments not
  listed in the file. Chosen: never delete. The brief defines no
  delete action and a partial export deleting everything else
  would be destructive, so imports only create or update rows
  present in the file and leave other stored rows untouched.
- **`update` and `unchanged` semantics.** The brief defines the
  dry-run actions against an empty database, but not when a stored
  row counts as unchanged. Resolved: with a stored row present, an
  older incoming `source_updated_at` is `skip/stale_source`;
  otherwise the row is `unchanged` when first/last name, status,
  `starts_at` and `ends_at` (compared as instants, so equal
  instants in different formats count as equal) all match, and
  `update` otherwise - including when `source_updated_at` is
  equal but the data changed.
- **Name and email normalisation.** The brief says to normalise
  display names and store emails normalised, without defining
  either algorithm. Resolved: emails are trimmed and lowercased
  (an email that then fails validation becomes null and reports
  `invalid_email`); names are Unicode NFC-normalised, whitespace
  collapsed and trimmed, lowercased, then each letter that does
  not follow another letter is capitalised (word starts, and
  letters after `-`, `'` and `’`), except small particles
  (van, der, de, la, ...) which stay lowercase unless first.
  Consequence: `mcdonald` becomes `Mcdonald` - no special-casing
  of Mc/Mac names.
- **Timestamp shapes and DST edges.** The brief promises local
  ISO-8601 with no offset, but real files also carry offsets, `Z`,
  date-only values, non-ISO strings and impossible dates, and a
  lenient parser silently rolls `2024-02-30` over to March 1 so
  such rows never report `bad_date`. Resolved with strict
  `createFromFormat` parsing (any warning or error rejects):
  accepted shapes are a local ISO datetime, the same with an
  offset or `Z` (converted from that offset to UTC), and a
  date-only value read as midnight in Pacific/Auckland. A local
  time inside the spring-forward DST gap does not exist and is
  rejected as `bad_date` rather than silently shifted; a time in
  the autumn-back overlap exists twice and PHP resolves it to
  the second (standard time) occurrence. A few rows in
  `sample/small.csv` changed from create to `skip/bad_date` as a
  result.
- **Ragged and blank CSV rows.** The brief says files are messy
  and invalid records must be reported per row, but does not cover
  rows with too few or too many columns, duplicated header names,
  or blank lines. Resolved: short rows are padded with nulls (so
  validation reports the padded fields as `missing_field` for
  that row), extra columns are sliced away like extra named
  columns, blank lines are skipped but still consume a data line
  number, and duplicate header names after normalisation are a
  file-level error because the columns could not be told apart.
- **Text output shape and file-level errors.** The brief specifies
  only the JSON shape. Resolved: text mode prints one
  `Line N: action (reason)` line per row plus a final `Summary:`
  counts line. File-level errors (missing/unreadable/empty file,
  missing columns) print nothing to STDOUT - printing empty rows
  or a zero summary would be misleading - go to STDERR, and exit
  1 (usage errors exit 2); row-level problems remain normal rows
  in the output.
- **Concurrent imports.** The brief requires that two imports at
  the same time "must not corrupt data" but does not say how.
  Resolved: the second apply is refused (PostgreSQL advisory
  try-lock; CLI error, HTTP 409) rather than queued, and preview
  takes no write lock. The transaction in `apply` is the second
  line of defence.

## Implementation decisions

- **In-file index.** One flat map keyed by email and course_code
  holds an int role bitmask in pass 1 and a `"mask|timestamp"`
  string once a group is seen in pass 2, keeping memory flat on
  200,000-row files. The key separator is a NUL byte, which
  cannot appear in a validated email or a CSV course code,
  unlike the original printable separator. Measured peak on
  200,000-row files under `memory_limit=128M` was about 65MB RSS
  with lookups/writes batched 500 at a time, so the keys were not
  shrunk to hashes.
- **Failure midway during apply.** Outcomes stream before the
  final commit, so a failure part-way may already have printed
  some outcome rows. The transaction rolls back (nothing is
  written) and the failure is reported as an error with a
  non-zero exit/status; on the CLI the message also states that
  nothing was written.
- **HTTP storage and ids.** Each import is a directory
  `IMPORT_STORAGE_DIR/{id}/` holding `upload.csv`, `preview.jsonl`,
  `result.jsonl` and per-stage totals JSON - one outcome per line
  written as the core streams, via a temp file renamed on success
  so a failed run leaves no partial stage. Ids are 128 bits from
  `random_bytes(16)`, hex-encoded, validated against a strict
  pattern before any path is built; the client filename is never
  used in a path, and unknown or malformed ids return the same
  404. The upload limit is `IMPORT_MAX_UPLOAD_BYTES` (default
  64 MiB, also enforced by the api container's PHP ini), and
  nothing deletes old imports automatically - there is
  deliberately no DELETE endpoint; removing old id directories or
  the storage volume is an operator decision.
- **Preview/apply drift.** Apply re-classifies the file at apply
  time instead of replaying the saved preview, so its result can
  differ if the database changed in between. The saved preview is
  the record of what was reviewed (and gates apply with 409 until
  it exists); the saved result is what apply actually did.
- **Paging by file scan.** GET preview/result scan the stage
  JSONL file once, counting `total_matching` while collecting
  only the requested page (totals come from the totals file
  written at run time, falling back to counting during the scan).
  The web UI mirrors this: server-side paging only, filters sent
  as query params, changing a filter resets to page 1.
- **`rejects.csv`.** The download uses the apply result outcomes
  when they exist, otherwise the preview outcomes; rows are
  merged with the stored upload by line number and written with
  `fputcsv` so commas, quotes and embedded newlines escape
  correctly. In the UI it is a plain anchor link with a `download`
  attribute - never fetched into browser memory - shown only
  when skip + conflict is greater than zero.
- **Web UI structure.** The flow is an explicit state machine in
  `useImportFlow` (idle, uploading, previewing, previewed,
  applying, applied, error) with a synchronous busy guard, so a
  double click cannot double-submit and apply is unreachable
  before preview; a 409 from apply returns to previewed with the
  error shown. The client calls relative `/api` URLs only - the
  Vite dev server proxies them to `VITE_API_PROXY_TARGET`
  (default `http://localhost:8080`) instead of any CORS setup.
  No state, router or UI component libraries: React state, hooks
  and `fetch` are enough for this single-page flow.
- **Tooling choices.** Tailwind CSS v4 via the official
  `@tailwindcss/vite` plugin (CSS-first, single
  `@import "tailwindcss"` entry, no config file). Tests run in
  happy-dom rather than jsdom because Vitest 5 with jsdom 31
  cannot read jsdom Blob bytes when MSW intercepts a multipart
  upload fetch (probed error: "Vitest cannot read the bytes of a
  jsdom Blob"); happy-dom handles the FormData/File path.
