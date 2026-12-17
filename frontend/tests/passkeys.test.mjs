import assert from "node:assert/strict";
import test from "node:test";
import {
  buildPasskeyReauthentication,
  passkeyFieldErrors,
} from "../src/lib/passkeyReauthentication.ts";

test("a customer rename needs the current password", () => {
  const { errors, payload } = buildPasskeyReauthentication({ password: "" }, false);

  assert.equal(payload, null);
  assert.equal(errors.password, "Enter your current password.");
  assert.equal(errors.code, undefined);
});

test("a customer rename sends the password and no second factor", () => {
  const { errors, payload } = buildPasskeyReauthentication({ password: "correct-horse-2026", code: "123456" }, false);

  assert.deepEqual(errors, {});
  assert.deepEqual(payload, { password: "correct-horse-2026", code: undefined });
});

test("a staff rename needs the six-digit authenticator code", () => {
  const { errors, payload } = buildPasskeyReauthentication({ password: "correct-horse-2026", code: "12 34" }, true);

  assert.equal(payload, null);
  assert.equal(errors.code, "Enter the 6-digit code from your authenticator app.");
});

test("a staff rename sends the normalised password and code", () => {
  const { errors, payload } = buildPasskeyReauthentication({ password: "correct-horse-2026", code: "12 34-56" }, true);

  assert.deepEqual(errors, {});
  assert.deepEqual(payload, { password: "correct-horse-2026", code: "123456" });
});

test("both missing fields are reported at once", () => {
  const { errors } = buildPasskeyReauthentication({ password: "", code: "" }, true);

  assert.ok(errors.password);
  assert.ok(errors.code);
});

test("a rejected request is mapped back onto its field", () => {
  const fields = passkeyFieldErrors({
    response: { data: { errors: { password: ["The password you entered is incorrect."] } } },
  });
  assert.equal(fields.password, "The password you entered is incorrect.");
  assert.equal(fields.code, undefined);

  const codeFields = passkeyFieldErrors({
    response: { data: { errors: { code: ["That authenticator or recovery code is not valid."] } } },
  });
  assert.equal(codeFields.code, "That authenticator or recovery code is not valid.");

  assert.deepEqual(passkeyFieldErrors(new Error("network")), { password: undefined, code: undefined });
});
