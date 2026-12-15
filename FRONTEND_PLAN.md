# Frontend plan: web UI in `/web`

Task for the coding agent. Read `AGENTS.md`, `docs/CONVENTIONS.md`, `docs/internal/moodle_coding_challenge.md` and the HTTP code in `src/Http` first, so you know the exact API.

## Scope

- IN: the web UI in `/web`, the Node part of `.gitignore`, a `web` service in `docker-compose.yml`, UI docs.
- OUT: PHP code (do not change it), MCP.
- The UI is an adapter over the HTTP API. No import logic in the browser: it never parses, validates or classifies the CSV itself.
- The UI does not need to be visually complex: clear, readable, usable.
- If the API is missing something the UI needs, stop and ask.

## Stack

- Vite + React + TypeScript (`strict: true`, `noUncheckedIndexedAccess` on). `any` is not allowed without a comment saying why (see `docs/CONVENTIONS.md`).
- Tailwind CSS: the current major version, with the official Vite plugin (`@tailwindcss/vite`). Check the docs for the correct setup, do not guess.
- npm only. Commit `package-lock.json`.
- Tests: Vitest + React Testing Library + `@testing-library/user-event`. Mock the network with MSW (or a fetch mock if you can justify it).
- No UI component library, no state library, no router, no data-fetching library. React state, hooks and `fetch` are enough.
- npm scripts: `dev`, `build`, `preview`, `test`, `typecheck` (`tsc --noEmit`), `lint` (ESLint with typescript-eslint and the react-hooks rules). `npm run build` must pass typecheck.

## API contract

All JSON unless stated. Confirm against `src/Http`. If the real API differs, see "When to stop".

```
POST /api/imports                   multipart field "file" -> 201 {id, filename, size}
POST /api/imports/{id}/preview      -> 200 {id, totals}
GET  /api/imports/{id}/preview      query: action, reason, page, per_page
                                    -> {totals, page, per_page, total_matching,
                                        rows:[{line, action, reason}]}
POST /api/imports/{id}/apply        -> 200 {id, totals}
GET  /api/imports/{id}/result       same paging as preview
GET  /api/imports/{id}/rejects.csv  text/csv download
Errors: {"error":{"code","message"}} with 400/404/409/413/422/500
```

- `action` is one of: `create`, `update`, `unchanged`, `skip`, `conflict`.
- `reason` is one of: `ok`, `invalid_email`, `missing_field`, `bad_date`, `ends_before_start`, `role_conflict_in_file`, `stale_source`, `duplicate_in_file`.
- `totals` is a count per action.

## Layout

```
web/
  package.json, package-lock.json, vite.config.ts, tsconfig*.json,
  index.html, .env.example
  src/
    main.tsx, App.tsx, index.css
    api/        client.ts (typed fetch wrapper), types.ts, errors.ts
    components/ UploadPanel, TotalsBar, PreviewTable, Filters, Pagination,
                ApplyPanel, ResultView, ErrorBanner
    hooks/      useImportFlow.ts (the state machine), usePagedRows.ts
    test/       setup, MSW handlers
```

## Behaviour

- **Flow:** choose file, upload, preview, review, apply, result. Model it as an explicit state machine in `useImportFlow`: `idle | uploading | previewing | previewed | applying | applied | error`. Only valid transitions are possible. Buttons are disabled while busy, so nothing can be double-submitted.
- **Upload:** file input plus drag and drop. Accept `.csv` only. Show the file name and size. Show API errors (413, 422, 400) as readable messages.
- **Preview:**
  - A totals bar with one count per action. Clicking a count filters the table to that action.
  - The table shows line, action, reason (a plain-language label for each reason code, plus the code itself).
  - Filters: action and reason.
  - Pagination is **server-side** through the API. The browser must never hold all rows (files can have 200,000 rows).
  - Changing a filter resets to page 1.
- **Make it obvious what will change and why:** colour and a text label per action (not colour alone), and a short summary sentence, for example "120 will be created, 30 updated, 400 unchanged. 12 rows are skipped and 3 conflict and will not be imported."
- **Apply:** a button with a confirmation step that states the totals. If the API returns 409 (another import running, or no preview), show the message and keep the user on the preview.
- **Result:** totals from the apply, the same filterable table (from `/result`), and a "Download rejects.csv" link to the API (a plain `<a href download>`, no fetching the file into memory). Show it only if skip + conflict > 0.
- **Start over** resets the flow.
- Loading and empty states, and error banners with the API error code and message. Never show raw stack traces or `[object Object]`.
- **Accessibility:** labels on inputs, buttons not divs, visible focus, `aria-live` for status messages, keyboard-usable table filters.
- **Config:** the dev server proxies `/api` to the URL in the env var `VITE_API_PROXY_TARGET` (default `http://localhost:8080`). The client calls relative `/api/...` URLs, so there is no CORS and no hard-coded host. Document the variable in `web/.env.example`.

## `.gitignore`

Expand the root `.gitignore` for the Node part. Keep every existing line. Add at least:

```
node_modules/
web/dist/
web/coverage/
web/.vite/
*.tsbuildinfo
npm-debug.log*
.env.local
.env.*.local
.DS_Store
```

- Do NOT ignore `package-lock.json` or `web/.env.example`.
- If `web/` gets its own `.gitignore`, make sure the two do not contradict each other.
- Check with `git status` that no build output or `node_modules` is tracked.

## Docker

Add a `web` service to `docker-compose.yml`:

- node 22, working dir `/app/web`, volume-mount the code
- command: `npm ci && npm run dev -- --host 0.0.0.0`
- expose the Vite port
- `VITE_API_PROXY_TARGET` points at the `api` service
- mount `node_modules` as a separate volume, so the host's does not leak into the container

`docker compose up` must start db, api and web together.

## Rules for every step

- Follow `docs/CONVENTIONS.md`: strict types in TypeScript, small commits with imperative subject lines, one logical change per commit.
- Test behaviour, not implementation details. Query by role, label and text like a user would. A bug fix comes with a test that failed before the fix.
- Minimum one commit per step.
- Do the steps in order, **without waiting for me between steps**.
- After every step, before starting the next one, run `npm run typecheck`, `npm run lint`, `npm test` and `npm run build`. If any fails, fix it in that step. Do not move on with a red check, and do not delete or weaken a test to make it pass.

## When to stop and ask

Stop only if:

- the API in `src/Http` differs from the contract above in a way that changes the UI design,
- something in this plan conflicts with the existing code,
- you have tried to fix the same failure three times without success.

Otherwise keep going until Step 8 is done.

## Steps

**Step 1: scaffold**

- Create `web/` with Vite React TS, strict tsconfig, Tailwind via the Vite plugin, ESLint, and Vitest + RTL + MSW configured.
- Add a placeholder `App` with one passing test.
- Update the root `.gitignore` in its own commit.

**Step 2: API layer**

- `types.ts` mirrors the contract above (union types for action and reason).
- `client.ts`, and `errors.ts` that turns the error shape and network failures into one `ApiError` type.
- Unit tests with MSW for success, each error status and a network failure.

**Step 3: `useImportFlow` state machine**

- Tests for the transitions, including "cannot apply before preview" and "double click does not double submit".

**Step 4: `UploadPanel` and upload-to-preview**

- Tests: wrong file type, 413 shown, 422 shown, success moves to `previewed`.

**Step 5: table, filters and paging**

- `TotalsBar`, `Filters`, `PreviewTable`, `Pagination`, with `usePagedRows`.
- Tests: filter by action and by reason sends the right query, page resets on filter change, only one page of rows is ever in the DOM, empty state.

**Step 6: apply and result**

- `ApplyPanel` with confirmation, `ResultView` and the rejects.csv link.
- Tests: confirm required before apply, 409 shown and state kept, the rejects link has the right href and is hidden when nothing was rejected.

**Step 7: Docker and proxy**

- Docker `web` service and the env/proxy setup.
- Check that `docker compose up` starts all three services and the UI can complete a full import against `sample/small.csv`. Describe how you checked.

**Step 8: docs**

- README section for the UI: setup, scripts, env vars, how to run tests.
- `DECISIONS.md` entries for: server-side paging, state machine, proxy instead of CORS, link download for rejects.csv, no state/router/UI libraries, Tailwind version.

## Final report

When everything is finished, give one report:

- the list of commits (`git log --oneline`)
- the result of typecheck, lint, test and build
- how you checked the full flow against `sample/small.csv` in Step 7
- every place where you made a decision this plan did not cover
- anything you could not do or are unsure about
