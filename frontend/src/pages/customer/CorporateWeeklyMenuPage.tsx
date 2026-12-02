import CustomerPortalModulePage from "./CustomerPortalModulePage";

export default function CorporateWeeklyMenuPage() {
  return (
    <CustomerPortalModulePage
      title="Corporate Weekly Menu"
      subtitle="Curated weekday meal rotation available for corporate team schedules."
      endpoint="/menu"
      backTo="/account/corporate"
      backLabel="Back to corporate dashboard"
      kind="menu"
    />
  );
}
