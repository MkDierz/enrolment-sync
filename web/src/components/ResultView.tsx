import { rejectsUrl } from "../api/client";
import type { Totals } from "../api/types";
import PreviewSection from "./PreviewSection";

interface ResultViewProps {
  importId: string;
  totals: Totals;
}

/**
 * The apply outcome: the same filterable paged table fed by
 * /result, plus a plain download link for rejects.csv (shown
 * only when some rows were skipped or conflicted).
 */
export default function ResultView({ importId, totals }: ResultViewProps) {
  const rejected = totals.skip + totals.conflict;

  return (
    <div className="space-y-4">
      <PreviewSection stage="result" importId={importId} heading="Result" />

      {rejected > 0 && (
        <p>
          <a
            href={rejectsUrl(importId)}
            download
            className="font-medium text-blue-700 underline focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-800"
          >
            Download rejects.csv
          </a>
        </p>
      )}
    </div>
  );
}
