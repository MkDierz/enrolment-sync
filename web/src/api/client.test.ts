import { http, HttpResponse } from "msw";
import { describe, expect, it } from "vitest";
import {
  createApply,
  createPreview,
  getPagedRows,
  uploadImport,
} from "./client";
import { ApiError } from "./errors";
import { server } from "../test/server";

const totals = {
  create: 1,
  update: 2,
  unchanged: 3,
  skip: 4,
  conflict: 5,
};

describe("uploadImport", () => {
  it("posts the file as multipart and returns the metadata", async () => {
    let fieldName: string | null = null;

    server.use(
      http.post("/api/imports", async ({ request }) => {
        const bodyText = await request.text();
        fieldName = bodyText.includes('name="file"') ? "file" : "other";

        return HttpResponse.json(
          { id: "abc123", filename: "enrolments.csv", size: 42 },
          { status: 201 },
        );
      }),
    );

    const result = await uploadImport(
      new File(["x"], "enrolments.csv", { type: "text/csv" }),
    );

    expect(fieldName).toBe("file");
    expect(result).toEqual({
      id: "abc123",
      filename: "enrolments.csv",
      size: 42,
    });
  });
});

describe("preview and apply calls", () => {
  it("createPreview posts to the preview endpoint", async () => {
    server.use(
      http.post("/api/imports/:id/preview", () =>
        HttpResponse.json({ id: "abc123", totals }),
      ),
    );

    await expect(createPreview("abc123")).resolves.toEqual({
      id: "abc123",
      totals,
    });
  });

  it("createApply posts to the apply endpoint", async () => {
    server.use(
      http.post("/api/imports/:id/apply", () =>
        HttpResponse.json({ id: "abc123", totals }),
      ),
    );

    await expect(createApply("abc123")).resolves.toEqual({
      id: "abc123",
      totals,
    });
  });
});

describe("getPagedRows", () => {
  it("sends action, reason, page and per_page query params", async () => {
    let capturedUrl = "";

    server.use(
      http.get("/api/imports/:id/preview", ({ request }) => {
        capturedUrl = request.url;

        return HttpResponse.json({
          totals,
          page: 2,
          per_page: 25,
          total_matching: 7,
          rows: [{ line: 26, action: "skip", reason: "bad_date" }],
        });
      }),
    );

    const result = await getPagedRows("preview", "abc123", {
      action: "skip",
      reason: "bad_date",
      page: 2,
      perPage: 25,
    });

    const query = new URL(capturedUrl).searchParams;
    expect(query.get("action")).toBe("skip");
    expect(query.get("reason")).toBe("bad_date");
    expect(query.get("page")).toBe("2");
    expect(query.get("per_page")).toBe("25");
    expect(result.rows).toEqual([
      { line: 26, action: "skip", reason: "bad_date" },
    ]);
    expect(result.total_matching).toBe(7);
  });

  it("omits undefined params", async () => {
    let capturedUrl = "";

    server.use(
      http.get("/api/imports/:id/result", ({ request }) => {
        capturedUrl = request.url;

        return HttpResponse.json({
          totals,
          page: 1,
          per_page: 100,
          total_matching: 0,
          rows: [],
        });
      }),
    );

    await getPagedRows("result", "abc123");

    expect(new URL(capturedUrl).search).toBe("");
  });
});

describe("error handling", () => {
  it.each([400, 404, 409, 413, 422, 500])(
    "turns a %i error body into an ApiError",
    async (status) => {
      server.use(
        http.post("/api/imports/:id/preview", () =>
          HttpResponse.json(
            {
              error: {
                code: `code_${status}`,
                message: `message ${status}`,
              },
            },
            { status },
          ),
        ),
      );

      const failure = await createPreview("abc123").catch(
        (error: unknown) => error,
      );

      expect(failure).toBeInstanceOf(ApiError);
      expect(failure).toMatchObject({
        status,
        code: `code_${status}`,
        message: `message ${status}`,
      });
    },
  );

  it("turns a non-JSON error body into a generic ApiError", async () => {
    server.use(
      http.post("/api/imports/:id/apply", () =>
        HttpResponse.text("boom", { status: 500 }),
      ),
    );

    const failure = await createApply("abc123").catch(
      (error: unknown) => error,
    );

    expect(failure).toBeInstanceOf(ApiError);
    expect(failure).toMatchObject({ status: 500, code: "unknown_error" });
    expect((failure as ApiError).message).toContain("500");
    expect((failure as ApiError).message).not.toContain("[object");
  });

  it("turns a network failure into a network ApiError", async () => {
    server.use(
      http.post("/api/imports", () => HttpResponse.error()),
    );

    const failure = await uploadImport(
      new File(["x"], "enrolments.csv"),
    ).catch((error: unknown) => error);

    expect(failure).toBeInstanceOf(ApiError);
    expect(failure).toMatchObject({
      status: 0,
      code: "network_error",
    });
  });
});
