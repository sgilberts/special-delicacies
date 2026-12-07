export interface CustomerProfileRecord {
  id: number;
  name: string;
  email: string | null;
  phone: string;
  email_verified_at?: string | null;
  phone_verified_at?: string | null;
  profile_photo_url?: string | null;
  loyalty_points?: number;
  reference?: string;
}

export const CUSTOMER_TOKEN_KEY = "special_delicacies_customer_token";
export const CUSTOMER_KEY = "special_delicacies_customer";

/** The stored profile is only a cache; the API remains authoritative. */
export function readStoredCustomer(): CustomerProfileRecord | null {
  if (typeof window === "undefined") return null;
  for (const store of [sessionStorage, localStorage]) {
    const raw = store.getItem(CUSTOMER_KEY);
    if (!raw) continue;
    try {
      return JSON.parse(raw) as CustomerProfileRecord;
    } catch {
      store.removeItem(CUSTOMER_KEY);
    }
  }
  return null;
}

export function storeCustomer(customer: CustomerProfileRecord): void {
  if (typeof window === "undefined") return;
  const serialized = JSON.stringify(customer);
  if (sessionStorage.getItem(CUSTOMER_TOKEN_KEY)) sessionStorage.setItem(CUSTOMER_KEY, serialized);
  if (localStorage.getItem(CUSTOMER_TOKEN_KEY)) localStorage.setItem(CUSTOMER_KEY, serialized);
}

export function patchStoredCustomer(patch: Partial<CustomerProfileRecord>): void {
  const current = readStoredCustomer();
  if (!current) return;
  storeCustomer({ ...current, ...patch });
}

/** Store a rotated token in the same storage that held the previous one. */
export function storeCustomerToken(token: string): void {
  if (typeof window === "undefined") return;
  if (sessionStorage.getItem(CUSTOMER_TOKEN_KEY)) sessionStorage.setItem(CUSTOMER_TOKEN_KEY, token);
  else localStorage.setItem(CUSTOMER_TOKEN_KEY, token);
}

export function customerToken(): string | null {
  if (typeof window === "undefined") return null;
  return sessionStorage.getItem(CUSTOMER_TOKEN_KEY) || localStorage.getItem(CUSTOMER_TOKEN_KEY);
}

/** Tell every mounted avatar/header to re-read the profile. */
export function notifyCustomerProfileUpdated(): void {
  if (typeof window === "undefined") return;
  window.dispatchEvent(new CustomEvent("sd:customer-profile-updated"));
}
