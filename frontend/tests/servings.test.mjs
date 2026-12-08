import assert from "node:assert/strict";
import test from "node:test";
import { SERVING_MAX, SERVING_MIN, canStepServings, clampServings, stepServings } from "../src/lib/servings.ts";

// The bounds mirror CulinaryIntelligenceService::MAX_SERVINGS on the backend.
test("serving counts are clamped to the range the backend accepts", () => {
  assert.equal(SERVING_MIN, 1);
  assert.equal(SERVING_MAX, 60);

  assert.equal(clampServings(0), 1);
  assert.equal(clampServings(-10), 1);
  assert.equal(clampServings(61), 60);
  assert.equal(clampServings(500), 60);
  assert.equal(clampServings(Number.NaN), 1);
});

test("serving counts are whole numbers", () => {
  assert.equal(clampServings(6.4), 6);
  assert.equal(clampServings(6.6), 7);
});

test("stepping up and down stays inside the range", () => {
  assert.equal(stepServings(6, 6), 12);
  assert.equal(stepServings(12, -6), 6);
  assert.equal(stepServings(1, -1), 1);
  assert.equal(stepServings(60, 1), 60);
});

test("the stepper is disabled only at the bounds", () => {
  assert.equal(canStepServings(1, -1), false);
  assert.equal(canStepServings(1, 1), true);
  assert.equal(canStepServings(60, 1), false);
  assert.equal(canStepServings(60, -1), true);
  assert.equal(canStepServings(6, 6), true);
});
