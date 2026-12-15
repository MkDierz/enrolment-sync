import { useRef, useState } from "react";
import { createApply, createPreview, uploadImport } from "../api/client";
import { ApiError, networkError } from "../api/errors";
import type { Totals } from "../api/types";

/**
 * The import flow as an explicit state machine:
 * idle -> uploading -> previewing -> previewed -> applying ->
 * applied, with error reachable from any step. Only the valid
 * transitions below can occur, and a synchronous busy guard makes
 * double submission impossible even within a single tick.
 */
export type FlowState =
  | "idle"
  | "uploading"
  | "previewing"
  | "previewed"
  | "applying"
  | "applied"
  | "error";

export interface UseImportFlow {
  state: FlowState;
  importId: string | null;
  filename: string | null;
  fileSize: number | null;
  previewTotals: Totals | null;
  resultTotals: Totals | null;
  error: ApiError | null;
  uploadAndPreview: (file: File) => Promise<void>;
  apply: () => Promise<void>;
  reset: () => void;
}

function asApiError(error: unknown): ApiError {
  return error instanceof ApiError ? error : networkError();
}

export function useImportFlow(): UseImportFlow {
  const [state, setState] = useState<FlowState>("idle");
  const [importId, setImportId] = useState<string | null>(null);
  const [filename, setFilename] = useState<string | null>(null);
  const [fileSize, setFileSize] = useState<number | null>(null);
  const [previewTotals, setPreviewTotals] = useState<Totals | null>(null);
  const [resultTotals, setResultTotals] = useState<Totals | null>(null);
  const [error, setError] = useState<ApiError | null>(null);
  const busyRef = useRef(false);

  async function uploadAndPreview(file: File): Promise<void> {
    if (busyRef.current || (state !== "idle" && state !== "error")) {
      return;
    }

    busyRef.current = true;
    setError(null);
    setState("uploading");

    try {
      const uploaded = await uploadImport(file);
      setImportId(uploaded.id);
      setFilename(uploaded.filename);
      setFileSize(uploaded.size);

      setState("previewing");
      const preview = await createPreview(uploaded.id);
      setPreviewTotals(preview.totals);
      setState("previewed");
    } catch (caught) {
      setError(asApiError(caught));
      setState("error");
    } finally {
      busyRef.current = false;
    }
  }

  async function apply(): Promise<void> {
    if (busyRef.current || state !== "previewed" || importId === null) {
      return;
    }

    busyRef.current = true;
    setError(null);
    setState("applying");

    try {
      const applied = await createApply(importId);
      setResultTotals(applied.totals);
      setState("applied");
    } catch (caught) {
      const apiError = asApiError(caught);
      setError(apiError);
      // A 409 (another import running, or no preview) keeps the
      // user on the preview so they can retry; anything else is
      // a flow error.
      setState(apiError.status === 409 ? "previewed" : "error");
    } finally {
      busyRef.current = false;
    }
  }

  function reset(): void {
    if (busyRef.current) {
      return;
    }

    setState("idle");
    setImportId(null);
    setFilename(null);
    setFileSize(null);
    setPreviewTotals(null);
    setResultTotals(null);
    setError(null);
  }

  return {
    state,
    importId,
    filename,
    fileSize,
    previewTotals,
    resultTotals,
    error,
    uploadAndPreview,
    apply,
    reset,
  };
}
