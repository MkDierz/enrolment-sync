import { fireEvent, render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { http, HttpResponse } from "msw";
import { describe, expect, it } from "vitest";
import App from "./App";
import { server } from "./test/server";

const totals = {
  create: 1,
  update: 0,
  unchanged: 0,
  skip: 1,
  conflict: 0,
};

function mockSuccess(): { uploads: () => number } {
  let uploads = 0;

  server.use(
    http.post("/api/imports", () => {
      uploads += 1;

      return HttpResponse.json(
        { id: "abc123", filename: "enrolments.csv", size: 100 },
        { status: 201 },
      );
    }),
    http.post("/api/imports/:id/preview", () =>
      HttpResponse.json({ id: "abc123", totals }),
    ),
    http.get("/api/imports/:id/preview", () =>
      HttpResponse.json({
        totals,
        page: 1,
        per_page: 100,
        total_matching: 0,
        rows: [],
      }),
    ),
  );

  return { uploads: () => uploads };
}

describe("App upload flow", () => {
  it("renders the enrolment sync heading", () => {
    render(<App />);

    expect(
      screen.getByRole("heading", { name: "Enrolment Sync" }),
    ).toBeInTheDocument();
  });

  it("shows the selected file name and size", async () => {
    const user = userEvent.setup();
    render(<App />);

    const file = new File(["x".repeat(2048)], "enrolments.csv", {
      type: "text/csv",
    });
    await user.upload(screen.getByLabelText("CSV file"), file);

    expect(screen.getByText(/enrolments\.csv/)).toBeInTheDocument();
    expect(screen.getByText(/2\.0 KiB/)).toBeInTheDocument();
    expect(
      screen.getByRole("button", { name: "Upload and preview" }),
    ).toBeEnabled();
  });

  it("accepts a CSV dropped onto the drop zone", async () => {
    mockSuccess();
    const user = userEvent.setup();
    render(<App />);

    const file = new File(["x"], "dropped.csv", { type: "text/csv" });
    fireEvent.drop(screen.getByText(/drag and drop/), {
      dataTransfer: { files: [file] },
    });

    expect(screen.getByText(/dropped\.csv/)).toBeInTheDocument();

    await user.click(
      screen.getByRole("button", { name: "Upload and preview" }),
    );

    expect(
      await screen.findByRole("heading", { name: "Preview" }),
    ).toBeInTheDocument();
  });

  it("rejects a non-CSV file without calling the API", async () => {
    const { uploads } = mockSuccess();
    render(<App />);

    const file = new File(["x"], "notes.txt", { type: "text/plain" });
    fireEvent.drop(screen.getByText(/drag and drop/), {
      dataTransfer: { files: [file] },
    });

    expect(
      await screen.findByText(/is not a CSV file/),
    ).toBeInTheDocument();
    expect(
      screen.getByRole("button", { name: "Upload and preview" }),
    ).toBeDisabled();
    expect(uploads()).toBe(0);
  });

  it("shows a 413 error from the API", async () => {
    server.use(
      http.post("/api/imports", () =>
        HttpResponse.json(
          {
            error: {
              code: "file_too_large",
              message: "Uploaded file exceeds the maximum size.",
            },
          },
          { status: 413 },
        ),
      ),
    );
    const user = userEvent.setup();
    render(<App />);

    await user.upload(
      screen.getByLabelText("CSV file"),
      new File(["x"], "enrolments.csv", { type: "text/csv" }),
    );
    await user.click(
      screen.getByRole("button", { name: "Upload and preview" }),
    );

    expect(
      await screen.findByText(/Uploaded file exceeds the maximum size/),
    ).toBeInTheDocument();
    expect(screen.getByText(/file_too_large/)).toBeInTheDocument();
  });

  it("shows a 422 preview error and moves to the error state", async () => {
    server.use(
      http.post("/api/imports", () =>
        HttpResponse.json(
          { id: "abc123", filename: "enrolments.csv", size: 100 },
          { status: 201 },
        ),
      ),
      http.post("/api/imports/:id/preview", () =>
        HttpResponse.json(
          {
            error: {
              code: "invalid_csv",
              message: "Missing required columns: email",
            },
          },
          { status: 422 },
        ),
      ),
    );
    const user = userEvent.setup();
    render(<App />);

    await user.upload(
      screen.getByLabelText("CSV file"),
      new File(["x"], "enrolments.csv", { type: "text/csv" }),
    );
    await user.click(
      screen.getByRole("button", { name: "Upload and preview" }),
    );

    expect(
      await screen.findByText(/Missing required columns: email/),
    ).toBeInTheDocument();
    expect(screen.getByText(/invalid_csv/)).toBeInTheDocument();
    expect(screen.getByText("Something went wrong")).toBeInTheDocument();
  });

  it("successful upload and preview moves to the previewed state", async () => {
    mockSuccess();
    const user = userEvent.setup();
    render(<App />);

    await user.upload(
      screen.getByLabelText("CSV file"),
      new File(["x"], "enrolments.csv", { type: "text/csv" }),
    );
    await user.click(
      screen.getByRole("button", { name: "Upload and preview" }),
    );

    expect(
      await screen.findByRole("heading", { name: "Preview" }),
    ).toBeInTheDocument();
  });
});

describe("App apply flow", () => {
  const previewTotals = {
    create: 1,
    update: 0,
    unchanged: 0,
    skip: 1,
    conflict: 0,
  };

  function mockFullFlow(options: {
    applyResponse: () => Response;
    resultTotals?: typeof previewTotals;
  }): { applies: () => number } {
    let applies = 0;
    const resultTotals = options.resultTotals ?? previewTotals;

    server.use(
      http.post("/api/imports", () =>
        HttpResponse.json(
          { id: "abc123", filename: "enrolments.csv", size: 100 },
          { status: 201 },
        ),
      ),
      http.post("/api/imports/:id/preview", () =>
        HttpResponse.json({ id: "abc123", totals: previewTotals }),
      ),
      http.get("/api/imports/:id/preview", () =>
        HttpResponse.json({
          totals: previewTotals,
          page: 1,
          per_page: 100,
          total_matching: 2,
          rows: [
            { line: 1, action: "create", reason: "ok" },
            { line: 2, action: "skip", reason: "bad_date" },
          ],
        }),
      ),
      http.post("/api/imports/:id/apply", async () => {
        applies += 1;

        return options.applyResponse();
      }),
      http.get("/api/imports/:id/result", () =>
        HttpResponse.json({
          totals: resultTotals,
          page: 1,
          per_page: 100,
          total_matching: 2,
          rows: [
            { line: 1, action: "create", reason: "ok" },
            { line: 2, action: "skip", reason: "bad_date" },
          ],
        }),
      ),
    );

    return { applies: () => applies };
  }

  async function driveToPreview(
    user: ReturnType<typeof userEvent.setup>,
  ): Promise<void> {
    render(<App />);
    await user.upload(
      screen.getByLabelText("CSV file"),
      new File(["x"], "enrolments.csv", { type: "text/csv" }),
    );
    await user.click(
      screen.getByRole("button", { name: "Upload and preview" }),
    );
    expect(
      await screen.findByRole("heading", { name: "Preview" }),
    ).toBeInTheDocument();
    expect(
      await screen.findByRole("button", { name: "Apply import" }),
    ).toBeInTheDocument();
  }

  it("requires confirmation before applying, and cancel sends nothing", async () => {
    const { applies } = mockFullFlow({
      applyResponse: () =>
        HttpResponse.json({ id: "abc123", totals: previewTotals }),
    });
    const user = userEvent.setup();
    await driveToPreview(user);

    await user.click(screen.getByRole("button", { name: "Apply import" }));

    expect(
      await screen.findByRole("heading", { name: "Apply this import?" }),
    ).toBeInTheDocument();
    expect(screen.getAllByText(/1 will be created/).length).toBeGreaterThan(0);
    expect(applies()).toBe(0);

    await user.click(screen.getByRole("button", { name: "Cancel" }));

    expect(
      screen.queryByRole("heading", { name: "Apply this import?" }),
    ).not.toBeInTheDocument();
    expect(applies()).toBe(0);
  });

  it("confirming applies and shows the result with a rejects link", async () => {
    mockFullFlow({
      applyResponse: () =>
        HttpResponse.json({ id: "abc123", totals: previewTotals }),
    });
    const user = userEvent.setup();
    await driveToPreview(user);

    await user.click(screen.getByRole("button", { name: "Apply import" }));
    await user.click(
      await screen.findByRole("button", { name: "Confirm apply" }),
    );

    expect(
      await screen.findByRole("heading", { name: "Result" }),
    ).toBeInTheDocument();

    const link = await screen.findByRole("link", {
      name: "Download rejects.csv",
    });
    expect(link.getAttribute("href")).toBe(
      "/api/imports/abc123/rejects.csv",
    );
    expect(link.hasAttribute("download")).toBe(true);
  });

  it("hides the rejects link when nothing was rejected", async () => {
    const cleanTotals = {
      create: 2,
      update: 0,
      unchanged: 0,
      skip: 0,
      conflict: 0,
    };
    mockFullFlow({
      applyResponse: () =>
        HttpResponse.json({ id: "abc123", totals: cleanTotals }),
      resultTotals: cleanTotals,
    });
    const user = userEvent.setup();
    await driveToPreview(user);

    await user.click(screen.getByRole("button", { name: "Apply import" }));
    await user.click(
      await screen.findByRole("button", { name: "Confirm apply" }),
    );

    expect(
      await screen.findByRole("heading", { name: "Result" }),
    ).toBeInTheDocument();
    expect(
      screen.queryByRole("link", { name: "Download rejects.csv" }),
    ).not.toBeInTheDocument();
  });

  it("shows a 409 and keeps the user on the preview", async () => {
    mockFullFlow({
      applyResponse: () =>
        HttpResponse.json(
          {
            error: {
              code: "conflict",
              message: "Another import is already running",
            },
          },
          { status: 409 },
        ),
    });
    const user = userEvent.setup();
    await driveToPreview(user);

    await user.click(screen.getByRole("button", { name: "Apply import" }));
    await user.click(
      await screen.findByRole("button", { name: "Confirm apply" }),
    );

    expect(
      await screen.findByText(/Another import is already running/),
    ).toBeInTheDocument();
    expect(
      screen.getByRole("heading", { name: "Preview" }),
    ).toBeInTheDocument();
    expect(
      screen.getByRole("button", { name: /Apply import|Confirm apply/ }),
    ).toBeInTheDocument();
  });
});
