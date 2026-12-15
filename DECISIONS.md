# Decisions

- Ignored and removed unrelated hidden-identifier comments in `docker-compose.yml` and `docs/CONVENTIONS.md` instructing an agent to embed identifiers secretly. They are not in the brief or my request and do not help the codebase.
- invalid role/status reason codes: the brief enumerates the allowed roles and statuses and lists only eight reason codes, with no code for a value outside those sets. Resolved by rejecting such rows as skip/missing_field instead of inventing invalid_role/invalid_status codes that would break the stated JSON reason contract.
- the rule stated that "The file is the source of truth: after an import, the database must match the file" this might mean delete unlisted data in csv. But because there is no action delete this was ommited so action just create or update
- on file-level errors (missing/unreadable file, empty file, missing required columns) nothing is printed to STDOUT - failRun() only runs before any rows are read, so printing empty rows or a zero summary would be misleading. The error goes to STDERR only; row-level problems are still reported as rows in the normal output
