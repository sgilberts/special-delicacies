import api from "@/lib/api";
import customerApi from "@/lib/customerApi";

export type TwoFactorChallenge = {
  challenge_id: string;
  token: string;
  expires_at: string;
};

export type TwoFactorStatus = {
  enabled: boolean;
  required: boolean;
  enrolled_at: string | null;
  last_verified_at: string | null;
  recovery_codes_remaining: number;
  trusted_devices: number;
};

export type TrustedDevice = {
  id: number;
  label: string | null;
  last_used_at: string | null;
  expires_at: string;
};

export type SecurityEvent = {
  event: string;
  occurred_at: string | null;
  ip_address: string | null;
  metadata: Record<string, unknown> | null;
};

export type TwoFactorAccountType = "staff" | "customer";

export {
  errorMessage,
  formatSecurityMoment,
  isCompleteAuthenticatorCode,
  normalizeAuthenticatorCode,
  securityEventLabel,
} from "@/lib/twoFactorCode";

export function twoFactorClient(accountType: TwoFactorAccountType) {
  return accountType === "staff" ? api : customerApi;
}

export function twoFactorBase(accountType: TwoFactorAccountType): string {
  return accountType === "staff" ? "/auth/two-factor" : "/customer/security/two-factor";
}
