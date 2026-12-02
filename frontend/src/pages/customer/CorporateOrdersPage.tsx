import CustomerPortalModulePage from "./CustomerPortalModulePage";

export default function CorporateOrdersPage() {
  return (
    <CustomerPortalModulePage
      title="Corporate Orders"
      subtitle="Scheduled office meal deliveries and coordinator approvals."
      endpoint="/customer/orders"
      backTo="/account/corporate"
      backLabel="Back to corporate dashboard"
      kind="corporate"
    />
  );
}
