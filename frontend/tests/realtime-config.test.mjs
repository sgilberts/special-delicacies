import assert from "node:assert/strict";
import test from "node:test";
import { resolveApiOrigin, resolveRealtimeConfig } from "../src/lib/realtimeConfig.ts";

// These cases mirror what lib/echo.ts reads from import.meta.env, so the
// bootstrap decision (disabled vs configured) is covered without a browser.

test("no broadcaster key disables realtime instead of throwing", () => {
  const config = resolveRealtimeConfig({ broadcaster: "reverb", currentHost: "localhost" });

  assert.equal(config.disabled, true);
  assert.equal(config.broadcaster, "reverb");
  assert.equal(config.key, "");
});

test("an unset broadcaster defaults to reverb and stays disabled without a key", () => {
  const config = resolveRealtimeConfig({ currentHost: "localhost" });

  assert.equal(config.broadcaster, "reverb");
  assert.equal(config.disabled, true);
});

test("broadcaster none or null disables realtime even with a key", () => {
  for (const broadcaster of ["none", "null", "NONE"]) {
    const config = resolveRealtimeConfig({ broadcaster, reverbKey: "reverb-key" });

    assert.equal(config.disabled, true, `${broadcaster} should disable realtime`);
  }
});

test("a configured reverb key enables realtime", () => {
  const config = resolveRealtimeConfig({
    broadcaster: "reverb",
    reverbKey: "reverb-key",
    apiBaseUrl: "https://api.example.test/api/v1",
  });

  assert.equal(config.disabled, false);
  assert.equal(config.broadcaster, "reverb");
  assert.equal(config.key, "reverb-key");
});

test("pusher prefers its own key and falls back to the reverb key", () => {
  const withPusherKey = resolveRealtimeConfig({
    broadcaster: "pusher",
    pusherKey: "pusher-key",
    reverbKey: "reverb-key",
  });
  const withFallback = resolveRealtimeConfig({
    broadcaster: "pusher",
    reverbKey: "reverb-key",
  });

  assert.equal(withPusherKey.broadcaster, "pusher");
  assert.equal(withPusherKey.key, "pusher-key");
  assert.equal(withFallback.key, "reverb-key");
  assert.equal(withFallback.disabled, false);
});

test("an absolute API base yields an absolute private-channel auth endpoint", () => {
  const config = resolveRealtimeConfig({
    reverbKey: "reverb-key",
    apiBaseUrl: "https://api.example.test/api/v1",
  });

  assert.equal(config.authEndpoint, "https://api.example.test/api/v1/broadcasting/auth");
});

test("a relative or absent API base keeps the auth endpoint same-origin", () => {
  for (const apiBaseUrl of ["/api/v1", "/api/v1/", "", null, undefined]) {
    const config = resolveRealtimeConfig({ reverbKey: "reverb-key", apiBaseUrl });

    assert.equal(config.authEndpoint, "/api/v1/broadcasting/auth");
  }
});

test("trailing slashes and an existing /api/v1 suffix never duplicate the path", () => {
  const bases = [
    "https://api.example.test",
    "https://api.example.test/",
    "https://api.example.test/api/v1",
    "https://api.example.test/api/v1/",
  ];

  for (const apiBaseUrl of bases) {
    const config = resolveRealtimeConfig({ reverbKey: "reverb-key", apiBaseUrl });

    assert.equal(config.authEndpoint, "https://api.example.test/api/v1/broadcasting/auth");
    assert.equal(config.authEndpoint.match(/api\/v1/g).length, 1);
  }
});

test("the socket host comes from an explicit override, then the API base, then the page host", () => {
  const explicit = resolveRealtimeConfig({
    reverbKey: "reverb-key",
    reverbHost: "ws.example.test",
    apiBaseUrl: "https://api.example.test/api/v1",
  });
  const fromApiBase = resolveRealtimeConfig({
    reverbKey: "reverb-key",
    apiBaseUrl: "https://api.example.test/api/v1",
  });
  const fromPage = resolveRealtimeConfig({
    reverbKey: "reverb-key",
    apiBaseUrl: "/api/v1",
    currentHost: "localhost",
  });

  assert.equal(explicit.wsHost, "ws.example.test");
  assert.equal(fromApiBase.wsHost, "api.example.test");
  assert.equal(fromPage.wsHost, "localhost");
});

test("a relative API base has no origin to strip", () => {
  assert.equal(resolveApiOrigin("/api/v1"), "");
  assert.equal(resolveApiOrigin(undefined), "");
  assert.equal(resolveApiOrigin("https://api.example.test/api/v1/"), "https://api.example.test");
});
