/** Phase 24 — shared types and helpers for the fleet, dispatch and driver pages. */

export function apiMessage(error: unknown, fallback: string): string {
  const response = (error as { response?: { data?: { message?: string; errors?: Record<string, string[]> } } })?.response;
  const errors = response?.data?.errors;
  if (errors) {
    const first = Object.values(errors)[0];
    if (first?.length) return first[0];
  }
  return response?.data?.message ?? fallback;
}

export type DriverRow = {
  id: number;
  reference: string;
  display_name: string;
  contact_phone: string | null;
  status: string;
  status_label: string;
  availability: string;
  availability_label: string;
  notes: string | null;
  active_deliveries: number;
  staff: { id: number; name: string; email: string; is_active: boolean } | null;
};

export type VehicleRow = {
  id: number;
  reference: string;
  vehicle_type: string;
  registration_number: string;
  description: string | null;
  is_active: boolean;
  operational_status: string;
  status_label: string;
  assigned_driver: { id: number; display_name: string; reference: string } | null;
  notes: string | null;
};

export type DispatchRow = {
  id: number;
  reference: string;
  source_type: string;
  source_reference: string | null;
  status: string;
  dispatch_status: string | null;
  dispatch_label: string | null;
  fulfilment_date: string | null;
  required_ready_at: string | null;
  customer_label: string | null;
  delivery_zone: string | null;
  organisation: string | null;
  driver: { id: number; reference: string; display_name: string; availability: string } | null;
  vehicle: { id: number; reference: string; registration_number: string } | null;
  assigned_at: string | null;
  accepted_at: string | null;
  collected_at: string | null;
  delivered_at: string | null;
  failed_at: string | null;
  failure_reason: string | null;
  has_proof: boolean | null;
  open_exceptions: number;
  can_assign: boolean;
};

export type DriverOption = {
  id: number;
  reference: string;
  display_name: string;
  availability: string;
  active_deliveries: number;
};

export type VehicleOption = {
  id: number;
  reference: string;
  registration_number: string;
  assigned_driver_id: number | null;
};

export type FleetDashboard = {
  drivers: Record<string, number>;
  vehicles: Record<string, number>;
  workload: Record<string, number>;
};

export type DeliveryExceptionRow = {
  id: number;
  category: string;
  category_label: string;
  description: string;
  reported_at: string;
  reported_by: string | null;
  delivery_state: string | null;
  resolution_status: string;
  resolved_at: string | null;
  resolved_by: string | null;
  resolution_notes: string | null;
  delivery: { id: number; reference: string; source_reference: string | null; dispatch_status: string | null } | null;
};

export const DRIVER_STATUSES = ["active", "inactive", "suspended", "archived"] as const;
export const DRIVER_AVAILABILITIES = ["available", "assigned", "on_delivery", "on_break", "unavailable"] as const;
export const VEHICLE_STATUSES = ["available", "in_use", "maintenance", "retired"] as const;

export function formatWhen(value: string | null | undefined): string {
  if (!value) return "—";
  const date = new Date(value);
  return Number.isNaN(date.getTime()) ? "—" : date.toLocaleString();
}

export function formatDay(value: string | null | undefined): string {
  if (!value) return "—";
  const date = new Date(value);
  return Number.isNaN(date.getTime()) ? "—" : date.toLocaleDateString(undefined, { day: "2-digit", month: "short", year: "numeric" });
}
