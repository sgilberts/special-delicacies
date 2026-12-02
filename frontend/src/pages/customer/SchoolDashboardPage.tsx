import { useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { ArrowLeft, GraduationCap } from "lucide-react";
import customerApi from "@/lib/customerApi";
import PageHeader from "@/components/public/PageHeader";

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
    <div>
      <PageHeader
        eyebrow="Your account"
        title="School meals"
        subtitle="Your school accounts, delivery locations and authorized representatives."
        align="start"
        actions={
          <Link to="/account" className="sd-btn sd-btn--ghost sd-btn--sm">
            <ArrowLeft size={15} aria-hidden="true" /> Back to account
          </Link>
        }
      />

      <div className="sd-container grid max-w-5xl gap-5 py-8 sm:py-10">
        {error && <p role="alert" className="rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-4 text-sm text-[var(--color-danger)]">{error}</p>}
        {loading && <p className="text-sm text-[var(--color-text-secondary)]">Loading your school accounts…</p>}

        {!loading && !error && schools.length === 0 && (
          <p className="sd-panel text-sm text-[var(--color-text-secondary)]">
            You are not a representative of a school account yet. Ask the restaurant to add you to your school's account.
          </p>
        )}

        <div className="grid gap-4 sm:grid-cols-2">
          {schools.map((school) => (
            <section key={school.id} className="sd-panel flex flex-col gap-4">
              <div className="flex items-start justify-between gap-3">
                <div>
                  <h2 className="sd-headline-md">{school.name}</h2>
                  <p className="mt-1 text-xs text-[var(--color-text-secondary)]">
                    {school.reference} · {roleLabels[school.role] ?? school.role}
                  </p>
                </div>
                <span className="grid h-10 w-10 shrink-0 place-items-center rounded-full bg-[color-mix(in_srgb,var(--color-accent)_12%,transparent)] text-[var(--color-accent)]">
                  <GraduationCap size={18} aria-hidden="true" />
                </span>
              </div>
              <div className="flex flex-wrap gap-2">
                {school.status !== "active" && <span className="sd-chip text-[var(--color-danger)]">Suspended</span>}
                {school.requires_order_approval && <span className="sd-chip sd-chip--accent">Approval required</span>}
                {school.student_population !== null && <span className="sd-chip">{school.student_population} students</span>}
              </div>
              <Link to={`/account/schools/${school.id}`} className="sd-btn sd-btn--primary mt-auto self-start">
                Open school account
              </Link>
            </section>
          ))}
        </div>
      </div>
    </div>
  );
}
