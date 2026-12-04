/** Shared shapes for the public reservation experience. */

export type BookingMode = "table" | "seating_area" | "whole_venue";

export interface BookingCategory {
  code: string;
  name: string;
  description: string;
  requires_approval?: boolean;
  deposit_percentage?: string;
}

export interface VenueConfig {
  name: string;
  description: string;
  capacity: number;
  booking_enabled: boolean;
  image_url: string | null;
}

export interface BookingPolicy {
  timezone: string;
  opening_hours: { open: string; close: string } | null;
  min_advance_minutes: number;
  max_days_ahead: number;
  min_duration_minutes: number;
  max_duration_minutes: number;
  max_venue_days: number;
  venue: VenueConfig;
}

export interface TableOption {
  id: number;
  table_number: string;
  display_name: string;
  description?: string | null;
  capacity: number;
  seating_area_id: number | null;
  seating_area: string | null;
}

export interface SeatingAreaOption {
  id: number;
  name: string;
  description: string | null;
  image_url: string | null;
  capacity: number;
  tables: { id: number; table_number: string; display_name: string; capacity: number }[];
}

export interface BookingConfig {
  policy: BookingPolicy;
  currency: string;
  categories: BookingCategory[];
  areas: SeatingAreaOption[];
  tables: TableOption[];
  venue: VenueConfig;
}

export interface AvailabilityResult {
  venue: { available: boolean };
  areas: { id: number; available: boolean }[];
  tables: { id: number; available: boolean }[];
}

export type CalendarStatus = "past" | "booked" | "partially_booked" | "available";

export interface CalendarBooking {
  reference: string | null;
  status: string | null;
  party_size: number | null;
  starts_at: string;
  ends_at: string;
}

export interface CalendarDate {
  date: string;
  status: CalendarStatus;
  bookings: CalendarBooking[];
}

export interface VenueCalendar {
  from: string;
  to: string;
  timezone: string;
  opening_hours: { open: string; close: string } | null;
  dates: CalendarDate[];
}

export interface VenueDayPeriod {
  starts_at: string;
  ends_at: string;
  reference?: string | null;
  status?: string | null;
}

export interface VenueDay {
  date: string;
  timezone: string;
  opening_hours: { open: string; close: string } | null;
  occupied: VenueDayPeriod[];
  available: VenueDayPeriod[];
}

export interface PublicReservation {
  reference: string;
  status: string;
  status_label?: string;
  payment_status?: string;
  payment_status_label?: string;
  resource_mode?: string;
  category?: { code?: string | null; name?: string | null; requires_approval?: boolean };
  party_size: number;
  starts_at: string | null;
  ends_at: string | null;
  contact?: { name?: string | null; phone?: string | null; email?: string | null };
  tables?: { display_name: string | null; capacity: number | null }[];
  seating_area?: { id: number; name: string } | null;
  seating_areas?: { id: number; name: string | null }[];
  special_requests?: string | null;
  financials?: { currency: string; price_total: string; deposit_required: string; amount_paid: string };
  next_step?: string | null;
  can_cancel?: boolean;
}

export const MODE_LABELS: Record<BookingMode, string> = {
  table: "Table Reservation",
  seating_area: "Seating Area Booking",
  whole_venue: "Whole Venue Booking",
};
