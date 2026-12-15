import { useEffect, useState } from "react";
import { getPagedRows } from "../api/client";
import { ApiError, networkError } from "../api/errors";
import type {
  Action,
  OutcomeRow,
  Reason,
  Stage,
  Totals,
} from "../api/types";

export interface PagedRowsState {
  rows: OutcomeRow[];
  totals: Totals | null;
  totalMatching: number;
  loading: boolean;
  error: ApiError | null;
}

const EMPTY: PagedRowsState = {
  rows: [],
  totals: null,
  totalMatching: 0,
  loading: false,
  error: null,
};

/**
 * Fetches one page of outcomes from the API. Only the requested
 * page is held in memory; the server counts and slices the rest.
 * Loading is derived from whether the last completed fetch key
 * matches the current parameters.
 */
export function usePagedRows(
  stage: Stage,
  id: string | null,
  action: Action | undefined,
  reason: Reason | undefined,
  page: number,
  perPage = 100,
): PagedRowsState {
  const key = `${stage}|${id ?? ""}|${action ?? ""}|${reason ?? ""}|${page}|${perPage}`;
  const [result, setResult] = useState<{
    key: string;
    data: PagedRowsState;
  } | null>(null);

  useEffect(() => {
    if (id === null) {
      return;
    }

    const controller = new AbortController();

    getPagedRows(stage, id, { action, reason, page, perPage }, controller.signal)
      .then((data) => {
        setResult({
          key,
          data: {
            rows: data.rows,
            totals: data.totals,
            totalMatching: data.total_matching,
            loading: false,
            error: null,
          },
        });
      })
      .catch((caught: unknown) => {
        if (controller.signal.aborted) {
          return;
        }
        if (caught instanceof DOMException && caught.name === "AbortError") {
          return;
        }

        setResult({
          key,
          data: {
            rows: [],
            totals: null,
            totalMatching: 0,
            loading: false,
            error: caught instanceof ApiError ? caught : networkError(),
          },
        });
      });

    return () => {
      controller.abort();
    };
  }, [stage, id, action, reason, page, perPage, key]);

  if (id === null) {
    return EMPTY;
  }

  if (result !== null && result.key === key) {
    return result.data;
  }

  return {
    rows: [],
    totals: result?.data.totals ?? null,
    totalMatching: result?.data.totalMatching ?? 0,
    loading: true,
    error: null,
  };
}
