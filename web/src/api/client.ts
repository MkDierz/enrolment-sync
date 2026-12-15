import { apiErrorFromResponse, networkError } from "./errors";
import type {
  PagedRowsParams,
  PagedRowsResponse,
  Stage,
  StageResponse,
  UploadResponse,
} from "./types";

/**
 * Typed fetch wrapper over the HTTP API. Calls use relative /api
 * URLs: in development Vite proxies them to the API service, and
 * in production the app is served behind the same origin.
 */

async function requestJson<T>(path: string, init?: RequestInit): Promise<T> {
  let response: Response;

  try {
    response = await fetch(path, init);
  } catch {
    throw networkError();
  }

  if (!response.ok) {
    throw await apiErrorFromResponse(response);
  }

  const data: unknown = await response.json().catch(() => null);

  return data as T;
}

export function uploadImport(
  file: File,
  signal?: AbortSignal,
): Promise<UploadResponse> {
  const form = new FormData();
  form.append("file", file);

  return requestJson<UploadResponse>("/api/imports", {
    method: "POST",
    body: form,
    signal,
  });
}

export function createPreview(
  id: string,
  signal?: AbortSignal,
): Promise<StageResponse> {
  return requestJson<StageResponse>(
    `/api/imports/${encodeURIComponent(id)}/preview`,
    { method: "POST", signal },
  );
}

export function createApply(
  id: string,
  signal?: AbortSignal,
): Promise<StageResponse> {
  return requestJson<StageResponse>(
    `/api/imports/${encodeURIComponent(id)}/apply`,
    { method: "POST", signal },
  );
}

export function getPagedRows(
  stage: Stage,
  id: string,
  params: PagedRowsParams = {},
  signal?: AbortSignal,
): Promise<PagedRowsResponse> {
  const query = new URLSearchParams();

  if (params.action !== undefined) {
    query.set("action", params.action);
  }
  if (params.reason !== undefined) {
    query.set("reason", params.reason);
  }
  if (params.page !== undefined) {
    query.set("page", String(params.page));
  }
  if (params.perPage !== undefined) {
    query.set("per_page", String(params.perPage));
  }

  const suffix = query.toString() === "" ? "" : `?${query.toString()}`;

  return requestJson<PagedRowsResponse>(
    `/api/imports/${encodeURIComponent(id)}/${stage}${suffix}`,
    { signal },
  );
}

/** Plain link target for the rejects download (never fetched). */
export function rejectsUrl(id: string): string {
  return `/api/imports/${encodeURIComponent(id)}/rejects.csv`;
}
