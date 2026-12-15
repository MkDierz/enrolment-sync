import type { Reason } from "../api/types";

export const REASON_LABELS: Record<Reason, string> = {
  ok: "OK",
  invalid_email: "Invalid email address",
  missing_field: "Missing required field",
  bad_date: "Invalid date",
  ends_before_start: "Ends before it starts",
  role_conflict_in_file: "Role conflict in file",
  stale_source: "Older source data",
  duplicate_in_file: "Duplicate row in file",
};

export function reasonLabel(reason: Reason): string {
  return REASON_LABELS[reason];
}
