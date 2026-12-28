/**
 * State and rules of the forgotten-password journey, shared by the customer
 * and staff screens. Framework-free so it can be unit tested.
 *
 * Deadlines are absolute browser times computed from the durations the server
 * returned, so a wrong client clock does not matter and a page refresh can
 * never extend a PIN. The server still decides whether a PIN is valid.
 */
export type RecoveryAccount = "customer" | "staff";
export type RecoveryChannel = "email" | "phone";

export const PIN_LENGTH = 6;
export const MIN_PASSWORD_LENGTH = 10;

/** A PIN that was requested in this tab. The PIN itself is never stored. */
export interface PendingPin {
  channel: RecoveryChannel;
  identifier: string;
  expiresAt: number;
  resendAt: number;
}

/** The short-lived authorisation the server issues for a correct PIN. */
export interface ResetTransaction {
  challengeId: string;
  token: string;
  /** Null for an emailed link: only the server knows when it lapses. */
  expiresAt: number | null;
}

type KeyValueStore = Pick<Storage, "getItem" | "setItem" | "removeItem">;

export function recoveryPaths(account: RecoveryAccount) {
  const base = account === "staff" ? "/admin" : "/account";
  return {
    login: `${base}/login`,
    request: `${base}/password/forgot`,
    verify: `${base}/password/verify`,
    reset: `${base}/password/reset`,
  };
}

export function recoveryEndpoints(account: RecoveryAccount) {
  const base = account === "staff" ? "/auth/password" : "/customers/password";
  return {
    request: (channel: RecoveryChannel) => (channel === "email" ? `${base}/forgot` : `${base}/phone/forgot`),
    verify: `${base}/pin/verify`,
    reset: `${base}/reset`,
  };
}

export function deadlineFrom(seconds: number, now = Date.now()): number {
  return now + Math.max(0, seconds) * 1000;
}

/** Whole seconds until a deadline, rounded up so 00:00 means it has passed. */
export function secondsLeft(deadline: number, now = Date.now()): number {
  return Math.max(0, Math.ceil((deadline - now) / 1000));
}

export function formatCountdown(seconds: number): string {
  const safe = Math.max(0, Math.floor(seconds));
  return `${String(Math.floor(safe / 60)).padStart(2, "0")}:${String(safe % 60).padStart(2, "0")}`;
}

/** Digits only, so a pasted "123 456" or "123-456" still fills the PIN. */
export function pinDigits(value: string): string {
  return value.replace(/\D/g, "").slice(0, PIN_LENGTH);
}

/** Write typed or pasted digits into a PIN starting at one position. */
export function applyPinInput(pin: string, position: number, typed: string): { pin: string; focus: number } {
  const digits = pinDigits(typed);
  if (!digits) return { pin, focus: position };
  // A complete PIN replaces everything, wherever it was pasted.
  const start = digits.length === PIN_LENGTH ? 0 : Math.min(position, pin.length);
  const next = (pin.slice(0, start) + digits + pin.slice(start + digits.length)).slice(0, PIN_LENGTH);
  return { pin: next, focus: Math.min(start + digits.length, PIN_LENGTH - 1) };
}

export function passwordProblem(password: string, confirmation: string): string {
  if (password.length < MIN_PASSWORD_LENGTH) return `Use at least ${MIN_PASSWORD_LENGTH} characters.`;
  if (password !== confirmation) return "The two passwords do not match.";
  return "";
}

const key = (account: RecoveryAccount, part: "pin" | "reset") => `special_delicacies_recovery_${account}_${part}`;

function read<T>(store: KeyValueStore, name: string): T | null {
  try {
    return JSON.parse(store.getItem(name) ?? "null") as T | null;
  } catch {
    store.removeItem(name);
    return null;
  }
}

export function loadPendingPin(store: KeyValueStore, account: RecoveryAccount): PendingPin | null {
  return read<PendingPin>(store, key(account, "pin"));
}

export function savePendingPin(store: KeyValueStore, account: RecoveryAccount, pending: PendingPin): void {
  store.setItem(key(account, "pin"), JSON.stringify(pending));
}

/** The transaction for this tab, or null once it has lapsed. */
export function loadResetTransaction(store: KeyValueStore, account: RecoveryAccount, now = Date.now()): ResetTransaction | null {
  const transaction = read<ResetTransaction>(store, key(account, "reset"));
  if (transaction?.expiresAt != null && transaction.expiresAt <= now) {
    store.removeItem(key(account, "reset"));
    return null;
  }
  return transaction;
}

export function saveResetTransaction(store: KeyValueStore, account: RecoveryAccount, transaction: ResetTransaction): void {
  store.setItem(key(account, "reset"), JSON.stringify(transaction));
  store.removeItem(key(account, "pin"));
}

export function clearRecovery(store: KeyValueStore, account: RecoveryAccount): void {
  store.removeItem(key(account, "pin"));
  store.removeItem(key(account, "reset"));
}

export interface RecoveryFailure {
  message: string;
  /** Seconds until another PIN may be requested, when the server said so. */
  resendIn: number | null;
}

export function recoveryFailure(cause: unknown, fallback: string): RecoveryFailure {
  const response = (cause as {
    response?: { status?: number; data?: { message?: string; errors?: Record<string, string[]>; data?: { resend_in?: number } } };
  })?.response;
  const resendIn = response?.data?.data?.resend_in ?? null;
  if (response?.status === 429 && resendIn === null) {
    return { message: "Too many attempts. Please wait a minute before trying again.", resendIn };
  }
  const first = Object.values(response?.data?.errors ?? {})[0]?.[0];
  return { message: first || response?.data?.message || fallback, resendIn };
}
