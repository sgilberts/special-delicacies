import CustomerPortalModulePage from "./CustomerPortalModulePage";

export default function CorporateDashboardPage() {
  return (
    <CustomerPortalModulePage
      title="Corporate Meal Programme"
      subtitle="Manage recurring team lunch schedules, weekly cycles, and approval workflows."
      endpoint="/customer/organisations"
      kind="corporate"
    />
  );
}
