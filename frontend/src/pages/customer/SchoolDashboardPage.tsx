import CustomerPortalModulePage from "./CustomerPortalModulePage";

export default function SchoolDashboardPage() {
  return (
    <CustomerPortalModulePage
      title="School Meal Portal"
      subtitle="Coordinate term meal plans, student dietary profiles, and daily kitchen deliveries."
      endpoint="/customer/organisations"
      kind="school"
    />
  );
}
