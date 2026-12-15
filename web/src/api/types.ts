/**
 * Types mirroring the HTTP API contract in src/Http. The browser
 * never parses or classifies CSVs itself; it only renders what
 * the API returns.
 */

export const ACTIONS = [
  "create",
  "update",
  "unchanged",
  "skip",
  "conflict",
] as const;

export type Action = (typeof ACTIONS)[number];

export const REASONS = [
  "ok",
  "invalid_email",
  "missing_field",
  "bad_date",
  "ends_before_start",
  "role_conflict_in_file",
  "stale_source",
  "duplicate_in_file",
] as const;

export type Reason = (typeof REASONS)[number];

/** Count per action. */
export type Totals = Record<Action, number>;

export interface OutcomeRow {
  line: number;
  action: Action;
  reason: Reason;
}

export interface UploadResponse {
  id: string;
  filename: string;
  size: number;
}

/** Response of POST preview and POST apply. */
export interface StageResponse {
  id: string;
  totals: Totals;
}

export interface PagedRowsResponse {
  totals: Totals;
  page: number;
  per_page: number;
  total_matching: number;
  rows: OutcomeRow[];
}

export interface PagedRowsParams {
  action?: Action;
  reason?: Reason;
  page?: number;
  perPage?: number;
}

export type Stage = "preview" | "result";

export interface ApiErrorBody {
  error: {
    code: string;
    message: string;
  };
}
