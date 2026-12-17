/** Pure two-factor helpers shared by the interfaces and the unit tests. */

export function normalizeAuthenticatorCode(value: string): string {
  return value.replace(/\D/g, "").slice(0, 6);
}

export function isCompleteAuthenticatorCode(value: string): boolean {
  return /^\d{6}$/.test(value);
}

const SECURITY_EVENT_LABELS: Record<string, string> = {
  two_factor_enrollment_started: "Authenticator setup started",
  two_factor_enrollment_completed: "Two-factor authentication enabled",
  two_factor_enrollment_failed: "Authenticator setup code rejected",
  two_factor_enrollment_challenge_started: "Mandatory staff enrollment started",
  two_factor_login_challenge_started: "Second-factor challenge issued",
  two_factor_login_succeeded: "Authenticator code accepted",
  two_factor_login_failed: "Verification attempt rejected",
  two_factor_recovery_code_used: "Recovery code used",
  two_factor_recovery_codes_regenerated: "Recovery codes regenerated",
  two_factor_disabled: "Two-factor authentication disabled",
  two_factor_trusted_device_added: "Trusted device added",
  two_factor_trusted_device_used: "Trusted device used to sign in",
  two_factor_trusted_device_revoked: "Trusted device removed",
  two_factor_trusted_device_login: "Signed in from a trusted device",
  two_factor_admin_recovery: "Reset by a security administrator",
};

export function securityEventLabel(event: string): string {
  return SECURITY_EVENT_LABELS[event] ?? event.replace(/_/g, " ");
}

export function formatSecurityMoment(value: string | null): string {
  if (!value) return "Not yet";
  const parsed = new Date(value);
  if (Number.isNaN(parsed.getTime())) return "Not yet";
  return parsed.toLocaleString(undefined, { dateStyle: "medium", timeStyle: "short" });
}

export function errorMessage(cause: unknown, fallback: string): string {
  const data = (cause as { response?: { data?: { message?: string; errors?: Record<string, string[]> } } })?.response?.data;
  const firstValidation = data?.errors ? Object.values(data.errors)[0]?.[0] : undefined;
  return firstValidation || data?.message || fallback;
}
