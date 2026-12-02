import CustomerPortalModulePage from "./CustomerPortalModulePage";

export default function SchoolStudentsPage() {
  return (
    <CustomerPortalModulePage
      title="School Students & Dietary Profiles"
      subtitle="Manage enrolled learners, class groups, and allergen notes."
      backTo="/account/schools"
      backLabel="Back to school portal"
      kind="school"
    />
  );
}
