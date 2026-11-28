import { useCallback, useEffect, useState, type FormEvent } from "react";
import {
  AlertTriangle,
  CalendarSearch,
  CheckCircle2,
  Loader2,
  Search,
  Users,
  X,
  XCircle,
} from "lucide-react";
import api from "@/lib/api";
import { apiErrorMessage } from "@/lib/apiErrorMessage";
import { todayAsDateInput } from "@/lib/reservationStatus";
import type {
  ApiResponse,
  ReservationAvailabilityResult,
  ReservationCustomerOption,
  ReservationDetail,
} from "@/types/api";

export type ReservationFormMode = "create" | "edit" | "reschedule";

interface ReservationFormDialogProps {
  mode: ReservationFormMode;
  reservation?: ReservationDetail | null;
  onClose: () => void;
  onSaved: (message: string) => void;
}

interface VenueOption {
  id: number;
  name: string;
  code: string;
  operational_status: string;
  reservation_enabled: boolean;
}

const inputClass =
  "w-full px-3 py-2.5 rounded-xl border border-[var(--color-border)] bg-[var(--color-input-background)] text-sm text-[var(--color-text)] focus:outline-none focus:ring-2 focus:ring-[var(--color-accent)]/40";

const labelClass = "text-xs font-bold uppercase tracking-wide text-[var(--color-text-secondary)]";

/**
 * Stage 5.4 — create, edit and reschedule a reservation.
 *
 * The availability panel is advisory: the backend re-runs the Stage 5.3 engine
 * and the allocation guard on submit, so a stale result can never book a table
 * that is already taken — it comes back as a 409 conflict instead.
 */
export default function ReservationFormDialog({
  mode,
  reservation,
  onClose,
  onSaved,
}: ReservationFormDialogProps) {
  const editing = mode === "edit";
  const moving = mode === "reschedule";

  const [venues, setVenues] = useState<VenueOption[]>([]);
  const [customerQuery, setCustomerQuery] = useState("");
  const [customerOptions, setCustomerOptions] = useState<ReservationCustomerOption[]>([]);
  const [searchingCustomers, setSearchingCustomers] = useState(false);
  const [customer, setCustomer] = useState<ReservationCustomerOption | null>(() =>
    reservation?.customer
      ? {
          id: reservation.customer.id,
          name: reservation.customer.name,
          phone: reservation.customer.phone ?? "",
          email: reservation.customer.email,
        }
      : null,
  );

  const [venueId, setVenueId] = useState(() => (reservation?.venue ? String(reservation.venue.id) : ""));
  const [date, setDate] = useState(() => reservation?.reservation_date ?? todayAsDateInput());
  const [startTime, setStartTime] = useState(() => reservation?.start_time?.slice(0, 5) ?? "19:00");
  const [endTime, setEndTime] = useState(() => reservation?.end_time?.slice(0, 5) ?? "21:00");
  const [partySize, setPartySize] = useState(() => String(reservation?.guest_count ?? 2));

  const [availability, setAvailability] = useState<ReservationAvailabilityResult | null>(null);
  const [checking, setChecking] = useState(false);
  const [availabilityError, setAvailabilityError] = useState<string | null>(null);
  const [selectedTableIds, setSelectedTableIds] = useState<number[]>(() =>
    reservation ? reservation.tables.map((table) => table.table_id) : [],
  );

  const [specialInstructions, setSpecialInstructions] = useState(() => reservation?.special_instructions ?? "");
  const [internalNotes, setInternalNotes] = useState(() => reservation?.internal_notes ?? "");

  const [submitting, setSubmitting] = useState(false);
  const [formError, setFormError] = useState<string | null>(null);
  const [conflict, setConflict] = useState<string | null>(null);

  useEffect(() => {
    let active = true;

    void (async () => {
      try {
        const response = await api.get<ApiResponse<VenueOption[]>>("/admin/reservations/venues");
        if (active) setVenues(response.data.data);
      } catch {
        if (active) setVenues([]);
      }
    })();

    return () => {
      active = false;
    };
  }, []);

  const searchCustomers = useCallback(async (term: string) => {
    setSearchingCustomers(true);
    try {
      const response = await api.get<ApiResponse<ReservationCustomerOption[]>>("/admin/reservations/customers", {
        params: term ? { search: term } : {},
      });
      setCustomerOptions(response.data.data);
    } catch {
      setCustomerOptions([]);
    } finally {
      setSearchingCustomers(false);
    }
  }, []);

  useEffect(() => {
    if (editing && customer) return;

    const timer = setTimeout(() => {
      void searchCustomers(customerQuery.trim());
    }, 250);

    return () => clearTimeout(timer);
  }, [customerQuery, editing, customer, searchCustomers]);

  const checkAvailability = async () => {
    setAvailabilityError(null);
    setConflict(null);

    if (!venueId) {
      setAvailabilityError("Choose a venue first.");
      return;
    }

    const party = Number(partySize);
    if (!Number.isInteger(party) || party < 1) {
      setAvailabilityError("Party size must be a whole number of at least 1.");
      return;
    }

    if (endTime <= startTime) {
      setAvailabilityError("The end time must be after the start time.");
      return;
    }

    setChecking(true);

    try {
      const response = await api.get<ApiResponse<ReservationAvailabilityResult>>("/admin/reservations/availability", {
        params: {
          venue_id: Number(venueId),
          date,
          start_time: startTime,
          end_time: endTime,
          party_size: party,
          ...(moving && reservation ? { reservation_id: reservation.id } : {}),
        },
      });

      const result = response.data.data;
      setAvailability(result);

      const eligibleIds = result.eligible_tables.map((table) => table.id);
      setSelectedTableIds((current) => {
        const stillEligible = current.filter((id) => eligibleIds.includes(id));
        if (stillEligible.length > 0) return stillEligible;
        return moving ? stillEligible : [];
      });
    } catch (error: unknown) {
      setAvailability(null);
      setAvailabilityError(apiErrorMessage(error, "Availability could not be checked right now."));
    } finally {
      setChecking(false);
    }
  };

  const toggleTable = (tableId: number) => {
    setSelectedTableIds((current) =>
      current.includes(tableId) ? current.filter((id) => id !== tableId) : [...current, tableId],
    );
  };

  const submit = async (event: FormEvent) => {
    event.preventDefault();
    setFormError(null);
    setConflict(null);

    if (!customer) {
      setFormError("Choose the customer this reservation is for.");
      return;
    }

    const party = Number(partySize);
    if (!Number.isInteger(party) || party < 1) {
      setFormError("Party size must be a whole number of at least 1.");
      return;
    }

    if (!editing && endTime <= startTime) {
      setFormError("The end time must be after the start time.");
      return;
    }

    if (!editing && selectedTableIds.length === 0) {
      setFormError("Check availability and choose at least one table.");
      return;
    }

    setSubmitting(true);

    try {
      if (editing && reservation) {
        await api.put(`/admin/reservations/${reservation.id}`, {
          customer_id: customer.id,
          guest_count: party,
          special_instructions: specialInstructions || null,
          internal_notes: internalNotes || null,
        });
        onSaved("Reservation updated.");
      } else if (moving && reservation) {
        await api.post(`/admin/reservations/${reservation.id}/reschedule`, {
          venue_id: Number(venueId),
          reservation_date: date,
          start_time: startTime,
          end_time: endTime,
          guest_count: party,
          table_ids: selectedTableIds,
        });
        onSaved("Reservation rescheduled.");
      } else {
        await api.post("/admin/reservations", {
          customer_id: customer.id,
          venue_id: Number(venueId),
          reservation_date: date,
          start_time: startTime,
          end_time: endTime,
          guest_count: party,
          table_ids: selectedTableIds,
          special_instructions: specialInstructions || null,
          internal_notes: internalNotes || null,
        });
        onSaved("Reservation created.");
      }
    } catch (error: unknown) {
      const status = (error as { response?: { status?: number } }).response?.status;
      const message = apiErrorMessage(error, "The reservation could not be saved. Please review the details.");

      if (status === 409) {
        setConflict(message);
      } else {
        setFormError(message);
      }
    } finally {
      setSubmitting(false);
    }
  };

  const title = editing
    ? `Edit ${reservation?.reference ?? "reservation"}`
    : moving
      ? `Reschedule ${reservation?.reference ?? "reservation"}`
      : "New reservation";

  return (
    <div
      className="fixed inset-0 z-[90] grid place-items-center p-3 sm:p-4"
      role="presentation"
      onMouseDown={(event) => event.target === event.currentTarget && onClose()}
    >
      <div className="absolute inset-0 bg-slate-950/60 backdrop-blur-sm" />
      <section
        role="dialog"
        aria-modal="true"
        aria-labelledby="reservation-form-title"
        className="relative w-full max-w-3xl max-h-[92vh] overflow-y-auto rounded-3xl border border-[var(--color-border)] bg-[var(--color-surface)] p-5 sm:p-6 shadow-2xl"
      >
        <button
          type="button"
          onClick={onClose}
          aria-label="Close reservation form"
          className="absolute right-4 top-4 rounded-xl p-2 text-[var(--color-text-secondary)] hover:bg-[var(--color-surface-secondary)]"
        >
          <X size={18} />
        </button>

        <h2 id="reservation-form-title" className="text-lg font-bold text-[var(--color-text)]">
          {title}
        </h2>
        <p className="mt-1 text-sm text-[var(--color-text-secondary)]">
          {editing
            ? "Change the party size, customer or notes. Moving the booking uses Reschedule."
            : "Tables are re-checked on the server when you save, so a conflict is reported instead of double-booking."}
        </p>

        <form onSubmit={submit} className="mt-5 space-y-4">
          <div className="rounded-2xl border border-[var(--color-border)] p-4">
            <p className={labelClass}>Customer</p>

            {customer ? (
              <div className="mt-2 flex flex-wrap items-center justify-between gap-2">
                <div>
                  <p className="font-bold text-[var(--color-text)]">{customer.name}</p>
                  <p className="text-sm text-[var(--color-text-secondary)]">
                    {customer.phone}
                    {customer.email ? ` · ${customer.email}` : ""}
                  </p>
                </div>
                <button
                  type="button"
                  onClick={() => {
                    setCustomer(null);
                    setCustomerQuery("");
                    void searchCustomers("");
                  }}
                  className="rounded-xl border border-[var(--color-border)] px-3 py-2 text-xs font-bold text-[var(--color-text)] hover:bg-[var(--color-surface-secondary)]"
                >
                  Change
                </button>
              </div>
            ) : (
              <>
                <div className="mt-2 flex items-center gap-2 rounded-xl border border-[var(--color-border)] bg-[var(--color-input-background)] px-3">
                  <Search className="w-4 h-4 text-[var(--color-text-secondary)]" />
                  <input
                    value={customerQuery}
                    onChange={(event) => setCustomerQuery(event.target.value)}
                    placeholder="Search by name, phone or email"
                    aria-label="Search customers"
                    className="w-full bg-transparent py-2.5 text-sm text-[var(--color-text)] focus:outline-none"
                  />
                  {searchingCustomers && <Loader2 className="w-4 h-4 animate-spin text-[var(--color-text-secondary)]" />}
                </div>

                <div className="mt-2 max-h-44 overflow-y-auto rounded-xl border border-[var(--color-border)]">
                  {customerOptions.length === 0 ? (
                    <p className="p-3 text-sm text-[var(--color-text-secondary)]">
                      {searchingCustomers ? "Searching…" : "No active customer matches that search."}
                    </p>
                  ) : (
                    customerOptions.map((option) => (
                      <button
                        key={option.id}
                        type="button"
                        onClick={() => {
                          setCustomer(option);
                          setCustomerOptions([]);
                        }}
                        className="flex w-full items-center justify-between gap-2 border-b border-[var(--color-border)] px-3 py-2 text-left last:border-b-0 hover:bg-[var(--color-surface-secondary)]"
                      >
                        <span className="text-sm font-semibold text-[var(--color-text)]">{option.name}</span>
                        <span className="text-xs text-[var(--color-text-secondary)]">{option.phone}</span>
                      </button>
                    ))
                  )}
                </div>
              </>
            )}
          </div>

          <div className="grid gap-3 sm:grid-cols-2">
            <label className="flex flex-col gap-1 sm:col-span-2">
              <span className={labelClass}>Venue</span>
              <select
                value={venueId}
                onChange={(event) => {
                  setVenueId(event.target.value);
                  setAvailability(null);
                  setSelectedTableIds([]);
                }}
                disabled={editing}
                className={inputClass}
              >
                <option value="">Select a venue…</option>
                {venues.map((venue) => (
                  <option key={venue.id} value={venue.id}>
                    {venue.name}
                    {venue.reservation_enabled && venue.operational_status === "active" ? "" : " (not accepting reservations)"}
                  </option>
                ))}
              </select>
            </label>

            <label className="flex flex-col gap-1">
              <span className={labelClass}>Date</span>
              <input
                type="date"
                value={date}
                onChange={(event) => {
                  setDate(event.target.value);
                  setAvailability(null);
                }}
                disabled={editing}
                className={inputClass}
              />
            </label>

            <label className="flex flex-col gap-1">
              <span className={labelClass}>Party size</span>
              <input
                type="number"
                min={1}
                inputMode="numeric"
                value={partySize}
                onChange={(event) => {
                  setPartySize(event.target.value);
                  setAvailability(null);
                }}
                className={inputClass}
              />
            </label>

            <label className="flex flex-col gap-1">
              <span className={labelClass}>Start time</span>
              <input
                type="time"
                value={startTime}
                onChange={(event) => {
                  setStartTime(event.target.value);
                  setAvailability(null);
                }}
                disabled={editing}
                className={inputClass}
              />
            </label>

            <label className="flex flex-col gap-1">
              <span className={labelClass}>End time</span>
              <input
                type="time"
                value={endTime}
                onChange={(event) => {
                  setEndTime(event.target.value);
                  setAvailability(null);
                }}
                disabled={editing}
                className={inputClass}
              />
            </label>
          </div>

          {!editing && (
            <div className="rounded-2xl border border-[var(--color-border)] p-4">
              <div className="flex flex-wrap items-center justify-between gap-2">
                <p className={`${labelClass} flex items-center gap-1.5`}>
                  <Users className="w-3.5 h-3.5" /> Tables
                </p>
                <button
                  type="button"
                  onClick={() => void checkAvailability()}
                  disabled={checking}
                  className="flex items-center gap-2 rounded-xl px-3 py-2 text-xs font-bold text-white transition hover:opacity-90 disabled:opacity-60"
                  style={{ background: "var(--color-accent)" }}
                >
                  {checking ? <Loader2 className="w-3.5 h-3.5 animate-spin" /> : <CalendarSearch className="w-3.5 h-3.5" />}
                  Check availability
                </button>
              </div>

              {availabilityError && (
                <p className="mt-2 flex items-start gap-2 text-sm font-semibold text-[var(--color-danger)]">
                  <AlertTriangle className="mt-0.5 w-4 h-4 shrink-0" /> {availabilityError}
                </p>
              )}

              {availability && availability.blockers.length > 0 && (
                <ul className="mt-2 space-y-1 text-sm text-[var(--color-danger)]">
                  {availability.blockers.map((blocker) => (
                    <li key={blocker.code}>• {blocker.message}</li>
                  ))}
                </ul>
              )}

              {availability && availability.blockers.length === 0 && (
                <div className="mt-3 space-y-2">
                  {availability.eligible_tables.length === 0 && (
                    <p className="text-sm text-[var(--color-text-secondary)]">
                      No table can serve this party in that period. Adjust the time, party size or venue.
                    </p>
                  )}

                  {availability.eligible_tables.map((table) => {
                    const selected = selectedTableIds.includes(table.id);
                    return (
                      <button
                        key={table.id}
                        type="button"
                        onClick={() => toggleTable(table.id)}
                        aria-pressed={selected}
                        className="flex w-full items-center justify-between gap-2 rounded-xl border px-3 py-2 text-left"
                        style={{
                          borderColor: selected ? "var(--color-accent)" : "var(--color-border)",
                          background: selected ? "var(--color-accent)" : "transparent",
                          color: selected ? "#ffffff" : "var(--color-text)",
                        }}
                      >
                        <span className="text-sm font-semibold">
                          Table {table.table_number}
                          <span
                            className="ml-2 text-xs font-normal"
                            style={{ color: selected ? "rgba(255, 255, 255, 0.85)" : "var(--color-text-secondary)" }}
                          >
                            seats {table.capacity}
                          </span>
                        </span>
                        {selected ? (
                          <CheckCircle2 className="w-4 h-4" />
                        ) : (
                          <span className="text-xs font-bold" style={{ color: "var(--color-text-secondary)" }}>
                            Select
                          </span>
                        )}
                      </button>
                    );
                  })}

                  {availability.unavailable_tables.length > 0 && (
                    <details className="rounded-xl border border-[var(--color-border)] p-3">
                      <summary className="cursor-pointer text-xs font-bold uppercase tracking-wide text-[var(--color-text-secondary)]">
                        {availability.unavailable_tables.length} unavailable table(s)
                      </summary>
                      <ul className="mt-2 space-y-2 text-xs text-[var(--color-text-secondary)]">
                        {availability.unavailable_tables.map((table) => (
                          <li key={table.id}>
                            <span className="font-bold text-[var(--color-text)]">Table {table.table_number}</span>
                            {table.reasons.map((reason) => (
                              <span key={reason.code} className="block">
                                • {reason.message}
                              </span>
                            ))}
                          </li>
                        ))}
                      </ul>
                    </details>
                  )}
                </div>
              )}

              {!availability && !availabilityError && (
                <p className="mt-2 text-sm text-[var(--color-text-secondary)]">
                  Check availability to choose the tables this booking will hold.
                </p>
              )}
            </div>
          )}

          <div className="grid gap-3 sm:grid-cols-2">
            <label className="flex flex-col gap-1">
              <span className={labelClass}>Guest instructions</span>
              <textarea
                value={specialInstructions}
                onChange={(event) => setSpecialInstructions(event.target.value)}
                rows={2}
                maxLength={2000}
                className={inputClass}
                placeholder="Allergies, celebrations, seating preference…"
              />
            </label>
            <label className="flex flex-col gap-1">
              <span className={labelClass}>Internal notes</span>
              <textarea
                value={internalNotes}
                onChange={(event) => setInternalNotes(event.target.value)}
                rows={2}
                maxLength={2000}
                className={inputClass}
                placeholder="Staff-only notes"
              />
            </label>
          </div>

          {conflict && (
            <p className="flex items-start gap-2 rounded-xl border border-[var(--color-danger)]/40 bg-[var(--color-danger)]/10 p-3 text-sm font-semibold text-[var(--color-danger)]">
              <XCircle className="mt-0.5 w-4 h-4 shrink-0" /> {conflict}
            </p>
          )}

          {formError && (
            <p className="flex items-start gap-2 rounded-xl border border-[var(--color-border)] bg-[var(--color-surface-secondary)] p-3 text-sm font-semibold text-[var(--color-danger)]">
              <AlertTriangle className="mt-0.5 w-4 h-4 shrink-0" /> {formError}
            </p>
          )}

          <div className="flex flex-wrap justify-end gap-3 pt-1">
            <button
              type="button"
              onClick={onClose}
              className="min-h-11 rounded-xl border border-[var(--color-border)] px-4 text-sm font-semibold text-[var(--color-text)] hover:bg-[var(--color-surface-secondary)]"
            >
              Cancel
            </button>
            <button
              type="submit"
              disabled={submitting}
              className="flex min-h-11 items-center gap-2 rounded-xl px-4 text-sm font-bold text-white shadow-sm transition hover:opacity-90 disabled:opacity-60"
              style={{ background: "var(--color-accent)" }}
            >
              {submitting && <Loader2 className="w-4 h-4 animate-spin" />}
              {editing ? "Save changes" : moving ? "Reschedule" : "Create reservation"}
            </button>
          </div>
        </form>
      </section>
    </div>
  );
}
