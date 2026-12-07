import assert from "node:assert/strict";
import test from "node:test";
import { nextFocusIndex } from "../src/lib/dialogFocus.ts";

// The reservation detail dialog must keep keyboard focus on its own controls.

test("tab enters the dialog at its first control", () => {
  assert.equal(nextFocusIndex(3, -1, false), 0);
});

test("tab moves forward and wraps from the last control", () => {
  assert.equal(nextFocusIndex(3, 0, false), 1);
  assert.equal(nextFocusIndex(3, 2, false), 0);
});

test("shift+tab enters at the last control and wraps backwards", () => {
  assert.equal(nextFocusIndex(3, -1, true), 2);
  assert.equal(nextFocusIndex(3, 0, true), 2);
});

test("a dialog without controls has no tab target", () => {
  assert.equal(nextFocusIndex(0, -1, false), -1);
});
