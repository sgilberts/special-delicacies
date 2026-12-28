import assert from "node:assert/strict";
import test from "node:test";
import {
  applyPinInput, clearRecovery, deadlineFrom, formatCountdown, loadPendingPin, loadResetTransaction, passwordProblem,
  pinDigits, recoveryEndpoints, recoveryFailure, recoveryPaths, savePendingPin, saveResetTransaction, secondsLeft,
} from "../src/lib/passwordRecovery.ts";

function memoryStore() {
  const values = new Map();
  return {
    values,
    getItem: (name) => values.get(name) ?? null,
    setItem: (name, value) => values.set(name, value),
    removeItem: (name) => values.delete(name),
  };
}

test("the countdown follows the duration the server issued", () => {
  const issuedAt = 1_000_000;
  const deadline = deadlineFrom(299, issuedAt);
  assert.equal(formatCountdown(secondsLeft(deadline, issuedAt)), "04:59");
  assert.equal(formatCountdown(secondsLeft(deadline, issuedAt + 298_500)), "00:01");
  assert.equal(secondsLeft(deadline, issuedAt + 299_000), 0);
  assert.equal(secondsLeft(deadline, issuedAt + 900_000), 0);
});

test("a refresh restores the same deadline and never extends it", () => {
  const store = memoryStore();
  const pending = { channel: "email", identifier: "ama@example.test", expiresAt: 500_000, resendAt: 60_000 };
  savePendingPin(store, "customer", pending);
  assert.deepEqual(loadPendingPin(store, "customer"), pending);
  assert.equal(secondsLeft(loadPendingPin(store, "customer").expiresAt, 400_000), 100);
  assert.equal(loadPendingPin(store, "staff"), null);
});

test("a resent PIN restarts the countdown from its own expiry", () => {
  const store = memoryStore();
  savePendingPin(store, "customer", { channel: "email", identifier: "a@b.co", expiresAt: deadlineFrom(300, 0), resendAt: 0 });
  savePendingPin(store, "customer", { channel: "email", identifier: "a@b.co", expiresAt: deadlineFrom(300, 200_000), resendAt: 0 });
  assert.equal(secondsLeft(loadPendingPin(store, "customer").expiresAt, 200_000), 300);
});

test("a verified PIN replaces the pending one, and lapses on time", () => {
  const store = memoryStore();
  savePendingPin(store, "staff", { channel: "email", identifier: "a@b.co", expiresAt: 1, resendAt: 1 });
  saveResetTransaction(store, "staff", { challengeId: "c", token: "t", expiresAt: 600_000 });
  assert.equal(loadPendingPin(store, "staff"), null);
  assert.equal(loadResetTransaction(store, "staff", 599_999).token, "t");
  assert.equal(loadResetTransaction(store, "staff", 600_000), null);
  assert.equal(store.values.size, 0);
});

test("finishing or starting again leaves nothing behind", () => {
  const store = memoryStore();
  saveResetTransaction(store, "customer", { challengeId: "c", token: "t", expiresAt: null });
  clearRecovery(store, "customer");
  assert.equal(store.values.size, 0);
});

test("typing advances, pasting fills every box, and letters are ignored", () => {
  assert.deepEqual(applyPinInput("", 0, "4"), { pin: "4", focus: 1 });
  assert.deepEqual(applyPinInput("12345", 5, "6"), { pin: "123456", focus: 5 });
  assert.deepEqual(applyPinInput("12", 2, "123 456"), { pin: "123456", focus: 5 });
  assert.deepEqual(applyPinInput("123456", 2, "9"), { pin: "129456", focus: 3 });
  assert.deepEqual(applyPinInput("1", 1, "x"), { pin: "1", focus: 1 });
  assert.equal(pinDigits("12-34 5678"), "123456");
});

test("password problems are named before anything is sent", () => {
  assert.match(passwordProblem("short", "short"), /10 characters/);
  assert.match(passwordProblem("long-enough-1", "long-enough-2"), /do not match/);
  assert.equal(passwordProblem("long-enough-1", "long-enough-1"), "");
});

test("customer and staff recovery never share an address or endpoint", () => {
  const customer = [...Object.values(recoveryPaths("customer")), recoveryEndpoints("customer").verify, recoveryEndpoints("customer").reset];
  const staff = [...Object.values(recoveryPaths("staff")), recoveryEndpoints("staff").verify, recoveryEndpoints("staff").reset];
  assert.equal(customer.filter((path) => staff.includes(path)).length, 0);
});

test("a cooldown carries its wait, and a rate limit is explained", () => {
  const cooldown = recoveryFailure({ response: { status: 429, data: { message: "Not sent.", data: { resend_in: 42 } } } }, "x");
  assert.deepEqual(cooldown, { message: "Not sent.", resendIn: 42 });
  assert.match(recoveryFailure({ response: { status: 429, data: { message: "Too Many Attempts." } } }, "x").message, /wait a minute/);
  assert.equal(recoveryFailure(new Error("offline"), "Try again.").message, "Try again.");
});
