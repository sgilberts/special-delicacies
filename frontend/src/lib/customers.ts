import type { CustomerDetail, CustomerFormValues } from "@/types/customers";

export interface CustomerCapabilities {
  canView: boolean;
  canCreate: boolean;
  canUpdate: boolean;
  canArchive: boolean;
  canRestore: boolean;
  canViewFinancials: boolean;
}

export function shouldLoadFinancials(capabilities: CustomerCapabilities, ready: boolean): boolean {
  return ready && capabilities.canViewFinancials;
}

export function emptyCustomerForm(): CustomerFormValues {
  return { name: "", email: "", phone: "" };
}

export function customerFormFrom(customer: {
  name: string;
  email: string | null;
  phone: string;
}): CustomerFormValues {
  return {
    name: customer.name ?? "",
    email: customer.email ?? "",
    phone: customer.phone ?? "",
  };
}

export function validateCustomerForm(
  form: CustomerFormValues,
): Partial<Record<keyof CustomerFormValues, string>> {
  const errors: Partial<Record<keyof CustomerFormValues, string>> = {};
  if (!form.name.trim()) errors.name = "Full name is required.";
  if (form.email.trim() && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(form.email.trim())) {
    errors.email = "Enter a valid email address.";
  }
  if (!form.phone.trim()) errors.phone = "Telephone number is required.";
  return errors;
}

export function customerFormPayload(form: CustomerFormValues) {
  return {
    name: form.name.trim(),
    email: form.email.trim() || null,
    phone: form.phone.trim(),
  };
}

export function customerFieldErrors(data?: {
  errors?: Record<string, string[]>;
}): Partial<Record<keyof CustomerFormValues, string>> {
  const result: Partial<Record<keyof CustomerFormValues, string>> = {};
  const errs = data?.errors ?? {};
  if (errs.name?.[0]) result.name = errs.name[0];
  if (errs.email?.[0]) result.email = errs.email[0];
  if (errs.phone?.[0]) result.phone = errs.phone[0];
  return result;
}

export function customerStatusLabel(status: string): string {
  switch (status) {
    case "active":
      return "Active";
    case "archived":
      return "Archived";
    case "suspended":
      return "Suspended";
    default:
      return status.charAt(0).toUpperCase() + status.slice(1);
  }
}

export function customerStatusTone(status: string): string {
  switch (status) {
    case "active":
      return "border-emerald-300 bg-emerald-50 text-emerald-800 dark:border-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-200";
    case "archived":
      return "border-slate-300 bg-slate-100 text-slate-700 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-300";
    default:
      return "border-amber-300 bg-amber-50 text-amber-800 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-200";
  }
}

export function customerTypeLabel(type: string): string {
  switch (type) {
    case "corporate":
      return "Corporate account";
    case "school":
      return "School account";
    default:
      return "Individual customer";
  }
}

export function customerLifecycleAction(
  status: CustomerDetail["status"],
  capabilities: CustomerCapabilities,
): "archive" | "restore" | null {
  if (status === "archived" && capabilities.canRestore) return "restore";
  if (status !== "archived" && capabilities.canArchive) return "archive";
  return null;
}

export function activityLabel(action: string): string {
  return action.replace(/[._]/g, " ").replace(/\b\w/g, (m) => m.toUpperCase());
}

export function formatCustomerDate(value: string | null | undefined): string {
  if (!value) return "—";
  const d = new Date(value);
  return Number.isNaN(d.getTime()) ? "—" : d.toLocaleDateString(undefined, { day: "2-digit", month: "short", year: "numeric" });
}

export function formatCustomerDateTime(value: string | null | undefined): string {
  if (!value) return "—";
  const d = new Date(value);
  return Number.isNaN(d.getTime())
    ? "—"
    : d.toLocaleString(undefined, { day: "2-digit", month: "short", year: "numeric", hour: "2-digit", minute: "2-digit" });
}

export function formatCustomerMoney(currency: string, amount: string | number | null | undefined): string {
  const num = Number(amount ?? 0);
  const formatted = Number.isFinite(num) ? num.toFixed(2) : "0.00";
  return `${currency || "GHS"} ${formatted}`;
}
