import assert from "node:assert/strict";
import fs from "node:fs";
import path from "node:path";
import test from "node:test";
import { fileURLToPath } from "node:url";

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), "..");
const appSource = fs.readFileSync(path.join(root, "src/App.tsx"), "utf8");
const manifest = JSON.parse(fs.readFileSync(path.join(root, "spa-routes.json"), "utf8"));
const postbuildSource = fs.readFileSync(path.join(root, "scripts/postbuild.js"), "utf8");

// Match the parent route exactly: `path="/admin"` is also a prefix of
// `path="/admin/login"`, which sits outside the portal block.
const adminParent = appSource.match(/path="\/admin"\s+element=/);
const ADMIN_BLOCK_START = adminParent ? adminParent.index : -1;
const ADMIN_BLOCK_END = appSource.indexOf("{/* Public Table QR Landing Route */}");

assert.ok(ADMIN_BLOCK_START > -1 && ADMIN_BLOCK_END > ADMIN_BLOCK_START, "the /admin route block must exist in App.tsx");

const adminBlock = appSource.slice(ADMIN_BLOCK_START, ADMIN_BLOCK_END);
const outsideAdminBlock = appSource.slice(0, ADMIN_BLOCK_START) + appSource.slice(ADMIN_BLOCK_END);

function pathsIn(source) {
  return [...source.matchAll(/path="([^"]+)"/g)].map((match) => match[1]);
}

const adminRoutes = pathsIn(adminBlock)
  .filter((route) => route !== "*")
  .map((route) => (route === "/admin" ? "admin" : `admin/${route}`));

const otherRoutes = pathsIn(outsideAdminBlock)
  .filter((route) => route !== "*")
  .map((route) => route.replace(/^\//, ""));

const registeredStaticRoutes = [...otherRoutes, ...adminRoutes]
  .filter((route) => route !== "" && !route.includes(":"))
  .sort();

const registeredDynamicRoutes = [...otherRoutes, ...adminRoutes]
  .filter((route) => route.includes(":"))
  .sort();

test("every parameter-free route in App.tsx has a static-host fallback", () => {
  assert.deepEqual([...manifest.static].sort(), registeredStaticRoutes);
});

test("every parameterised route is documented as rewrite-dependent", () => {
  assert.deepEqual([...manifest.dynamic].sort(), registeredDynamicRoutes);
});

test("the administrative portal routes are all covered", () => {
  for (const route of [
    "admin/reservations",
    "admin/venues",
    "admin/customers",
    "admin/refunds",
    "admin/credit-notes",
    "admin/credit-reversals",
    "admin/chat/settings",
  ]) {
    assert.ok(manifest.static.includes(route), `${route} must be present in spa-routes.json`);
  }
});

test("postbuild generates fallbacks from the manifest instead of a hardcoded list", () => {
  assert.match(postbuildSource, /spa-routes\.json/);
  assert.doesNotMatch(postbuildSource, /'admin\/categories'/, "the stale hardcoded route list must not return");
});

test("the Apache fallback never answers API requests with the SPA shell", () => {
  assert.match(postbuildSource, /\^api\(\/\|\$\)/, "api requests must bypass the SPA fallback");
});

test("unknown paths render the not-found page instead of redirecting to the homepage", () => {
  assert.doesNotMatch(appSource, /Navigate to="\/" replace/);
  assert.match(appSource, /const NotFoundPage = lazy\(\(\) => import\("@\/pages\/public\/NotFoundPage"\)\)/);
  // One wildcard inside the admin shell, one for the rest of the site.
  assert.equal([...appSource.matchAll(/path="\*"/g)].length, 2);
});

test("every lazily imported page component exists on disk", () => {
  const imports = [...appSource.matchAll(/import\("@\/(pages\/[^"]+)"\)/g)].map((match) => match[1]);

  assert.ok(imports.length > 30, "App.tsx should lazy-load every page");
  for (const page of imports) {
    const file = path.join(root, "src", `${page}.tsx`);
    assert.ok(fs.existsSync(file), `route component is missing: src/${page}.tsx`);
  }
});

test("no route points at the removed wildcard redirect helper", () => {
  assert.doesNotMatch(appSource, /\bNavigate\b/, "Navigate is no longer needed once 404 handling is explicit");
});
