import { useCallback, useEffect, useState } from "react";
import { Link } from "react-router-dom";
import customerApi, { clearCustomerSession } from "@/lib/customerApi";

type SchoolAccount = {
  id: number;
  reference: string;
  name: string;
  status: string;
  role: string;
  student_population: number | null;
  requires_order_approval: boolean;
  abilities: {
    update_profile: boolean;
    manage_locations: boolean;
    manage_representatives: boolean;
    view_representatives: boolean;
  };
};

const roleLabels: Record<string, string> = {
  owner: "School owner",
  school_administrator: "School administrator",
  meal_coordinator: "Meal coordinator",
  school_representative: "Representative",
};

type LoadError =
  | { kind: "auth"; message: string }
  | { kind: "verification"; message: string; missing: string[] }
  | { kind: "network"; message: string }
  | null;

export default function SchoolDashboardPage() {
  const [schools, setSchools] = useState<SchoolAccount[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<LoadError>(null);

  const load = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const response = await customerApi.get<{ data: SchoolAccount[] }>("/customer/schools");
      setSchools(response.data.data || []);
    } catch (cause) {
      const response = (cause as { response?: { status?: number; data?: { message?: string; code?: string; missing?: string[] } } }).response;
      if (response?.status === 401) {
        // The stored token is no longer accepted; drop it so the sign-in page
        // opens cleanly instead of bouncing back to this error.
        clearCustomerSession();
        setError({ kind: "auth", message: "Your session has expired. Sign in again to view your school accounts." });
      } else if (response?.status === 403 && response.data?.code === "customer_verification_required") {
        setError({
          kind: "verification",
          message: response.data.message || "Verify both your email address and telephone number to use school meals.",
          missing: response.data.missing ?? [],
        });
      } else if (response?.status === 403) {
        setError({ kind: "auth", message: response.data?.message || "This customer account cannot access school meals." });
      } else {
        setError({ kind: "network", message: "We could not load your school accounts. Check your connection and retry." });
      }
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    void load();
  }, [load]);

  return (
    <main className="mx-auto max-w-5xl space-y-6 px-4 py-8 sm:px-6">
      <div>
        <Link to="/account" className="text-sm font-semibold text-[var(--color-accent)]">← Your account</Link>
        <h1 className="mt-2 text-2xl font-bold text-[var(--color-text)]">School meals</h1>
        <p className="mt-1 text-sm text-[var(--color-text-secondary)]">
          Your school accounts, delivery locations and authorized representatives.
        </p>
      </div>

      {error && (
        <div role="alert" className="rounded-xl bg-[var(--color-danger)]/10 p-4 text-sm text-[var(--color-danger)]">
          <p>{error.message}</p>
          {error.kind === "auth" && (
            <Link to="/account/login" className="mt-2 inline-block font-semibold underline">Sign in again</Link>
          )}
          {error.kind === "verification" && (
            <Link to="/account" className="mt-2 inline-block font-semibold underline">
              Verify {error.missing.length ? error.missing.join(" and ") : "your account details"}
            </Link>
          )}
          {error.kind === "network" && (
            <button type="button" onClick={() => void load()} className="mt-2 inline-block font-semibold underline">Try again</button>
          )}
        </div>
      )}
      {loading && <p className="text-sm text-[var(--color-text-secondary)]">Loading your school accounts…</p>}

      {!loading && !error && schools.length === 0 && (
        <p className="rounded-xl border bg-[var(--color-surface)] p-5 text-sm text-[var(--color-text-secondary)]" style={{ borderColor: "var(--color-border)" }}>
          You are not a representative of a school account yet. Ask the restaurant to add you to your school's account.
        </p>
      )}

      <div className="grid gap-4 sm:grid-cols-2">
        {schools.map((school) => (
          <section key={school.id} className="space-y-3 rounded-2xl border bg-[var(--color-surface)] p-5" style={{ borderColor: "var(--color-border)" }}>
            <div>
              <h2 className="text-lg font-bold text-[var(--color-text)]">{school.name}</h2>
              <p className="text-xs text-[var(--color-text-secondary)]">
                {school.reference} · {roleLabels[school.role] ?? school.role}
              </p>
            </div>
            <div className="flex flex-wrap gap-2 text-xs">
              {school.status !== "active" && (
                <span className="rounded-full bg-[var(--color-danger)]/10 px-3 py-1 font-semibold text-[var(--color-danger)]">Suspended</span>
              )}
              {school.requires_order_approval && (
                <span className="rounded-full bg-[var(--color-accent)]/10 px-3 py-1 font-semibold text-[var(--color-accent)]">Approval required</span>
              )}
              {school.student_population !== null && (
                <span className="rounded-full bg-[var(--color-surface-muted,rgba(0,0,0,0.05))] px-3 py-1 font-semibold text-[var(--color-text-secondary)]">
                  {school.student_population} students
                </span>
              )}
            </div>
            <Link
              to={`/account/schools/${school.id}`}
              className="inline-flex min-h-11 items-center rounded-xl bg-[var(--color-accent)] px-4 text-sm font-semibold text-white no-underline"
            >
              Open school account
            </Link>
          </section>
        ))}
      </div>
    </main>
  );
}
