import assert from "node:assert/strict";
import test from "node:test";
import {
  errorMessage,
  formatSecurityMoment,
  isCompleteAuthenticatorCode,
  normalizeAuthenticatorCode,
  securityEventLabel,
} from "../src/lib/twoFactorCode.ts";

test("authenticator codes keep only six digits", () => {
  assert.equal(normalizeAuthenticatorCode("12 34-56"), "123456");
  assert.equal(normalizeAuthenticatorCode("1234567"), "123456");
  assert.equal(normalizeAuthenticatorCode("abc"), "");
});

test("only a complete six-digit code is submittable", () => {
  assert.equal(isCompleteAuthenticatorCode("123456"), true);
  assert.equal(isCompleteAuthenticatorCode("12345"), false);
  assert.equal(isCompleteAuthenticatorCode("12345a"), false);
});

test("security events get readable labels without leaking raw names", () => {
  assert.equal(securityEventLabel("two_factor_login_succeeded"), "Authenticator code accepted");
  assert.equal(securityEventLabel("some_new_event"), "some new event");
});

test("moments render a fallback for empty values", () => {
  assert.equal(formatSecurityMoment(null), "Not yet");
  assert.equal(formatSecurityMoment("not-a-date"), "Not yet");
  assert.notEqual(formatSecurityMoment("2026-12-17T02:09:00+00:00"), "Not yet");
});

test("validation messages surface the first field error", () => {
  assert.equal(
    errorMessage({ response: { data: { errors: { code: ["That code is not valid."] } } } }, "fallback"),
    "That code is not valid.",
  );
  assert.equal(errorMessage(new Error("boom"), "fallback"), "fallback");
});
