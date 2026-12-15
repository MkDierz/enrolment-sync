import { useState } from "react";
import ApplyPanel from "./components/ApplyPanel";
import ErrorBanner from "./components/ErrorBanner";
import PreviewSection from "./components/PreviewSection";
import ResultView from "./components/ResultView";
import UploadPanel from "./components/UploadPanel";
import { useImportFlow } from "./hooks/useImportFlow";
import type { FlowState } from "./hooks/useImportFlow";

const STATUS_TEXT: Record<FlowState, string> = {
  idle: "",
  uploading: "Uploading file...",
  previewing: "Creating preview...",
  previewed: "Preview ready",
  applying: "Applying import...",
  applied: "Import applied",
  error: "Something went wrong",
};

export default function App() {
  const flow = useImportFlow();
  const [panelKey, setPanelKey] = useState(0);

  const busy =
    flow.state === "uploading" ||
    flow.state === "previewing" ||
    flow.state === "applying";

  const showUploadPanel =
    flow.state === "idle" ||
    flow.state === "uploading" ||
    flow.state === "previewing" ||
    flow.state === "error";

  function startOver(): void {
    flow.reset();
    setPanelKey((key) => key + 1);
  }

  return (
    <main className="mx-auto max-w-3xl space-y-6 px-4 py-10">
      <header>
        <h1 className="text-2xl font-semibold">Enrolment Sync</h1>
        <p className="mt-2 text-gray-700">
          Upload an enrolment CSV, preview the changes, then apply them.
        </p>
      </header>

      <div aria-live="polite" className="min-h-6 font-medium">
        {STATUS_TEXT[flow.state]}
      </div>

      <ErrorBanner error={flow.error} />

      {flow.filename !== null && (
        <p className="text-sm text-gray-700">
          File: <span className="font-medium">{flow.filename}</span>
          {flow.fileSize !== null ? ` (${flow.fileSize} bytes)` : ""}
        </p>
      )}

      {showUploadPanel && (
        <UploadPanel
          key={panelKey}
          busy={busy}
          onSubmit={(file) => {
            void flow.uploadAndPreview(file);
          }}
        />
      )}

      {(flow.state === "previewed" || flow.state === "applying") &&
        flow.importId !== null && (
          <div className="space-y-4">
            <PreviewSection
              stage="preview"
              importId={flow.importId}
              heading="Preview"
            />
            {flow.previewTotals !== null && (
              <ApplyPanel
                totals={flow.previewTotals}
                busy={flow.state === "applying"}
                onApply={() => {
                  void flow.apply();
                }}
              />
            )}
          </div>
        )}

      {flow.state === "applied" &&
        flow.importId !== null &&
        flow.resultTotals !== null && (
          <ResultView importId={flow.importId} totals={flow.resultTotals} />
        )}

      {flow.state !== "idle" && (
        <button
          type="button"
          disabled={busy}
          onClick={startOver}
          className="rounded border border-gray-400 px-4 py-2 font-medium disabled:cursor-not-allowed disabled:opacity-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-800"
        >
          Start over
        </button>
      )}
    </main>
  );
}
