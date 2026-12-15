import type { ApiErrorBody } from "./types";

/**
 * The single error type the UI handles. HTTP errors carry their
 * status and the API error code; network failures have status 0
 * and code "network_error".
 */
export class ApiError extends Error {
  readonly status: number;
  readonly code: string;

  constructor(status: number, code: string, message: string) {
    super(message);
    this.name = "ApiError";
    this.status = status;
    this.code = code;
  }
}

export function networkError(): ApiError {
  return new ApiError(
    0,
    "network_error",
    "Could not reach the API. Please check the connection and try again.",
  );
}

function isApiErrorBody(value: unknown): value is ApiErrorBody {
  if (typeof value !== "object" || value === null) {
    return false;
  }

  const error = (value as { error?: unknown }).error;

  return (
    typeof error === "object" &&
    error !== null &&
    typeof (error as { code?: unknown }).code === "string" &&
    typeof (error as { message?: unknown }).message === "string"
  );
}

/** Turn a non-2xx response into an ApiError, whatever its body. */
export async function apiErrorFromResponse(
  response: Response,
): Promise<ApiError> {
  let body: unknown;

  try {
    body = (await response.json()) as unknown;
  } catch {
    body = null;
  }

  if (isApiErrorBody(body)) {
    return new ApiError(
      response.status,
      body.error.code,
      body.error.message,
    );
  }

  return new ApiError(
    response.status,
    "unknown_error",
    `The request failed with status ${response.status}.`,
  );
}
