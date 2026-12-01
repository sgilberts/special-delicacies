// Verifies that every route registered in `src/App.tsx` answers a *direct*
// request with the React SPA document, which is what a bookmark, a new tab or
// a browser refresh sends. It is the regression guard for the SPA fallback:
// the inventory is read from the router itself, so it can never drift the way
// a hand-maintained route list does.
//
// Usage (against any running build):
//   SPA_BASE_URL=https://special-delicacies.local npm run verify:spa
//   SPA_BASE_URL=http://127.0.0.1:4173 SPA_API_BASE_URL=https://api.special-delicacies.local npm run verify:spa
//
// Exits non-zero on the first class of failure that is found.

import { readFileSync } from "node:fs";
import { fileURLToPath } from "node:url";

const appTsxPath = fileURLToPath(new URL("../src/App.tsx", import.meta.url));
const baseUrl = (process.env.SPA_BASE_URL || "http://127.0.0.1:4173").replace(/\/+$/, "");
const apiBaseUrl = (process.env.SPA_API_BASE_URL || "").replace(/\/+$/, "");
const paramSample = process.env.SPA_PARAM_SAMPLE || "verify-1";

/** Index of the `>` that closes the JSX tag opened at `start`, skipping the
 *  `>` characters inside attribute expressions such as
 *  `element={<ProtectedRoute …>…</ProtectedRoute>}`. */
function tagEnd(source, start) {
  let depth = 0;
  let quote = null;
  for (let i = start; i < source.length; i += 1) {
    const ch = source[i];
    if (quote) {
      if (ch === quote && source[i - 1] !== "\\") quote = null;
      continue;
    }
    if (ch === '"' || ch === "'" || ch === "`") quote = ch;
    else if (ch === "{") depth += 1;
    else if (ch === "}") depth -= 1;
    else if (ch === ">" && depth === 0) return i;
  }
  throw new Error("Unterminated JSX tag while reading routes from App.tsx");
}

function normalise(path) {
  const joined = `/${path}`.replace(/\/{2,}/g, "/");
  return joined.length > 1 ? joined.replace(/\/+$/, "") : joined;
}

function joinPath(parent, path) {
  if (path.startsWith("/")) return normalise(path);
  return normalise(`${parent === "/" ? "" : parent}/${path}`);
}

/** Every concrete URL the router can answer, derived from `src/App.tsx`. */
export function routeInventory(source) {
  const routes = [];
  const stack = [];
  const tokenRe = /<\/Route>|<Route\b/g;
  let match;

  while ((match = tokenRe.exec(source)) !== null) {
    if (match[0] === "</Route>") {
      stack.pop();
      continue;
    }

    const end = tagEnd(source, match.index);
    const tag = source.slice(match.index, end + 1);
    const selfClosing = /\/\s*>$/.test(tag);
    const pathMatch = /\bpath\s*=\s*"([^"]*)"/.exec(tag);
    const parent = stack.length ? stack[stack.length - 1] : "/";
    const full = pathMatch ? joinPath(parent, pathMatch[1]) : parent;

    if (!pathMatch && /\bindex\b/.test(tag)) {
      routes.push(parent);
      continue;
    }
    if (!pathMatch) {
      if (!selfClosing) stack.push(parent);
      continue;
    }
    // `path="*"` is the catch-all: it is not a route a user can bookmark.
    if (pathMatch[1] === "*") continue;

    if (selfClosing) routes.push(full);
    else stack.push(full);
  }

  const concrete = routes.map((route) =>
    route.replace(/:[A-Za-z0-9_]+/g, paramSample),
  );
  return [...new Set(concrete)].sort();
}

function readIndexAssets(html) {
  const assets = new Set();
  const re = /(?:src|href)="(\/[^"]+\.(?:js|mjs|css|svg|png|jpe?g|ico|woff2?))"/g;
  let match;
  while ((match = re.exec(html)) !== null) assets.add(match[1]);
  return [...assets];
}

async function main() {
  const source = readFileSync(appTsxPath, "utf8");
  const routes = routeInventory(source);
  if (!routes.length) throw new Error("No routes were found in src/App.tsx");

  const failures = [];
  const rows = [];

  // 1. Every registered route must answer a direct request with the SPA document.
  for (const route of routes) {
    const response = await fetch(`${baseUrl}${route}`, { redirect: "manual" });
    const body = await response.text();
    const contentType = response.headers.get("content-type") || "";
    const isSpa = contentType.includes("text/html") && body.includes('id="root"');
    rows.push([route, response.status, isSpa ? "SPA document" : contentType || "no content-type"]);
    if (response.status !== 200 || !isSpa) {
      failures.push(
        `${route} → HTTP ${response.status} ${contentType || "(no content-type)"}` +
          (isSpa ? "" : "; body is not the SPA document"),
      );
    }
  }

  // 2. The document's own assets must load, and a missing asset must stay a
  //    genuine 404 — never the SPA document.
  const home = await fetch(`${baseUrl}/`);
  const homeHtml = await home.text();
  const assets = readIndexAssets(homeHtml);
  for (const asset of assets) {
    const response = await fetch(`${baseUrl}${asset}`);
    if (response.status !== 200) failures.push(`asset ${asset} → HTTP ${response.status}`);
  }
  for (const missing of ["/assets/missing-verify-404.js", "/assets/missing-verify-404.css", "/img/missing-verify-404.png"]) {
    const response = await fetch(`${baseUrl}${missing}`);
    const body = await response.text();
    if (response.status !== 404) failures.push(`missing asset ${missing} → HTTP ${response.status} (expected 404)`);
    if (body.includes('id="root"')) failures.push(`missing asset ${missing} answered with the SPA document`);
  }

  // 3. The Laravel API must stay untouched by the fallback.
  if (apiBaseUrl) {
    const health = await fetch(`${apiBaseUrl}/api/v1/health`, { headers: { Accept: "application/json" } });
    const healthType = health.headers.get("content-type") || "";
    if (health.status !== 200 || !healthType.includes("application/json")) {
      failures.push(`API health → HTTP ${health.status} ${healthType || "(no content-type)"} (expected 200 JSON)`);
    }
    const unknown = await fetch(`${apiBaseUrl}/api/v1/not-a-real-route`, { headers: { Accept: "application/json" } });
    const unknownType = unknown.headers.get("content-type") || "";
    if (unknown.status !== 404 || !unknownType.includes("application/json")) {
      failures.push(`unknown API route → HTTP ${unknown.status} ${unknownType || "(no content-type)"} (expected 404 JSON)`);
    }
  }

  const width = Math.max(...rows.map(([route]) => route.length), 5);
  for (const [route, status, detail] of rows) {
    console.log(`${route.padEnd(width)}  ${String(status).padEnd(4)} ${detail}`);
  }
  console.log(`\n${routes.length} registered routes checked against ${baseUrl}`);
  if (apiBaseUrl) console.log(`API separation checked against ${apiBaseUrl}`);

  if (failures.length) {
    console.error(`\n${failures.length} failure(s):`);
    for (const failure of failures) console.error(`  - ${failure}`);
    process.exitCode = 1;
  } else {
    console.log("All direct-URL, asset and API checks passed.");
  }
}

main().catch((error) => {
  console.error(error.message);
  process.exitCode = 1;
});
