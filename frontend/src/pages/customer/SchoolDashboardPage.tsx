import { useEffect, useState } from "react";
import { Link } from "react-router-dom";
import customerApi from "@/lib/customerApi";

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

export default function SchoolDashboardPage() {
  const [schools, setSchools] = useState<SchoolAccount[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

  useEffect(() => {
    customerApi
      .get<{ data: SchoolAccount[] }>("/customer/schools")
      .then((response) => setSchools(response.data.data))
      .catch(() => setError("We could not load your school accounts. Please sign in again."))
      .finally(() => setLoading(false));
  }, []);

  return (
    <main className="mx-auto max-w-5xl space-y-6 px-4 py-8 sm:px-6">
      <div>
        <Link to="/account" className="text-sm font-semibold text-[var(--color-accent)]">← Your account</Link>
        <h1 className="mt-2 text-2xl font-bold text-[var(--color-text)]">School meals</h1>
        <p className="mt-1 text-sm text-[var(--color-text-secondary)]">
          Your school accounts, delivery locations and authorized representatives.
        </p>
      </div>

      {error && <p role="alert" className="rounded-xl bg-[var(--color-danger)]/10 p-4 text-sm text-[var(--color-danger)]">{error}</p>}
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
