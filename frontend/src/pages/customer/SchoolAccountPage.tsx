import CustomerPortalModulePage from "./CustomerPortalModulePage";

export default function SchoolAccountPage() {
  return (
    <CustomerPortalModulePage
      title="School Account Overview"
      subtitle="School billing profile, authorised bursars, and term schedules."
      endpoint="/customer/organisations"
      backTo="/account/schools"
      backLabel="Back to school portal"
      kind="school"
    />
  );
}
