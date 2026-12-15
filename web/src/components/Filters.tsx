import { ACTIONS, REASONS } from "../api/types";
import type { Action, Reason } from "../api/types";
import { reasonLabel } from "./reasonLabels";

interface FiltersProps {
  action: Action | undefined;
  reason: Reason | undefined;
  onActionChange: (action: Action | undefined) => void;
  onReasonChange: (reason: Reason | undefined) => void;
}

const selectClass =
  "rounded border border-gray-300 px-2 py-1 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-800";

/** Action and reason filter selects (native, keyboard-usable). */
export default function Filters({
  action,
  reason,
  onActionChange,
  onReasonChange,
}: FiltersProps) {
  return (
    <form
      className="flex flex-wrap items-end gap-4"
      onSubmit={(event) => event.preventDefault()}
    >
      <div className="space-y-1">
        <label htmlFor="filter-action" className="block text-sm font-medium">
          Action
        </label>
        <select
          id="filter-action"
          className={selectClass}
          value={action ?? ""}
          onChange={(event) => {
            const value = event.target.value;
            onActionChange(value === "" ? undefined : (value as Action));
          }}
        >
          <option value="">All actions</option>
          {ACTIONS.map((option) => (
            <option key={option} value={option}>
              {option}
            </option>
          ))}
        </select>
      </div>

      <div className="space-y-1">
        <label htmlFor="filter-reason" className="block text-sm font-medium">
          Reason
        </label>
        <select
          id="filter-reason"
          className={selectClass}
          value={reason ?? ""}
          onChange={(event) => {
            const value = event.target.value;
            onReasonChange(value === "" ? undefined : (value as Reason));
          }}
        >
          <option value="">All reasons</option>
          {REASONS.map((option) => (
            <option key={option} value={option}>
              {reasonLabel(option)} ({option})
            </option>
          ))}
        </select>
      </div>
    </form>
  );
}
