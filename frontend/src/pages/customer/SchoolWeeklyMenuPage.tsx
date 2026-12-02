import CustomerPortalModulePage from "./CustomerPortalModulePage";

export default function SchoolWeeklyMenuPage() {
  return (
    <CustomerPortalModulePage
      title="School Weekly Menu"
      subtitle="Nutritious weekly lunch plan tailored for primary and secondary students."
      endpoint="/menu"
      backTo="/account/schools"
      backLabel="Back to school portal"
      kind="menu"
    />
  );
}
