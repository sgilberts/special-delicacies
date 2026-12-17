/**
 * Pure helpers for the passkey re-authentication form.
 *
 * Renaming, removing and "remove all" all prove the account password and, when
 * the account has a second factor, the current authenticator code. The server
 * verifies both (App\Services\WebAuthn\PasskeyService::reauthenticate); these
 * helpers mirror the same field rules so the form can answer before the request
 * and place a server rejection on the field that caused it.
 */

import { isCompleteAuthenticatorCode, normalizeAuthenticatorCode } from "./twoFactorCode.ts";

export type PasskeyReauthenticationErrors = {
  password?: string;
  code?: string;
};

export type PasskeyReauthenticationPayload = {
  password: string;
  code?: string;
};

export function buildPasskeyReauthentication(
  input: { password: string; code?: string },
  secondFactorRequired: boolean,
): { errors: PasskeyReauthenticationErrors; payload: PasskeyReauthenticationPayload | null } {
  const password = input.password ?? "";
  const code = normalizeAuthenticatorCode(input.code ?? "");
  const errors: PasskeyReauthenticationErrors = {};

  if (password === "") {
    errors.password = "Enter your current password.";
  }
  if (secondFactorRequired && !isCompleteAuthenticatorCode(code)) {
    errors.code = "Enter the 6-digit code from your authenticator app.";
  }

  if (Object.keys(errors).length > 0) {
    return { errors, payload: null };
  }

  return { errors, payload: { password, code: secondFactorRequired ? code : undefined } };
}

/** Map a rejected request onto the field that produced it, when it names one. */
export function passkeyFieldErrors(cause: unknown): PasskeyReauthenticationErrors {
  const errors = (cause as { response?: { data?: { errors?: Record<string, string[]> } } })
    ?.response?.data?.errors;

  return {
    password: errors?.password?.[0],
    code: errors?.code?.[0] ?? errors?.recovery_code?.[0],
  };
}
