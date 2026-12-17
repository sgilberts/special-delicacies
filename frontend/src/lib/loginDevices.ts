import api from "@/lib/api";
import customerApi from "@/lib/customerApi";

/**
 * Login devices, sessions, login history and security alerts.
 *
 * The account type selects the client and the API prefix. Every payload comes
 * from the backend: nothing here invents a device, a location or a risk level.
 */

export type SecurityAccountType = "staff" | "customer";

export type SecurityLocation = {
  available: boolean;
  city: string | null;
  region: string | null;
  country: string | null;
  country_code: string | null;
  latitude: number | null;
  longitude: number | null;
  confidence: number | null;
  label: string;
  notice: string;
};

export type DeviceSummary = {
  id: number;
  label: string;
  category: string;
  category_key: string;
  os: string;
  browser: string;
  client_type: string;
};

export type SecurityDevice = {
  id: number;
  label: string;
  custom_label: string | null;
  category: string;
  category_key: string;
  manufacturer: string | null;
  model: string | null;
  os: string;
  os_key: string;
  os_version: string | null;
  browser: string;
  browser_version: string | null;
  browser_engine: string | null;
  client_type: string;
  client_type_key: string;
  app_name: string | null;
  app_version: string | null;
  first_seen_at: string | null;
  last_seen_at: string | null;
  recognized_at: string | null;
  is_recognized: boolean;
  is_current: boolean;
  is_blocked: boolean;
  is_revoked: boolean;
  status: "active" | "revoked" | "blocked";
  risk_level: RiskLevel;
  active_sessions: number;
  location: SecurityLocation;
  last_ip: string | null;
};

export type SecuritySession = {
  id: number;
  public_id: string;
  device: DeviceSummary | null;
  auth_method: string | null;
  auth_method_label: string;
  mfa_satisfied: boolean;
  remember_me: boolean;
  passkey_used: boolean;
  authenticated_at: string | null;
  last_activity_at: string | null;
  expires_at: string | null;
  revoked_at: string | null;
  revoke_reason: string | null;
  ip: string | null;
  location: SecurityLocation;
  risk_level: RiskLevel;
  status: "active" | "revoked" | "expired";
  is_current: boolean;
};

export type SecurityLoginEvent = {
  id: number;
  result: "success" | "failure";
  failure_reason: string | null;
  failure_label: string | null;
  occurred_at: string | null;
  auth_method: string | null;
  auth_method_label: string;
  device: DeviceSummary | null;
  device_label: string;
  device_category: string | null;
  os: string;
  browser: string;
  client_type: string;
  ip: string | null;
  location: SecurityLocation;
  risk_level: RiskLevel;
  risk_signals: { key: string | null; label: string | null; detail: string | null }[];
  is_new_device: boolean;
  confirmation_status: "pending" | "confirmed" | "reported" | null;
  confirmed_at: string | null;
  session_status: "active" | "revoked" | "expired" | null;
};

export type SecurityAlert = {
  id: number;
  type: string;
  type_label: string;
  risk_level: RiskLevel;
  title: string;
  message: string | null;
  status: "open" | "acknowledged" | "reviewed";
  created_at: string | null;
  notified_at: string | null;
  notification_error: string | null;
  reviewed_at: string | null;
  review_notes: string | null;
  event_id: number | null;
  device_label: string | null;
  location: SecurityLocation | null;
};

export type RiskLevel = "low" | "medium" | "high" | "critical";

export type DeviceOverview = {
  devices: SecurityDevice[];
  summary: {
    total_devices: number;
    recognized_devices: number;
    active_sessions: number;
    blocked_devices: number;
    open_alerts: number;
    pending_confirmations: number;
    current_device_id: number | null;
    last_login_at: string | null;
  };
  geolocation: { configured: boolean; notice: string };
};

export type PaginationMeta = {
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
};

export type LoginHistoryFilters = {
  result?: "success" | "failure" | "";
  suspicious?: boolean;
  device_id?: number | null;
  from?: string;
  to?: string;
  country?: string;
};

export function securityClient(accountType: SecurityAccountType) {
  return accountType === "staff" ? api : customerApi;
}

export function securityBase(accountType: SecurityAccountType): string {
  return accountType === "staff" ? "/auth/security" : "/customer/security";
}

/** Which icon family a device should use. Never a claim about the exact model. */
export function deviceKind(categoryKey: string | null | undefined): "phone" | "tablet" | "computer" {
  if (categoryKey === "smartphone") return "phone";
  if (categoryKey === "tablet") return "tablet";
  return "computer";
}

export function riskLabel(level: RiskLevel | string | null | undefined): string {
  switch (level) {
    case "critical": return "Critical";
    case "high": return "High";
    case "medium": return "Medium";
    default: return "Low";
  }
}

export function isSuspicious(level: RiskLevel | string | null | undefined): boolean {
  return level === "medium" || level === "high" || level === "critical";
}

export function riskTone(level: RiskLevel | string | null | undefined): "danger" | "warning" | "neutral" {
  if (level === "critical" || level === "high") return "danger";
  if (level === "medium") return "warning";
  return "neutral";
}

export function deviceStatusLabel(device: Pick<SecurityDevice, "status" | "is_current">): string {
  if (device.status === "blocked") return "Blocked";
  if (device.status === "revoked") return "Recognition revoked";
  return device.is_current ? "This device" : "Active";
}

export function sessionStatusLabel(status: SecuritySession["status"]): string {
  switch (status) {
    case "revoked": return "Signed out";
    case "expired": return "Expired";
    default: return "Active";
  }
}

export function confirmationLabel(status: SecurityLoginEvent["confirmation_status"]): string {
  switch (status) {
    case "confirmed": return "Confirmed by you";
    case "reported": return "Reported as not yours";
    case "pending": return "Awaiting your confirmation";
    default: return "No confirmation requested";
  }
}

/** A short, honest location line. Never invents a city or country. */
export function locationSummary(location: SecurityLocation | null | undefined): string {
  if (!location || !location.available) return "Location unavailable";
  const parts = [location.city, location.region, location.country].filter(Boolean);
  return parts.length > 0 ? parts.join(", ") : "Location unavailable";
}

export function locationAccuracyNote(location: SecurityLocation | null | undefined): string {
  if (!location || !location.available) {
    return "We could not determine an approximate location for this connection.";
  }
  return location.notice || "Approximate location derived from the network address, not the device’s exact position.";
}

/** Query string for the paginated login history. Empty values are omitted. */
export function historyQuery(filters: LoginHistoryFilters, page = 1, perPage = 15): Record<string, string | number> {
  const query: Record<string, string | number> = { page, per_page: perPage };
  if (filters.result) query.result = filters.result;
  if (filters.suspicious) query.suspicious = 1;
  if (filters.device_id) query.device_id = filters.device_id;
  if (filters.from) query.from = filters.from;
  if (filters.to) query.to = filters.to;
  if (filters.country) query.country = filters.country;
  return query;
}

/** The device label shown in a session or event row. */
export function sessionDeviceLabel(session: Pick<SecuritySession, "device">): string {
  return session.device?.label ?? "Unknown device";
}

export function reauthenticationPayload(password: string, code: string, secondFactorRequired: boolean) {
  return {
    password,
    code: secondFactorRequired ? code.replace(/\s+/g, "") : undefined,
  };
}
