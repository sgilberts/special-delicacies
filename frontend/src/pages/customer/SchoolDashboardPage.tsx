import { useCallback, useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { ArrowLeft, GraduationCap } from "lucide-react";
import customerApi, { clearCustomerSession } from "@/lib/customerApi";
import PageHeader from "@/components/public/PageHeader";
import { MotionCard, MotionPage } from "@/components/ui/MotionPrimitives";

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

      <MotionPage className="sd-container grid max-w-5xl gap-5 py-8 sm:py-10">
        {error && (
          <div role="alert" className="rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-4 text-sm text-[var(--color-danger)]">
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
          <p className="sd-panel text-sm text-[var(--color-text-secondary)]">
            You are not a representative of a school account yet. Ask the restaurant to add you to your school's account.
          </p>
        )}

        <div className="grid gap-4 sm:grid-cols-2">
          {schools.map((school) => (
            <MotionCard key={school.id}>
              <section className="sd-panel flex flex-col gap-4 h-full">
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
            </MotionCard>
          ))}
        </div>
      </MotionPage>
    </div>
  );
}
