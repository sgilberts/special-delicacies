import assert from "node:assert/strict";
import test from "node:test";
import { preferencesChanged, preferencesFrom } from "../src/lib/marketingPreferences.ts";
import { needsPhoneChangeReason, profileSaveFailure } from "../src/lib/profileErrors.ts";

test("checkboxes come from the consent the API reports per channel", () => {
  // The old page read `email_opt_in`, which the API never returned, so a saved
  // choice always rendered as unchecked after first showing as checked.
  assert.deepEqual(preferencesFrom({ email: { consented: true } }), { email: true });
  assert.deepEqual(preferencesFrom({ email: { consented: false }, sms: { consented: true } }), { email: false, sms: true });
});

test("a channel the restaurant does not offer is never submitted", () => {
  assert.equal("sms" in preferencesFrom({ email: { consented: false } }), false);
  assert.deepEqual(preferencesFrom(undefined), {});
});

test("re-reading the same consent does not disturb a selection", () => {
  const saved = preferencesFrom({ email: { consented: false } });
  const selected = { ...saved, email: true };
  assert.equal(preferencesChanged(saved, selected), true);
  assert.equal(preferencesChanged(preferencesFrom({ email: { consented: true } }), selected), false);
});

test("only the verified-number refusal opens the dialog", () => {
  const taken = { response: { data: { code: "phone_already_verified", message: "Taken.", errors: { phone: ["Taken."] } } } };
  const ordinary = { response: { data: { message: "Invalid.", errors: { phone: ["The phone has already been taken."] } } } };
  assert.equal(profileSaveFailure(taken, "x").phoneTaken, true);
  assert.deepEqual(profileSaveFailure(ordinary, "x"), { phoneTaken: false, message: "The phone has already been taken." });
  assert.equal(profileSaveFailure(new Error("offline"), "Not saved.").message, "Not saved.");
});

test("staff are asked for a reason only when the API says the number is verified", () => {
  const refusal = (code) => ({ response: { data: { code, message: "Refused", errors: { phone: ["Refused"] } } } });
  assert.equal(needsPhoneChangeReason(refusal("phone_override_reason_required")), true);
  for (const code of ["phone_override_forbidden", "phone_already_verified", undefined]) {
    assert.equal(needsPhoneChangeReason(refusal(code)), false);
  }
  assert.equal(needsPhoneChangeReason(new Error("Network Error")), false);
});
