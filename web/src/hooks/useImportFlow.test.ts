import { act, renderHook } from "@testing-library/react";
import { http, HttpResponse } from "msw";
import { describe, expect, it } from "vitest";
import { server } from "../test/server";
import { useImportFlow } from "./useImportFlow";

const previewTotals = {
  create: 3,
  update: 1,
  unchanged: 0,
  skip: 2,
  conflict: 1,
};

const resultTotals = {
  create: 3,
  update: 1,
  unchanged: 0,
  skip: 2,
  conflict: 1,
};

function csvFile(): File {
  return new File(["email,first_name\n"], "enrolments.csv", {
    type: "text/csv",
  });
}

function mockUploadAndPreview(): { uploadRequests: () => number } {
  let uploads = 0;

  server.use(
    http.post("/api/imports", () => {
      uploads += 1;

      return HttpResponse.json(
        { id: "abc123", filename: "enrolments.csv", size: 22 },
        { status: 201 },
      );
    }),
    http.post("/api/imports/:id/preview", () =>
      HttpResponse.json({ id: "abc123", totals: previewTotals }),
    ),
  );

  return { uploadRequests: () => uploads };
}

describe("useImportFlow", () => {
  it("uploads then previews into the previewed state", async () => {
    mockUploadAndPreview();
    const { result } = renderHook(() => useImportFlow());

    await act(async () => {
      await result.current.uploadAndPreview(csvFile());
    });

    expect(result.current.state).toBe("previewed");
    expect(result.current.importId).toBe("abc123");
    expect(result.current.filename).toBe("enrolments.csv");
    expect(result.current.previewTotals).toEqual(previewTotals);
    expect(result.current.error).toBeNull();
  });

  it("cannot apply before preview", async () => {
    let applyRequests = 0;
    server.use(
      http.post("/api/imports/:id/apply", () => {
        applyRequests += 1;

        return HttpResponse.json({ id: "abc123", totals: resultTotals });
      }),
    );

    const { result } = renderHook(() => useImportFlow());

    await act(async () => {
      await result.current.apply();
    });

    expect(applyRequests).toBe(0);
    expect(result.current.state).toBe("idle");
  });

  it("does not double-submit when upload is called twice", async () => {
    let release!: () => void;
    const gate = new Promise<void>((resolve) => {
      release = resolve;
    });
    let uploads = 0;
    let previews = 0;

    server.use(
      http.post("/api/imports", async () => {
        uploads += 1;
        await gate;

        return HttpResponse.json(
          { id: "abc123", filename: "enrolments.csv", size: 22 },
          { status: 201 },
        );
      }),
      http.post("/api/imports/:id/preview", () => {
        previews += 1;

        return HttpResponse.json({ id: "abc123", totals: previewTotals });
      }),
    );

    const { result } = renderHook(() => useImportFlow());

    let first!: Promise<void>;
    let second!: Promise<void>;
    act(() => {
      first = result.current.uploadAndPreview(csvFile());
      second = result.current.uploadAndPreview(csvFile());
    });
    release();
    await act(async () => {
      await Promise.all([first, second]);
    });

    expect(uploads).toBe(1);
    expect(previews).toBe(1);
    expect(result.current.state).toBe("previewed");
  });

  it("does not double-apply on a second apply call", async () => {
    mockUploadAndPreview();
    let applies = 0;
    server.use(
      http.post("/api/imports/:id/apply", () => {
        applies += 1;

        return HttpResponse.json({ id: "abc123", totals: resultTotals });
      }),
    );

    const { result } = renderHook(() => useImportFlow());
    await act(async () => {
      await result.current.uploadAndPreview(csvFile());
    });
    await act(async () => {
      await Promise.all([result.current.apply(), result.current.apply()]);
    });

    expect(applies).toBe(1);
    expect(result.current.state).toBe("applied");
    expect(result.current.resultTotals).toEqual(resultTotals);
  });

  it("records a preview failure as the error state", async () => {
    server.use(
      http.post("/api/imports", () =>
        HttpResponse.json(
          { id: "abc123", filename: "enrolments.csv", size: 22 },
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

    const { result } = renderHook(() => useImportFlow());

    await act(async () => {
      await result.current.uploadAndPreview(csvFile());
    });

    expect(result.current.state).toBe("error");
    expect(result.current.error?.code).toBe("invalid_csv");
    expect(result.current.error?.status).toBe(422);
  });

  it("keeps the previewed state when apply is refused with 409", async () => {
    mockUploadAndPreview();
    server.use(
      http.post("/api/imports/:id/apply", () =>
        HttpResponse.json(
          {
            error: {
              code: "conflict",
              message: "Another import is already running",
            },
          },
          { status: 409 },
        ),
      ),
    );

    const { result } = renderHook(() => useImportFlow());
    await act(async () => {
      await result.current.uploadAndPreview(csvFile());
    });
    await act(async () => {
      await result.current.apply();
    });

    expect(result.current.state).toBe("previewed");
    expect(result.current.error?.code).toBe("conflict");
    expect(result.current.previewTotals).toEqual(previewTotals);
  });

  it("reset returns to idle and clears everything", async () => {
    mockUploadAndPreview();
    const { result } = renderHook(() => useImportFlow());

    await act(async () => {
      await result.current.uploadAndPreview(csvFile());
    });
    act(() => {
      result.current.reset();
    });

    expect(result.current.state).toBe("idle");
    expect(result.current.importId).toBeNull();
    expect(result.current.previewTotals).toBeNull();
    expect(result.current.error).toBeNull();
  });
});
