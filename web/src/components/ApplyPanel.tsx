import { useState } from "react";
import type { Totals } from "../api/types";
import { totalsSummary } from "./TotalsBar";

interface ApplyPanelProps {
  totals: Totals;
  busy: boolean;
  onApply: () => void;
}

/**
 * Apply with a confirmation step that states the totals first.
 * Nothing is sent to the API until the user confirms.
 */
export default function ApplyPanel({ totals, busy, onApply }: ApplyPanelProps) {
  const [confirming, setConfirming] = useState(false);

  if (!confirming) {
    return (
      <button
        type="button"
        disabled={busy}
        onClick={() => setConfirming(true)}
        className="rounded bg-blue-600 px-4 py-2 font-medium text-white disabled:cursor-not-allowed disabled:opacity-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-800"
      >
        Apply import
      </button>
    );
  }

  return (
    <section
      aria-label="Confirm apply"
      className="space-y-3 rounded border border-amber-300 bg-amber-50 p-4"
    >
      <h3 className="font-semibold">Apply this import?</h3>
      <p>{totalsSummary(totals)}</p>
      <p className="text-gray-700">
        This will write these changes to the database.
      </p>
      <div className="flex gap-2">
        <button
          type="button"
          disabled={busy}
          onClick={onApply}
          className="rounded bg-blue-600 px-4 py-2 font-medium text-white disabled:cursor-not-allowed disabled:opacity-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-800"
        >
          {busy ? "Applying..." : "Confirm apply"}
        </button>
        <button
          type="button"
          disabled={busy}
          onClick={() => setConfirming(false)}
          className="rounded border border-gray-400 px-4 py-2 font-medium disabled:cursor-not-allowed disabled:opacity-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-800"
        >
          Cancel
        </button>
      </div>
    </section>
  );
}
