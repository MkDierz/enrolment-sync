import { useState } from "react";
import { usePagedRows } from "../hooks/usePagedRows";
import type { Action, Reason, Stage } from "../api/types";
import ErrorBanner from "./ErrorBanner";
import Filters from "./Filters";
import Pagination from "./Pagination";
import PreviewTable from "./PreviewTable";
import TotalsBar from "./TotalsBar";

interface PreviewSectionProps {
  stage: Stage;
  importId: string;
  heading: string;
  perPage?: number;
}

/**
 * Filterable, server-paged outcome table for one stage (preview
 * or result). Changing a filter always returns to page 1.
 */
export default function PreviewSection({
  stage,
  importId,
  heading,
  perPage = 100,
}: PreviewSectionProps) {
  const [action, setAction] = useState<Action | undefined>(undefined);
  const [reason, setReason] = useState<Reason | undefined>(undefined);
  const [page, setPage] = useState(1);

  const { rows, totals, totalMatching, loading, error } = usePagedRows(
    stage,
    importId,
    action,
    reason,
    page,
    perPage,
  );

  function handleActionChange(next: Action | undefined): void {
    setAction(next);
    setPage(1);
  }

  function handleReasonChange(next: Reason | undefined): void {
    setReason(next);
    setPage(1);
  }

  return (
    <section aria-label={heading} className="space-y-4">
      <h2 className="text-lg font-semibold">{heading}</h2>

      {totals !== null && (
        <TotalsBar totals={totals} activeAction={action} onSelect={handleActionChange} />
      )}

      <Filters
        action={action}
        reason={reason}
        onActionChange={handleActionChange}
        onReasonChange={handleReasonChange}
      />

      <ErrorBanner error={error} />

      <PreviewTable rows={rows} loading={loading} />

      <Pagination
        page={page}
        perPage={perPage}
        totalMatching={totalMatching}
        onPageChange={setPage}
      />
    </section>
  );
}
