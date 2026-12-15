import { useState } from "react";
import type { DragEvent } from "react";

interface UploadPanelProps {
  onSubmit: (file: File) => void;
  busy: boolean;
}

function formatSize(bytes: number): string {
  if (bytes < 1024) {
    return `${bytes} B`;
  }
  if (bytes < 1024 * 1024) {
    return `${(bytes / 1024).toFixed(1)} KiB`;
  }

  return `${(bytes / (1024 * 1024)).toFixed(1)} MiB`;
}

function isCsvFile(file: File): boolean {
  return /\.csv$/i.test(file.name);
}

/**
 * File picker plus drag-and-drop. Only .csv files are accepted;
 * anything else is rejected here with a readable message and
 * never sent to the API.
 */
export default function UploadPanel({ onSubmit, busy }: UploadPanelProps) {
  const [selectedFile, setSelectedFile] = useState<File | null>(null);
  const [localError, setLocalError] = useState<string | null>(null);
  const [dragging, setDragging] = useState(false);

  function acceptFile(file: File | undefined): void {
    if (file === undefined) {
      return;
    }

    if (!isCsvFile(file)) {
      setSelectedFile(null);
      setLocalError(
        `"${file.name}" is not a CSV file. Please choose a .csv file.`,
      );
      return;
    }

    setLocalError(null);
    setSelectedFile(file);
  }

  function handleDrop(event: DragEvent<HTMLDivElement>): void {
    event.preventDefault();
    setDragging(false);
    acceptFile(event.dataTransfer.files[0]);
  }

  return (
    <section aria-label="Upload enrolment CSV" className="space-y-3">
      <div
        onDragOver={(event) => {
          event.preventDefault();
          setDragging(true);
        }}
        onDragLeave={() => setDragging(false)}
        onDrop={handleDrop}
        className={
          dragging
            ? "rounded border-2 border-dashed border-blue-500 bg-blue-50 p-6 text-center"
            : "rounded border-2 border-dashed border-gray-300 p-6 text-center"
        }
      >
        <div className="space-y-2">
          <label htmlFor="csv-file" className="font-medium">
            CSV file
          </label>
          <div>
            <input
              id="csv-file"
              type="file"
              accept=".csv"
              disabled={busy}
              onChange={(event) => acceptFile(event.target.files?.[0])}
            />
          </div>
          <p className="text-sm text-gray-600">
            or drag and drop a CSV file here
          </p>
        </div>
      </div>

      {selectedFile !== null && (
        <p className="text-sm">
          Selected: <span className="font-medium">{selectedFile.name}</span>{" "}
          ({formatSize(selectedFile.size)})
        </p>
      )}

      {localError !== null && (
        <p role="alert" className="text-sm font-medium text-red-700">
          {localError}
        </p>
      )}

      <button
        type="button"
        disabled={busy || selectedFile === null}
        onClick={() => {
          if (selectedFile !== null) {
            onSubmit(selectedFile);
          }
        }}
        className="rounded bg-blue-600 px-4 py-2 font-medium text-white disabled:cursor-not-allowed disabled:opacity-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-800"
      >
        {busy ? "Working..." : "Upload and preview"}
      </button>
    </section>
  );
}
