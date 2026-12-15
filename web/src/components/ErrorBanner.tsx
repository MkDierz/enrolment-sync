import type { ApiError } from "../api/errors";

interface ErrorBannerProps {
  error: ApiError | null;
}

/** Shows the API error code and message; renders nothing when clear. */
export default function ErrorBanner({ error }: ErrorBannerProps) {
  if (error === null) {
    return null;
  }

  return (
    <div
      role="alert"
      className="rounded border border-red-300 bg-red-50 px-4 py-3 text-red-900"
    >
      <span className="font-medium">{error.message}</span>{" "}
      <span className="text-red-700">({error.code})</span>
    </div>
  );
}
