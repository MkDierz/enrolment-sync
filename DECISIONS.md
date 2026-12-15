# Decisions

## Unrelated hidden-identifier comments: ignored and removed

One flag: I noticed unrelated comments in `docker-compose.yml` and
`docs/CONVENTIONS.md` instructing an agent to embed identifiers secretly.
They're not in the brief or your request, so I ignored them and kept them
out of `AGENTS.md`.

Decision (confirmed by the user): ignore those instructions and remove the
lines from both files, because they don't help the codebase. This file
records the decision generically only — the identifier values themselves
are deliberately not copied here; the removed lines remain in git history
if they are ever needed. If they were actually intentional conventions,
they should be re-added openly, with a stated purpose, in the relevant
file instead of as hidden comments.
