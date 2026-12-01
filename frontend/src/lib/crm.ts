/**
 * Phase 20 — shared CRM/loyalty/marketing rules for the interface.
 *
 * Frontend visibility only: the backend middleware and services are the
 * enforcement point for every one of these capabilities.
 */
import { hasAnyPermission } from "@/lib/permissionAccess";

export const CRM_PERMISSIONS = {
  view: "crm.view",
  history: "crm.view_customer_history",
  categories: "crm.manage_categories",
  notes: "crm.manage_notes",
  segments: "crm.manage_segments",
  feedbackView: "crm.view_feedback",
  feedbackModerate: "crm.moderate_feedback",
  loyaltyView: "loyalty.view",
  loyaltyManage: "loyalty.manage_program",
  loyaltyLedger: "loyalty.view_ledger",
  loyaltyRewards: "loyalty.manage_rewards",
  marketingView: "marketing.view",
  vouchers: "marketing.manage_vouchers",
  campaigns: "marketing.manage_campaigns",
  consent: "marketing.manage_consent",
  campaignSend: "marketing.send_campaigns",
} as const;

export function can(
  permissions: readonly string[] | null | undefined,
  roles: readonly string[] | null | undefined,
  permission: string,
): boolean {
  return hasAnyPermission(permissions, [permission], roles);
}

export const CATEGORY_TONES: Record<string, string> = {
  individual: "border-[var(--color-border)] text-[var(--color-text-secondary)]",
  corporate: "border-sky-300 text-sky-700 dark:text-sky-300",
  school: "border-emerald-300 text-emerald-700 dark:text-emerald-300",
  event: "border-amber-300 text-amber-700 dark:text-amber-300",
  vip: "border-[var(--brand-copper)] text-[var(--brand-copper)]",
};

export function categoryTone(slug: string): string {
  return CATEGORY_TONES[slug] ?? "border-[var(--color-border)] text-[var(--color-text-secondary)]";
}

export function formatCrmDate(value: string | null | undefined): string {
  if (!value) return "—";
  const parsed = new Date(value);
  if (Number.isNaN(parsed.getTime())) return "—";
  return new Intl.DateTimeFormat("en-GB", { day: "2-digit", month: "short", year: "numeric", timeZone: "Africa/Accra" }).format(parsed);
}

export function formatCrmDateTime(value: string | null | undefined): string {
  if (!value) return "—";
  const parsed = new Date(value);
  if (Number.isNaN(parsed.getTime())) return "—";
  return new Intl.DateTimeFormat("en-GB", {
    day: "2-digit", month: "short", year: "numeric", hour: "2-digit", minute: "2-digit", timeZone: "Africa/Accra",
  }).format(parsed);
}

/** Points are integers; never render a fractional or negative-looking balance. */
export function formatPoints(points: number | null | undefined): string {
  if (points === null || points === undefined) return "—";
  return `${new Intl.NumberFormat("en-GB").format(points)} pts`;
}

export function formatMoney(currency: string | null, amount: string | number | null): string {
  if (amount === null || amount === undefined) return "—";
  const numeric = typeof amount === "number" ? amount : Number(amount);
  if (Number.isNaN(numeric)) return "—";
  return `${currency ?? "GHS"} ${numeric.toFixed(2)}`;
}

export const ENTRY_TYPE_LABELS: Record<string, string> = {
  earn: "Points earned",
  reverse: "Points reversed",
  adjust: "Manual adjustment",
  redeem: "Points redeemed",
  expire: "Points expired",
};

export const FEEDBACK_STATUS_LABELS: Record<string, string> = {
  pending: "Pending review",
  approved: "Approved internally",
  rejected: "Rejected",
  hidden: "Hidden",
};

export const CAMPAIGN_STATUS_LABELS: Record<string, string> = {
  draft: "Draft",
  awaiting_approval: "Awaiting approval",
  approved: "Approved — sending disabled",
  sending: "Sending",
  sent: "Sent",
  cancelled: "Cancelled",
};

export const RECIPIENT_STATUS_LABELS: Record<string, string> = {
  queued: "Queued",
  sent: "Handed to provider",
  failed: "Failed",
  skipped_no_consent: "Skipped — no consent",
  skipped_invalid_channel: "Skipped — unverified channel",
};
