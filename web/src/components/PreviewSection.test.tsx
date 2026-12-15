import { render, screen, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { http, HttpResponse } from "msw";
import { beforeEach, describe, expect, it } from "vitest";
import type { OutcomeRow, Totals } from "../api/types";
import { server } from "../test/server";
import PreviewSection from "./PreviewSection";

const ALL_ROWS: OutcomeRow[] = [
  { line: 1, action: "create", reason: "ok" },
  { line: 2, action: "update", reason: "ok" },
  { line: 3, action: "unchanged", reason: "ok" },
  { line: 4, action: "skip", reason: "bad_date" },
  { line: 5, action: "skip", reason: "invalid_email" },
  { line: 6, action: "conflict", reason: "role_conflict_in_file" },
];

const TOTALS: Totals = {
  create: 1,
  update: 1,
  unchanged: 1,
  skip: 2,
  conflict: 1,
};

let capturedUrls: string[] = [];

function mockPreviewEndpoint(): void {
  server.use(
    http.get("/api/imports/:id/preview", ({ request }) => {
      const url = new URL(request.url);
      capturedUrls.push(url.toString());

      const action = url.searchParams.get("action");
      const reason = url.searchParams.get("reason");
      const page = Number(url.searchParams.get("page") ?? "1");
      const perPage = Number(url.searchParams.get("per_page") ?? "100");

      const matching = ALL_ROWS.filter(
        (row) =>
          (action === null || row.action === action) &&
          (reason === null || row.reason === reason),
      );
      const start = (page - 1) * perPage;

      return HttpResponse.json({
        totals: TOTALS,
        page,
        per_page: perPage,
        total_matching: matching.length,
        rows: matching.slice(start, start + perPage),
      });
    }),
  );
}

function tableBodyRows(): Element[] {
  const table = screen.getByRole("table");
  const bodyRows = table.querySelectorAll("tbody tr");

  return [...bodyRows];
}

describe("PreviewSection", () => {
  beforeEach(() => {
    capturedUrls = [];
    mockPreviewEndpoint();
  });

  it("fetches and renders the first page with totals", async () => {
    render(
      <PreviewSection stage="preview" importId="abc123" heading="Preview" perPage={2} />,
    );

    expect(
      await screen.findByText(/1 will be created, 1 updated, 1 unchanged/),
    ).toBeInTheDocument();
    expect(tableBodyRows()).toHaveLength(2);
    expect(screen.getByText("Page 1 of 3")).toBeInTheDocument();

    const lastUrl = new URL(capturedUrls[capturedUrls.length - 1] ?? "");
    expect(lastUrl.searchParams.get("page")).toBe("1");
    expect(lastUrl.searchParams.get("per_page")).toBe("2");
  });

  it("filter by action sends the right query", async () => {
    const user = userEvent.setup();
    render(
      <PreviewSection stage="preview" importId="abc123" heading="Preview" />,
    );

    await screen.findByText(/1 will be created/);
    await user.selectOptions(screen.getByLabelText("Action"), "skip");

    expect(
      await within(screen.getByRole("table")).findByText(/bad_date/),
    ).toBeInTheDocument();

    const lastUrl = new URL(capturedUrls[capturedUrls.length - 1] ?? "");
    expect(lastUrl.searchParams.get("action")).toBe("skip");
    expect(lastUrl.searchParams.get("page")).toBe("1");
    expect(tableBodyRows()).toHaveLength(2);
  });

  it("filter by reason sends the right query", async () => {
    const user = userEvent.setup();
    render(
      <PreviewSection stage="preview" importId="abc123" heading="Preview" />,
    );

    await screen.findByText(/1 will be created/);
    await user.selectOptions(screen.getByLabelText("Reason"), "bad_date");

    expect(
      await screen.findByDisplayValue(/Invalid date \(bad_date\)/),
    ).toBeInTheDocument();

    const lastUrl = new URL(capturedUrls[capturedUrls.length - 1] ?? "");
    expect(lastUrl.searchParams.get("reason")).toBe("bad_date");
    expect(lastUrl.searchParams.get("page")).toBe("1");
    expect(tableBodyRows()).toHaveLength(1);
  });

  it("clicking a totals count filters by that action", async () => {
    const user = userEvent.setup();
    render(
      <PreviewSection stage="preview" importId="abc123" heading="Preview" />,
    );

    await user.click(
      await screen.findByRole("button", { name: /conflict: 1/ }),
    );

    const lastUrl = new URL(capturedUrls[capturedUrls.length - 1] ?? "");
    expect(lastUrl.searchParams.get("action")).toBe("conflict");
    expect(tableBodyRows()).toHaveLength(1);
  });

  it("changing a filter resets to page 1", async () => {
    const user = userEvent.setup();
    render(
      <PreviewSection stage="preview" importId="abc123" heading="Preview" perPage={2} />,
    );

    await user.click(await screen.findByRole("button", { name: "Next page" }));
    expect(await screen.findByText("Page 2 of 3")).toBeInTheDocument();

    await user.selectOptions(screen.getByLabelText("Action"), "create");

    const lastUrl = new URL(capturedUrls[capturedUrls.length - 1] ?? "");
    expect(lastUrl.searchParams.get("action")).toBe("create");
    expect(lastUrl.searchParams.get("page")).toBe("1");
    expect(await screen.findByText("Page 1 of 1")).toBeInTheDocument();
  });

  it("only renders one page of rows in the table", async () => {
    const user = userEvent.setup();
    render(
      <PreviewSection stage="preview" importId="abc123" heading="Preview" perPage={2} />,
    );

    await screen.findByText("Page 1 of 3");
    expect(tableBodyRows()).toHaveLength(2);

    await user.click(screen.getByRole("button", { name: "Next page" }));

    expect(await screen.findByText("Page 2 of 3")).toBeInTheDocument();
    const rows = tableBodyRows();
    expect(rows).toHaveLength(2);
    expect(rows[0]?.textContent).toContain("3");
    expect(rows[1]?.textContent).toContain("4");
  });

  it("shows an empty state when no rows match", async () => {
    server.use(
      http.get("/api/imports/:id/preview", () =>
        HttpResponse.json({
          totals: TOTALS,
          page: 1,
          per_page: 100,
          total_matching: 0,
          rows: [],
        }),
      ),
    );

    render(
      <PreviewSection stage="preview" importId="abc123" heading="Preview" />,
    );

    expect(
      await screen.findByText("No rows match the current filters."),
    ).toBeInTheDocument();
  });
});
