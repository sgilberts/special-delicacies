import { useCallback, useEffect, useState } from "react";
import { Link, useParams } from "react-router-dom";
import customerApi from "@/lib/customerApi";
import DietaryChangeLogSection from "@/components/school/DietaryChangeLogSection";
import DietaryRequirementsSection from "@/components/school/DietaryRequirementsSection";
import MealGroupsSection from "@/components/school/MealGroupsSection";
import StudentsSection from "@/components/school/StudentsSection";
import type { DietaryOverview, SchoolAbilities, StudentOverview } from "@/components/school/types";
import { borderStyle, cardClass } from "@/components/school/ui";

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

  if (loading) return <main className="px-4 py-8 text-sm text-[var(--color-text-secondary)]">Loading student records…</main>;
  if (!school) {
    return (
      <main className="mx-auto max-w-3xl px-4 py-8">
        <p role="alert" className="rounded-xl bg-[var(--color-danger)]/10 p-4 text-sm text-[var(--color-danger)]">{error || "School account not found."}</p>
        <Link to="/account/schools" className="mt-4 inline-block text-sm font-semibold text-[var(--color-accent)]">← All school accounts</Link>
      </main>
    );
  }

  return (
    <main className="mx-auto max-w-5xl space-y-6 px-4 py-8 sm:px-6">
      <div>
        <Link to={`/account/schools/${school.id}`} className="text-sm font-semibold text-[var(--color-accent)]">← {school.name}</Link>
        <h1 className="mt-2 text-2xl font-bold text-[var(--color-text)]">Students & dietary</h1>
        <p className="text-xs text-[var(--color-text-secondary)]">{school.reference}</p>
      </div>

      {notice && <p className="rounded-xl bg-[var(--color-success)]/10 p-3 text-sm text-[var(--color-success)]">{notice}</p>}
      {error && <p role="alert" className="rounded-xl bg-[var(--color-danger)]/10 p-4 text-sm text-[var(--color-danger)]">{error}</p>}

      <section className={cardClass} style={borderStyle}>
        <h2 className="text-sm font-semibold text-[var(--color-text)]">Keep identifying data minimal</h2>
        <p className="text-xs text-[var(--color-text-secondary)]">
          Record only what the kitchen needs: a display label, the school's own reference and dietary instructions. Do not
          enter contact details, dates of birth, guardian information or medical records.
        </p>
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
    </main>
  );
}
