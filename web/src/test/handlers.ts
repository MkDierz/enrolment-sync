import type { RequestHandler } from "msw";

/**
 * Default MSW handlers shared by tests. Individual tests override
 * endpoints with server.use(...) for the scenario they need.
 */
export const handlers: RequestHandler[] = [];
