import type { Action, OutcomeRow } from "../api/types";
import { reasonLabel } from "./reasonLabels";

interface PreviewTableProps {
  rows: OutcomeRow[];
  loading: boolean;
}

const ACTION_STYLES: Record<Action, string> = {
  create: "bg-green-100 text-green-900",
  update: "bg-blue-100 text-blue-900",
  unchanged: "bg-gray-100 text-gray-800",
  skip: "bg-amber-100 text-amber-900",
  conflict: "bg-red-100 text-red-900",
};

/**
 * One page of outcome rows. Action is shown as a coloured badge
 * with its text label (never colour alone); reason shows a
 * plain-language label plus the code itself.
 */
export default function PreviewTable({ rows, loading }: PreviewTableProps) {
  if (loading) {
    return <p className="text-gray-600">Loading rows...</p>;
  }

  if (rows.length === 0) {
    return <p className="text-gray-600">No rows match the current filters.</p>;
  }

  return (
    <div className="overflow-x-auto">
      <table className="w-full border-collapse text-left">
        <thead>
          <tr className="border-b">
            <th scope="col" className="px-3 py-2">Line</th>
            <th scope="col" className="px-3 py-2">Action</th>
            <th scope="col" className="px-3 py-2">Reason</th>
          </tr>
        </thead>
        <tbody>
          {rows.map((row) => (
            <tr key={row.line} className="border-b">
              <td className="px-3 py-2">{row.line}</td>
              <td className="px-3 py-2">
                <span
                  className={`inline-block rounded px-2 py-0.5 font-medium ${ACTION_STYLES[row.action]}`}
                >
                  {row.action}
                </span>
              </td>
              <td className="px-3 py-2">
                {reasonLabel(row.reason)} ({row.reason})
              </td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}
