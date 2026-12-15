import { ACTIONS } from "../api/types";
import type { Action, Totals } from "../api/types";

interface TotalsBarProps {
  totals: Totals;
  activeAction: Action | undefined;
  onSelect: (action: Action | undefined) => void;
}

function formatCount(value: number): string {
  return value.toLocaleString("en-NZ");
}

/** One-sentence summary of what will change, e.g. for apply. */
export function totalsSummary(totals: Totals): string {
  return (
    `${formatCount(totals.create)} will be created, ` +
    `${formatCount(totals.update)} updated, ` +
    `${formatCount(totals.unchanged)} unchanged. ` +
    `${formatCount(totals.skip)} rows are skipped and ` +
    `${formatCount(totals.conflict)} conflict and will not be imported.`
  );
}

/**
 * Per-action counts. Each count is a button that filters the
 * table to that action; "All rows" clears the action filter.
 */
export default function TotalsBar({
  totals,
  activeAction,
  onSelect,
}: TotalsBarProps) {
  const totalRows = ACTIONS.reduce((sum, action) => sum + totals[action], 0);

  const buttonClass = (active: boolean): string =>
    `rounded border px-3 py-1 text-sm font-medium focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-800 ${
      active
        ? "border-blue-700 bg-blue-600 text-white"
        : "border-gray-300 bg-white hover:bg-gray-50"
    }`;

  return (
    <section aria-label="Totals" className="space-y-2">
      <p className="text-gray-800">{totalsSummary(totals)}</p>
      <div className="flex flex-wrap gap-2">
        <button
          type="button"
          aria-pressed={activeAction === undefined}
          onClick={() => onSelect(undefined)}
          className={buttonClass(activeAction === undefined)}
        >
          All rows: {formatCount(totalRows)}
        </button>
        {ACTIONS.map((action) => (
          <button
            key={action}
            type="button"
            aria-pressed={activeAction === action}
            onClick={() => onSelect(action)}
            className={buttonClass(activeAction === action)}
          >
            {action}: {formatCount(totals[action])}
          </button>
        ))}
      </div>
    </section>
  );
}
