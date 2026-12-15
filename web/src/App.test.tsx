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
