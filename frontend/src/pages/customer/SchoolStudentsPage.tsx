import { useCallback, useEffect, useState } from "react";
import { Link, useParams } from "react-router-dom";
import { ArrowLeft, ShieldCheck } from "lucide-react";
import customerApi from "@/lib/customerApi";
import PageHeader from "@/components/public/PageHeader";
import { MotionPage } from "@/components/ui/MotionPrimitives";
import DietaryChangeLogSection from "@/components/school/DietaryChangeLogSection";
import DietaryRequirementsSection from "@/components/school/DietaryRequirementsSection";
import MealGroupsSection from "@/components/school/MealGroupsSection";
import StudentsSection from "@/components/school/StudentsSection";
import type { DietaryOverview, SchoolAbilities, StudentOverview } from "@/components/school/types";

type SchoolSummary = { id: number; name: string; reference: string };

const emptyAbilities: SchoolAbilities = { manage_students: false, manage_dietary: false };

export default function SchoolStudentsPage() {
  const { organisationId } = useParams();
  const [school, setSchool] = useState<SchoolSummary | null>(null);
  const [overview, setOverview] = useState<StudentOverview>({ meal_groups: [], students: [] });
  const [dietary, setDietary] = useState<DietaryOverview>({ requirements: [], student_requirements: [], change_log: [] });
  const [abilities, setAbilities] = useState<SchoolAbilities>(emptyAbilities);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");

  const load = useCallback(async () => {
    try {
      const [detail, students, dietaryOverview, accounts] = await Promise.all([
        customerApi.get<{ data: SchoolSummary }>(`/customer/organisations/${organisationId}/school`),
        customerApi.get<{ data: StudentOverview }>(`/customer/organisations/${organisationId}/school/students`),
        customerApi.get<{ data: DietaryOverview }>(`/customer/organisations/${organisationId}/school/dietary`),
        customerApi.get<{ data: { id: number; abilities: SchoolAbilities }[] }>("/customer/schools"),
      ]);

      setSchool(detail.data.data);
      setOverview(students.data.data);
      setDietary(dietaryOverview.data.data);
      const account = accounts.data.data.find((row) => row.id === Number(organisationId));
      if (account) setAbilities(account.abilities);
    } catch {
      setError("We could not load the student and dietary records. Please sign in again.");
    } finally {
      setLoading(false);
    }
  }, [organisationId]);

  useEffect(() => {
    void load();
  }, [load]);

  const run = async (action: () => Promise<unknown>, message: string) => {
    setError("");
    try {
      await action();
      setNotice(message);
      await load();
    } catch {
      setNotice("");
      setError("That change was not saved. Check the details and try again.");
    }
  };

  const base = `/customer/organisations/${organisationId}/school`;

  if (loading) return <div className="sd-container py-10 text-sm text-[var(--color-text-secondary)]">Loading student records…</div>;
  if (!school) {
    return (
      <div className="sd-container max-w-3xl py-8">
        <p role="alert" className="rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-4 text-sm text-[var(--color-danger)]">{error || "School account not found."}</p>
        <Link to="/account/schools" className="sd-btn sd-btn--ghost sd-btn--sm mt-4">All school accounts</Link>
      </div>
    );
  }

  return (
    <div>
      <PageHeader
        eyebrow="School account"
        title="Students & dietary"
        subtitle={`${school.name} · ${school.reference}`}
        align="start"
        actions={
          <Link to={`/account/schools/${school.id}`} className="sd-btn sd-btn--ghost sd-btn--sm">
            <ArrowLeft size={15} aria-hidden="true" /> {school.name}
          </Link>
        }
      />

      <MotionPage className="sd-container grid max-w-5xl gap-6 py-8 sm:py-10">
        {notice && <p role="status" className="rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-success)_12%,transparent)] p-3 text-sm text-[var(--color-success)]">{notice}</p>}
        {error && <p role="alert" className="rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-4 text-sm text-[var(--color-danger)]">{error}</p>}

        <section className="sd-panel flex items-start gap-3">
          <span className="grid h-9 w-9 shrink-0 place-items-center rounded-full bg-[color-mix(in_srgb,var(--color-accent)_12%,transparent)] text-[var(--color-accent)]">
            <ShieldCheck size={16} aria-hidden="true" />
          </span>
          <div>
            <h2 className="sd-label text-[var(--color-text)]">Keep identifying data minimal</h2>
            <p className="sd-body mt-1 text-[var(--color-text-secondary)]">
              Record only what the kitchen needs: a display label, the school's own reference and dietary instructions. Do not
              enter contact details, dates of birth, guardian information or medical records.
            </p>
          </div>
        </section>

        <MealGroupsSection
          groups={overview.meal_groups}
          editable={abilities.manage_students}
          onAdd={(values) => run(
            () => customerApi.post(`${base}/meal-groups`, values),
            "Meal group added.",
          )}
          onDeactivate={(id) => run(
            () => customerApi.delete(`${base}/meal-groups/${id}`),
            "Meal group deactivated.",
          )}
        />

        <StudentsSection
          students={overview.students}
          groups={overview.meal_groups}
          editable={abilities.manage_students}
          onAdd={(values) => run(
            () => customerApi.post(`${base}/students`, values),
            "Student record added.",
          )}
          onDeactivate={(id) => run(
            () => customerApi.delete(`${base}/students/${id}`),
            "Student record deactivated.",
          )}
        />

        <DietaryRequirementsSection
          requirements={dietary.requirements}
          students={overview.students}
          studentRequirements={dietary.student_requirements}
          editable={abilities.manage_dietary}
          onAddRequirement={(values) => run(
            () => customerApi.post(`${base}/dietary/requirements`, values),
            "School-wide dietary requirement added.",
          )}
          onDeactivateRequirement={(id) => run(
            () => customerApi.delete(`${base}/dietary/requirements/${id}`),
            "School-wide dietary requirement deactivated.",
          )}
          onAddStudentRequirement={(studentId, values) => run(
            () => customerApi.post(`${base}/dietary/students/${studentId}/requirements`, values),
            "Student dietary record added.",
          )}
          onDeactivateStudentRequirement={(studentId, requirementId) => run(
            () => customerApi.delete(`${base}/dietary/students/${studentId}/requirements/${requirementId}`),
            "Student dietary record deactivated.",
          )}
        />

        <DietaryChangeLogSection entries={dietary.change_log} />
      </MotionPage>
    </div>
  );
}
