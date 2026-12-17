import type {
  DeviceSummary,
  PaginationMeta,
  SecurityAlert,
  SecurityDevice,
  SecurityLoginEvent,
  SecuritySession,
} from "@/lib/loginDevices";

/**
 * Shared types and helpers for the administrative security workspace.
 *
 * Every record the backend returns for an administrator carries an `account`
 * reference. Nothing here widens what the API already permits: the panels only
 * render the fields the endpoint sent, and a masked IP stays masked.
 */

export type SecurityAccountRef = {
  type: "customer" | "staff";
  id: number;
  name: string;
  email: string;
} | null;

export type AdminLoginEvent = SecurityLoginEvent & { account: SecurityAccountRef };
export type AdminSession = SecuritySession & { account: SecurityAccountRef };
export type AdminDevice = SecurityDevice & { account: SecurityAccountRef };
export type AdminAlert = SecurityAlert & {
  account: SecurityAccountRef;
  event_occurred_at: string | null;
  risk_reasons: string[];
};

export type AdminBlockedDevice = {
  id: number;
  account: SecurityAccountRef;
  device: DeviceSummary | null;
  reason: string | null;
  blocked_by_type: string | null;
  blocked_at: string | null;
  unblocked_at: string | null;
  unblock_reason: string | null;
  active: boolean;
};

export type AdminSecurityEnvelope<T> = {
  success: boolean;
  data: T;
  meta?: PaginationMeta;
};

export function accountLabel(account: SecurityAccountRef): string {
  if (!account) return "Unknown account";
  return account.name || account.email || `Account #${account.id}`;
}

export function accountKindLabel(account: SecurityAccountRef): string {
  if (!account) return "—";
  return account.type === "staff" ? "Staff" : "Customer";
}

/** A safe, human message for an administrative security request failure. */
export function securityErrorMessage(cause: unknown, fallback: string): string {
  const response = (cause as { response?: { status?: number; data?: { message?: string } } })?.response;
  if (response?.status === 403) {
    return "Your role does not have permission to view this security data.";
  }
  if (response?.status === 401) {
    return "Your session has ended. Sign in again to continue.";
  }
  return response?.data?.message || fallback;
}

/** Honest wording for the IP column: masked unless the role holds the permission. */
export function ipNotice(canViewSensitive: boolean): string {
  return canViewSensitive
    ? "Full network addresses are visible because your role holds the sensitive-IP permission."
    : "Network addresses are masked. Raw addresses require the sensitive security permission.";
}

export function riskClassName(level: string | null | undefined): string {
  if (level === "critical" || level === "high") return "sd-status sd-status--cancelled";
  if (level === "medium") return "sd-status sd-status--pending";
  return "sd-status sd-status--completed";
}
